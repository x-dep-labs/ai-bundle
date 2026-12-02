<?php

declare(strict_types=1);

namespace XDep\AiBundle\Tests;

use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ServiceLocator;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use XDep\AiBundle\Gateway\CallListener;
use XDep\AiBundle\Gateway\CallRefused;
use XDep\AiBundle\Gateway\ChatRequest;
use XDep\AiBundle\Gateway\ChatResponse;
use XDep\AiBundle\Gateway\ModelGatewayInterface;
use XDep\AiBundle\Guard\Classifier;
use XDep\AiBundle\Image\Image;
use XDep\AiBundle\Image\Inspection;
use XDep\AiBundle\Image\SeenImage;
use XDep\AiBundle\Skill\SkillSettingsStore;
use XDep\AiBundle\Tests\Support\GatewayFactory;
use XDep\AiBundle\Tests\Support\PhotoInspector;
use XDep\AiBundle\Tests\Support\RecordingListener;
use XDep\AiBundle\Tests\Support\Sse;
use XDep\AiBundle\Turn\History;
use XDep\AiBundle\Turn\Subject;
use XDep\AiBundle\Turn\TurnFinished;
use XDep\AiBundle\Turn\TurnResult;
use XDep\AiBundle\Turn\TurnRunner;

/**
 * Ход с фото: осмотр одним вызовом, решение проекта по каждому фото, пометки вместо фото у чат-модели.
 */
final class ImageTurnTest extends TestCase
{
    private const string ANSWER = 'Понял, посмотрю.';

    private GatewayFactory $f;
    private SkillSettingsStore $settings;
    private PhotoInspector $inspector;
    /** @var list<array<string, mixed>> тела запросов к модели осмотра */
    private array $looks = [];
    /** @var list<array<string, mixed>> тела запросов к чат-модели */
    private array $chats = [];
    /** @var list<string> что ответит модель осмотра, по очереди */
    private array $replies = [];
    private int $decisions = 0;

    protected function setUp(): void
    {
        $this->f = new GatewayFactory();
        $this->settings = new SkillSettingsStore($this->f->db, $this->f->models, $this->f->changes, $this->f->clock);
        $this->inspector = new PhotoInspector();
    }

    public function testAcceptedPhotoReachesTheChatModelAsANoteOnly(): void
    {
        $this->replies[] = self::look([self::obs(items: 2)]);
        $listener = new RecordingListener();

        $result = $this->runner()->run('photos', [], 'Что это?', Subject::guest('g-1'), $listener, images: [self::photo('p1')]);

        self::assertSame(TurnResult::ANSWERED, $result->status);
        self::assertSame([SeenImage::ACCEPTED], self::verdicts($result));
        self::assertSame(['items' => 2, 'kind' => 'object', 'quality' => 'good'], self::sorted($result->images[0]->observation));
        $user = $this->chats[0]['messages'][array_key_last($this->chats[0]['messages'])]['content'];
        self::assertSame("Что это?\n[Фото 1: предмет, фото чёткое, предметов: 2]", $user);
        self::assertStringNotContainsString('image_url', (string) json_encode($this->chats[0]), 'Чат-модель фото не получает');
        self::assertSame('test-vision', $this->looks[0]['model']);
        self::assertSame(['image', 'Смотрю фото'], $listener->stages[0], 'Этап осмотра объявлен до ответа');
        self::assertSame(self::ANSWER, rtrim($listener->all()), 'Ответ осмотра в ленту человека не попадает');
        self::assertNoImageBytes($result);
    }

    public function testDocumentOnAnyPhotoRefusesTheMessageWithoutAskingTheProject(): void
    {
        $this->replies[] = self::look([self::obs(), self::obs(sensitive: true)]);
        $listener = new RecordingListener();

        $result = $this->runner()->run('photos', [], 'Вот', null, $listener, images: [self::photo('p1'), self::photo('p2')]);

        self::assertSame([TurnResult::REFUSED, 'image_sensitive'], [$result->status, $result->reason]);
        self::assertStringStartsWith('На фото виден документ', $result->text);
        self::assertSame([SeenImage::SKIPPED, SeenImage::SENSITIVE], self::verdicts($result));
        self::assertSame([], $this->inspector->seen, 'Решение проекта не спрашивалось');
        self::assertSame([], $this->chats, 'Чат-модель не вызывалась');
        self::assertSame([], $listener->chunks);
        self::assertNoImageBytes($result);
    }

    public function testRejectedPhotoRefusesTheMessageWithTheProjectText(): void
    {
        $this->replies[] = self::look([self::obs(), self::obs(kind: 'nothing')]);

        $result = $this->runner()->run('photos', [], 'Вот', images: [self::photo('p1'), self::photo('p2')]);

        self::assertSame([TurnResult::REFUSED, 'image_rejected'], [$result->status, $result->reason]);
        self::assertSame('На фото не видно предмета. Сфотографируйте его целиком.', $result->text);
        self::assertSame([SeenImage::SKIPPED, SeenImage::REJECTED], self::verdicts($result));
        self::assertSame([], $this->chats);
        self::assertNoImageBytes($result);
    }

    public function testSameRejectionTextIsShownOnce(): void
    {
        $this->replies[] = self::look([self::obs(quality: 'blurry'), self::obs(), self::obs(quality: 'blurry')]);

        $result = $this->runner()->run('photos', [], 'Вот', images: [self::photo('p1'), self::photo('p2'), self::photo('p3')]);

        self::assertSame('Фото размыто. Переснимите, пожалуйста, при хорошем свете.', $result->text);
        self::assertSame([SeenImage::REJECTED, SeenImage::SKIPPED, SeenImage::REJECTED], self::verdicts($result));
    }

    public function testDocumentWinsOverAProjectThatWouldFail(): void
    {
        $this->inspector->explode = true;
        $this->replies[] = self::look([self::obs(sensitive: true), self::obs()]);

        $result = $this->runner()->run('photos', [], 'Вот', images: [self::photo('p1'), self::photo('p2')]);

        self::assertSame('image_sensitive', $result->reason);
        self::assertSame([], $this->inspector->seen);
    }

    public function testProjectFailureIsAFailedTurn(): void
    {
        $this->inspector->explode = true;
        $this->replies[] = self::look([self::obs()]);

        $result = $this->runner()->run('photos', [], 'Вот', images: [self::photo('p1')]);

        self::assertSame([TurnResult::FAILED, 'image_inspection_failed', 'Сейчас я не могу ответить.'], [$result->status, $result->reason, $result->text]);
        self::assertSame([SeenImage::UNCHECKED], self::verdicts($result));
    }

    public function testObservationCountMustMatchThePhotos(): void
    {
        $this->replies[] = self::look([self::obs()]);

        $result = $this->runner()->run('photos', [], 'Вот', images: [self::photo('p1'), self::photo('p2')]);

        self::assertSame([TurnResult::FAILED, 'image_bad_observation'], [$result->status, $result->reason]);
        self::assertSame([SeenImage::UNCHECKED, SeenImage::UNCHECKED], self::verdicts($result));
        self::assertTrue($result->retryable);
        self::assertSame([], $this->chats);
        self::assertNoImageBytes($result);
    }

    public function testTruncatedOrOffSchemaObservationIsRejected(): void
    {
        $this->replies[] = str_replace('"finish_reason":"stop"', '"finish_reason":"length"', self::look([self::obs()]));
        $this->replies[] = self::look([['kind' => 'object', 'quality' => 'good', 'items' => 11, 'xdep_sensitive' => false]]);
        $this->replies[] = self::look([['kind' => 'object', 'quality' => 'good', 'items' => 1]]);
        $this->replies[] = Sse::of('не JSON');
        $runner = $this->runner();

        foreach (['обрыв', 'за границей', 'без флага', 'не JSON'] as $case) {
            $result = $runner->run('photos', [], 'Вот', images: [self::photo('p1')]);
            self::assertSame('image_bad_observation', $result->reason, $case);
        }
    }

    public function testGatewayRefusalOfTheInspectionIsTheUsualRefusal(): void
    {
        $until = $this->f->clock->now()->modify('+20 minutes');
        $result = $this->runner(new RefusingVision($this->f, new CallRefused(CallRefused::LIMIT_HOUR, until: $until)))
            ->run('photos', [], 'Вот', images: [self::photo('p1')]);

        self::assertSame([TurnResult::REFUSED, CallRefused::LIMIT_HOUR], [$result->status, $result->reason]);
        self::assertStringStartsWith('Вы пишете очень часто', $result->text);
        self::assertSame([SeenImage::UNCHECKED], self::verdicts($result));
        self::assertSame([], $this->chats);
    }

    public function testTurnLimitOnTheInspectionAsksForFewerPhotos(): void
    {
        $result = $this->runner(new RefusingVision($this->f, new CallRefused(CallRefused::LIMIT_TURN)))
            ->run('photos', [], 'Вот', images: [self::photo('p1')]);

        self::assertSame([TurnResult::REFUSED, 'images_budget'], [$result->status, $result->reason]);
        self::assertStringStartsWith('Столько фото за раз я не успею посмотреть', $result->text);
    }

    public function testStopDuringInspectionCancelsTheTurn(): void
    {
        $this->replies[] = self::look([self::obs()]);
        $listener = new RecordingListener(stopAfterChunks: 0);

        $result = $this->runner()->run('photos', [], 'Вот', null, $listener, images: [self::photo('p1')]);

        self::assertSame([TurnResult::CANCELLED, 'cancelled'], [$result->status, $result->reason]);
        self::assertSame([SeenImage::UNCHECKED], self::verdicts($result));
        self::assertSame([['image', 'Смотрю фото']], $listener->stages);
        self::assertSame([], $this->chats);
    }

    public function testRefusalBeforeInspectionKeepsPhotosUnchecked(): void
    {
        $result = $this->runner()->run('photos', [], str_repeat('а', 2001), images: [self::photo('p1')]);

        self::assertSame('message_too_long', $result->reason);
        self::assertSame([SeenImage::UNCHECKED], self::verdicts($result));
        self::assertSame([], $this->looks);
    }

    public function testTooManyPhotosAreRefusedBeforeInspection(): void
    {
        $photos = array_map(self::photo(...), ['p1', 'p2', 'p3', 'p4', 'p5']);

        $result = $this->runner()->run('photos', [], 'Вот', images: $photos);

        self::assertSame([TurnResult::REFUSED, 'too_many_images'], [$result->status, $result->reason]);
        self::assertSame('За один раз можно отправить до 4 фото. Отправьте, пожалуйста, меньше.', $result->text);
        self::assertCount(5, $result->images);
        self::assertSame([], $this->looks);
        self::assertSame('too_many_images', $this->f->rows()[0]['reason'], 'Отказ записан в журнал, как отказ по длине');
    }

    public function testSkillWithoutPhotosRejectsThemAsAProjectError(): void
    {
        $this->expectException(\LogicException::class);

        $this->runner()->run('consultant', [], 'Вот', images: [self::photo('p1')]);
    }

    public function testPhotoWithoutTextSkipsTheClassifier(): void
    {
        $this->replies[] = self::look([self::obs()]);
        $this->replies[] = self::look([self::obs()]);
        $runner = $this->runner(withClassifier: true);

        $runner->run('photos', [], '', images: [self::photo('p1')]);
        self::assertSame(0, $this->decisions, 'Фото без текста классификатор не смотрит');
        $user = $this->chats[0]['messages'][array_key_last($this->chats[0]['messages'])]['content'];
        self::assertSame("[Человек прислал фото без текста.]\n[Фото 1: предмет, фото чёткое, предметов: 1]", $user);

        $runner->run('photos', [], 'Что это?', images: [self::photo('p1')]);
        self::assertSame(1, $this->decisions, 'Текст с фото классификатор смотрит');
    }

    public function testEmptyTextWithoutPhotosWorksAsBefore(): void
    {
        $result = $this->runner()->run('photos', [], '');

        self::assertSame(TurnResult::ANSWERED, $result->status);
        self::assertSame([], $result->images);
        self::assertSame('', $this->chats[0]['messages'][array_key_last($this->chats[0]['messages'])]['content']);
        self::assertSame([], $this->looks);
    }

    public function testNextTurnSeesNotesOfAcceptedPhotosButNoPhotos(): void
    {
        $this->replies[] = self::look([self::obs()]);
        $runner = $this->runner();
        $first = $runner->run('photos', [], 'Что это?', images: [self::photo('p1')]);
        $history = [History::user('Что это?', $first->refusal(), $first->images), History::assistant($first)];

        $runner->run('photos', $history, 'А подробнее?');

        self::assertSame("Что это?\n[Фото 1: предмет, фото чёткое, предметов: 1]", $this->chats[1]['messages'][1]['content']);
        self::assertStringNotContainsString('image_url', (string) json_encode($this->chats[1]));
        self::assertCount(1, $this->looks, 'Прежние фото заново не осматриваются');
    }

    public function testRefusedPhotoTurnStaysInHistoryAndCountsAsATurn(): void
    {
        $this->replies[] = self::look([self::obs(kind: 'nothing'), self::obs()]);
        $runner = $this->runner();
        $refused = $runner->run('photos', [], 'Вот мой предмет', images: [self::photo('p1'), self::photo('p2')]);
        $record = History::user('Вот мой предмет', $refused->refusal(), $refused->images);

        $runner->run('photos', [$record, History::assistant($refused)], 'Сейчас пересниму');

        self::assertSame("Вот мой предмет\n[Фото 1 не подошло.]\n[Фото 2 не использовано.]", $this->chats[0]['messages'][1]['content']);
        self::assertFalse(Classifier::refused($record), 'Отказ по фото — не отказ классификатора: реплика считается в dialog_turns');
    }

    public function testRoutingAndEventCopiesKeepPhotoVerdicts(): void
    {
        $result = (new TurnResult('t-1', 'photos', TurnResult::ANSWERED, 'Ответ.', 0))->withImages([new SeenImage('p1', SeenImage::ACCEPTED, ['kind' => 'object'], 'предмет')]);
        $routing = ['mode' => 'shadow', 'used' => false, 'choice' => null, 'confidence' => null, 'ready' => false, 'reason' => 'unavailable'];

        self::assertSame($result->images, $result->withRouting($routing)->images);
        self::assertSame($result->images, $result->withoutWidgetData()->images);
    }

    public function testInspectionRequestHasNoTemperatureAndItsReserveCountsTheSchema(): void
    {
        $this->replies[] = self::look([self::obs(), self::obs()]);

        $this->runner()->run('photos', [], 'Вот', images: [self::photo('p1'), self::photo('p2')]);

        $look = $this->looks[0];
        self::assertArrayNotHasKey('temperature', $look);
        self::assertSame(['effort' => 'none'], $look['reasoning']);
        self::assertSame(max(300, 60 * 2 * (4 + 1)), $look['max_tokens'], 'Четыре поля: три проекта и флаг модуля');
        $schema = $look['response_format']['json_schema']['schema'];
        self::assertSame(2, $schema['properties']['images']['minItems']);
        self::assertSame(['items', 'kind', 'quality', 'xdep_sensitive'], self::sortedKeys($schema['properties']['images']['items']['properties']));
        $messages = $look['messages'];
        $messages[1]['content'][1]['image_url']['url'] = '[image]';
        $messages[1]['content'][2]['image_url']['url'] = '[image]';
        $chars = mb_strlen((string) json_encode([$messages, [], $schema], \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES));
        self::assertSame((int) ceil($chars * 10 + $look['max_tokens'] * 100) + 2 * 1000 * 10, (int) $this->f->rows()[0]['reserved_micro_rub']);
    }

    public function testNoPhotoBytesInJournalOrTurnEvent(): void
    {
        $this->replies[] = self::look([self::obs()]);
        $events = new EventDispatcher();
        $finished = [];
        $events->addListener(TurnFinished::class, static function (TurnFinished $event) use (&$finished): void {
            $finished[] = $event;
        });

        $this->runner(events: $events)->run('photos', [], 'Вот', images: [self::photo('p1')]);

        self::assertCount(1, $finished);
        self::assertStringNotContainsString('data:image', print_r($finished, true));
        self::assertStringNotContainsString('data:image', (string) json_encode($this->f->rows(), \JSON_UNESCAPED_SLASHES));
        self::assertSame([SeenImage::ACCEPTED], self::verdicts($finished[0]->result));
    }

    public function testInspectionWithoutATurnReturnsObservationsAndCallsNoChatModel(): void
    {
        $this->replies[] = self::look([self::obs(items: 1)]);
        $events = new EventDispatcher();
        $finished = 0;
        $events->addListener(TurnFinished::class, static function () use (&$finished): void {
            ++$finished;
        });
        $listener = new RecordingListener();

        $result = $this->runner(events: $events)->inspect('photos', [self::photo('p1')], Subject::guest('g-1'), $listener);

        self::assertSame([TurnResult::ANSWERED, 'images_inspected', ''], [$result->status, $result->reason, $result->text]);
        self::assertSame([SeenImage::ACCEPTED], self::verdicts($result));
        self::assertSame(['items' => 1, 'kind' => 'object', 'quality' => 'good'], self::sorted($result->images[0]->observation));
        self::assertSame([], $this->chats, 'Чат-модель не вызывалась');
        self::assertSame(0, $finished, 'Это не ход диалога: подписчики о нём не узнают');
        self::assertSame([['image', 'Смотрю фото']], $listener->stages);
        self::assertCount(1, $this->f->rows(), 'Расход осмотра записан в журнал');
        self::assertNoImageBytes($result);
    }

    public function testInspectionWithoutATurnRefusesLikeATurn(): void
    {
        $this->replies[] = self::look([self::obs(kind: 'nothing')]);
        $rejected = $this->runner()->inspect('photos', [self::photo('p1')]);
        self::assertSame([TurnResult::REFUSED, 'image_rejected', 'На фото не видно предмета. Сфотографируйте его целиком.'], [$rejected->status, $rejected->reason, $rejected->text]);

        $this->replies[] = self::look([self::obs(sensitive: true)]);
        $sensitive = $this->runner()->inspect('photos', [self::photo('p1')]);
        self::assertSame([TurnResult::REFUSED, 'image_sensitive'], [$sensitive->status, $sensitive->reason]);
        self::assertSame([SeenImage::SENSITIVE], self::verdicts($sensitive));

        $many = $this->runner()->inspect('photos', array_map(self::photo(...), ['p1', 'p2', 'p3', 'p4', 'p5']));
        self::assertSame([TurnResult::REFUSED, 'too_many_images'], [$many->status, $many->reason]);
        self::assertSame([SeenImage::UNCHECKED], array_values(array_unique(self::verdicts($many))));
        self::assertSame([], $this->chats);
    }

    public function testInspectionWithoutATurnNeedsASkillWithPhotosAndAPhoto(): void
    {
        try {
            $this->runner()->inspect('consultant', [self::photo('p1')]);
            self::fail('Навык без фото');
        } catch (\LogicException) {
        }
        $this->expectException(\InvalidArgumentException::class);
        $this->runner()->inspect('photos', []);
    }

    private function runner(?ModelGatewayInterface $gateway = null, bool $withClassifier = false, ?EventDispatcher $events = null): TurnRunner
    {
        $real = $this->f->gateway(new MockHttpClient(function (string $method, string $url, array $options): MockResponse {
            if (str_ends_with($url, '/decisions')) {
                ++$this->decisions;

                return new MockResponse(array_fill(0, 50, ''), ['http_code' => 200]);
            }
            $body = json_decode((string) $options['body'], true);
            if (isset($body['response_format'])) {
                $this->looks[] = $body;
                $reply = array_shift($this->replies) ?? throw new \LogicException('Ответа осмотра не задано.');
            } else {
                $this->chats[] = $body;
                $reply = Sse::of(self::ANSWER);
            }

            return new MockResponse(GatewayFactory::inPieces($reply, 23), ['http_code' => 200, 'response_headers' => ['content-type' => 'text/event-stream', 'x-request-id' => 'chat-'.\count($this->looks).'-'.\count($this->chats)]]);
        }));
        $gateway ??= $real;
        $inspection = new Inspection($gateway, new ServiceLocator(['item' => fn (): PhotoInspector => $this->inspector]), ['item' => PhotoInspector::attribute()]);

        return new TurnRunner(
            $this->f->skills, $this->settings, $gateway, events: $events, journal: $this->f->journal, clock: $this->f->clock,
            classifier: $withClassifier ? new Classifier($real, 'test-judge', false, 0.2, 0.9, 0.9) : null,
            inspection: $inspection,
        );
    }

    /** @param list<array<string, mixed>> $observations */
    private static function look(array $observations): string
    {
        return Sse::of((string) json_encode(['images' => $observations], \JSON_UNESCAPED_UNICODE), 7);
    }

    /** @return array<string, mixed> */
    private static function obs(string $kind = 'object', string $quality = 'good', int $items = 1, bool $sensitive = false): array
    {
        return ['kind' => $kind, 'quality' => $quality, 'items' => $items, 'xdep_sensitive' => $sensitive];
    }

    private static function photo(string $id): Image
    {
        return new Image($id, 'image/jpeg', "\xFF\xD8\xFF".str_repeat($id, 100));
    }

    /** @return list<string> */
    private static function verdicts(TurnResult $result): array
    {
        return array_map(static fn (SeenImage $image): string => $image->verdict, $result->images);
    }

    /**
     * @param array<string, mixed> $values
     *
     * @return array<string, mixed>
     */
    private static function sorted(array $values): array
    {
        ksort($values);

        return $values;
    }

    /**
     * @param array<string, mixed> $values
     *
     * @return list<string>
     */
    private static function sortedKeys(array $values): array
    {
        return array_keys(self::sorted($values));
    }

    private static function assertNoImageBytes(TurnResult $result): void
    {
        self::assertStringNotContainsString('data:image', (string) json_encode($result->response?->payload, \JSON_UNESCAPED_SLASHES));
    }
}

/**
 * Шлюз, который отказывает в осмотре, а чат-модель отдаёт настоящему шлюзу.
 */
final readonly class RefusingVision implements ModelGatewayInterface
{
    public function __construct(private GatewayFactory $f, private CallRefused $refusal)
    {
    }

    public function complete(ChatRequest $request, ?CallListener $listener = null): ChatResponse
    {
        if ('image' === $request->role) {
            throw $this->refusal;
        }

        return $this->f->gateway(new MockHttpClient(static fn (): MockResponse => new MockResponse(Sse::of('Ответ.'))))->complete($request, $listener);
    }
}
