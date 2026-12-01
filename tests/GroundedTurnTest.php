<?php

declare(strict_types=1);

namespace XDep\AiBundle\Tests;

use PHPUnit\Framework\TestCase;
use Psr\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use XDep\AiBundle\Grounding\Evidence;
use XDep\AiBundle\Skill\SkillSettingsStore;
use XDep\AiBundle\Tests\Support\FixedGrounding;
use XDep\AiBundle\Tests\Support\GatewayFactory;
use XDep\AiBundle\Tests\Support\MemoryLogger;
use XDep\AiBundle\Tests\Support\RecordingListener;
use XDep\AiBundle\Tests\Support\Sse;
use XDep\AiBundle\Turn\Subject;
use XDep\AiBundle\Turn\TurnFinished;
use XDep\AiBundle\Turn\TurnResult;
use XDep\AiBundle\Turn\TurnRunner;

/**
 * Ход навыка, который отвечает только по найденным сведениям.
 */
final class GroundedTurnTest extends TestCase
{
    private GatewayFactory $f;
    /** @var list<array<string, mixed>> */
    private array $sent = [];
    /** @var list<object> */
    private array $events = [];

    protected function setUp(): void
    {
        $this->f = new GatewayFactory();
    }

    public function testAnswerComesFromEvidenceAndNamesItsSources(): void
    {
        $knowledge = new FixedGrounding(self::evidence());
        $listener = new RecordingListener();
        $history = [
            ['role' => 'user', 'content' => 'Что такое гарантийный талон?'],
            ['role' => 'assistant', 'content' => 'Это документ о гарантии на товар.'],
        ];

        $result = $this->runner("SOURCES: 2\nОтследить заказ можно в личном кабинете.", $knowledge)
            ->run('grounded', $history, 'А как его отследить?', Subject::guest('subject-7'), $listener);

        self::assertSame(TurnResult::ANSWERED, $result->status);
        self::assertSame('Отследить заказ можно в личном кабинете.', $result->text);
        self::assertSame(['articles:2#0'], array_map(static fn (Evidence $e): string => $e->ref, $result->sources));
        self::assertCount(2, $result->evidence);
        self::assertSame('Отследить заказ можно в личном кабинете.', $listener->all(), 'Служебной строки человек не видит');
        self::assertSame(
            [['grounding:knowledge', 'Ищу в базе знаний'], ['thinking', 'Читаю найденное и готовлю ответ']],
            $listener->stages,
            'Человек видит оба настоящих шага: поиск и работу модели',
        );
        self::assertNotNull($result->firstTextMs);

        self::assertSame('А как его отследить?', $knowledge->queries[0]->text);
        self::assertSame(['Что такое гарантийный талон?'], $knowledge->queries[0]->previous, 'Поиск знает, о чём спрашивали раньше');

        $messages = $this->sent[0]['messages'];
        self::assertStringContainsString('Правила ответа', $messages[0]['content']);
        self::assertStringStartsWith('Ты консультант.', $messages[0]['content']);
        self::assertSame('Что такое гарантийный талон?', $messages[1]['content'], 'В истории остаётся только вопрос, без сведений');
        self::assertStringContainsString("[2] Как отследить заказ?\nОтследить заказ можно в личном кабинете", $messages[3]['content']);
        self::assertStringContainsString("Сообщение человека:\nА как его отследить?", $messages[3]['content']);
        self::assertEquals(0, $this->sent[0]['temperature'], 'На один и тот же вопрос решение должно быть одним и тем же');
    }

    public function testQuestionWithoutAnswerGoesToSpecialist(): void
    {
        $listener = new RecordingListener();
        $result = $this->runner('HANDOFF: no_answer', new FixedGrounding(self::evidence()))->run('grounded', [], 'Какая скидка?', null, $listener);

        self::assertSame(TurnResult::HANDOFF, $result->status);
        self::assertSame('no_answer', $result->reason);
        self::assertSame('Передаю специалисту.', $result->text);
        self::assertSame([], $listener->chunks);
        self::assertSame('ok', $this->f->rows()[0]['outcome'], 'Вызов дошёл до конца: расход известен сразу, сверка не нужна');
    }

    public function testNothingFoundStillAsksModelSoGreetingGetsAReply(): void
    {
        $listener = new RecordingListener();
        $result = $this->runner("TALK\nЗдравствуйте! Чем могу помочь?", new FixedGrounding([]))->run('grounded', [], 'Здравствуйте', null, $listener);

        self::assertSame(TurnResult::ANSWERED, $result->status);
        self::assertSame('Здравствуйте! Чем могу помочь?', $result->text);
        self::assertSame([], $result->sources);
        self::assertSame('Здравствуйте! Чем могу помочь?', $listener->all());
        self::assertStringContainsString("Сведения:\nничего не найдено.", $this->sent[0]['messages'][1]['content']);
    }

    public function testAnswerSmuggledAsSmallTalkIsReplacedByHandoff(): void
    {
        $listener = new RecordingListener();
        $result = $this->runner("TALK\nСкидка на заказы у нас 5% до конца месяца.", new FixedGrounding([]))->run('grounded', [], 'Какая скидка?', null, $listener);

        self::assertSame(TurnResult::HANDOFF, $result->status);
        self::assertSame('ungrounded', $result->reason);
        self::assertSame([], $listener->chunks, 'Ответ без сведений до человека не дошёл');
    }

    public function testAnswerWithoutServiceLineIsNeverShown(): void
    {
        $listener = new RecordingListener();
        $result = $this->runner('Гарантийный талон — это документ, который выдаёт сервис.', new FixedGrounding(self::evidence()))
            ->run('grounded', [], 'Что такое гарантийный талон?', null, $listener);

        self::assertSame(TurnResult::HANDOFF, $result->status);
        self::assertSame('bad_verdict', $result->reason);
        self::assertSame([], $listener->chunks);
    }

    public function testBrokenSearchHandsOffWithoutCallingModel(): void
    {
        $http = new MockHttpClient(static function (): never {
            self::fail('Без сведений модель вызывать нельзя.');
        });
        $runner = new TurnRunner($this->f->skills, $this->settings(), $this->f->gateway($http), [new FixedGrounding([], new \RuntimeException('база недоступна'))]);

        $result = $runner->run('grounded', [], 'Как отследить заказ?');

        self::assertSame(TurnResult::HANDOFF, $result->status);
        self::assertSame('grounding_failed', $result->reason);
        self::assertSame([], $this->f->rows());
    }

    public function testBrokenSearchLogsClassFileAndLineButNotTheErrorText(): void
    {
        $log = new MemoryLogger();
        $runner = new TurnRunner(
            $this->f->skills, $this->settings(), $this->f->gateway(new MockHttpClient(static fn (): never => self::fail('Модель вызывать нельзя.'))),
            [new FixedGrounding([], new \RuntimeException('секрет-в-тексте-ошибки'))], logger: $log,
        );

        $runner->run('grounded', [], 'Как отследить заказ?');

        self::assertCount(1, $log->records);
        self::assertStringContainsString('RuntimeException в ', $log->records[0]['line']);
        self::assertStringContainsString('GroundedTurnTest.php:', $log->records[0]['line']);
        self::assertStringNotContainsString('секрет-в-тексте-ошибки', $log->dump(), 'Текст и объект исключения в лог не идут');
    }

    public function testFailingSubscriberIsLoggedByClassFileAndLineOnly(): void
    {
        $log = new MemoryLogger();
        $events = new class implements EventDispatcherInterface {
            public function dispatch(object $event): object
            {
                throw new \RuntimeException('секрет-подписчика');
            }
        };
        $http = new MockHttpClient(static fn (): MockResponse => self::stream(Sse::of('HANDOFF: request')));
        $runner = new TurnRunner($this->f->skills, $this->settings(), $this->f->gateway($http), [new FixedGrounding([])], $events, $log);

        $runner->run('grounded', [], 'Позовите человека');

        self::assertCount(1, $log->records);
        self::assertStringContainsString('RuntimeException в ', $log->records[0]['line']);
        self::assertStringContainsString(basename(__FILE__).':', $log->records[0]['line']);
        self::assertStringNotContainsString('секрет-подписчика', $log->dump());
    }

    public function testSubscriberGetsResultWithoutProviderRequestBody(): void
    {
        $result = $this->runner('HANDOFF: request', new FixedGrounding([]))->run('grounded', [], 'Позовите человека');

        self::assertNotSame([], $result->response?->payload, 'Тому, кто вызвал run(), тело запроса остаётся для разбора хода');
        self::assertNotNull($this->events[0]->result->response, 'Сведения об ответе подписчик получает');
        self::assertSame([], $this->events[0]->result->response->payload, 'Тело запроса к провайдеру в событие не идёт');
        self::assertSame($result->response->model, $this->events[0]->result->response->model);
    }

    public function testMissingProviderHandsOffInsteadOfAnsweringFreely(): void
    {
        $http = new MockHttpClient(static function (): never {
            self::fail('Без сведений модель вызывать нельзя.');
        });
        $runner = new TurnRunner($this->f->skills, $this->settings(), $this->f->gateway($http));

        self::assertSame('grounding_failed', $runner->run('grounded', [], 'Как отследить заказ?')->reason);
    }

    public function testPersonStopKeepsWhatWasShown(): void
    {
        $text = "SOURCES: 1\n".str_repeat('Гарантийный талон выдают при оформлении заказа. ', 12);
        $result = $this->runner($text, new FixedGrounding(self::evidence()))
            ->run('grounded', [], 'Что такое гарантийный талон?', null, new RecordingListener(stopAfterChunks: 2));

        self::assertSame(TurnResult::CANCELLED, $result->status);
        self::assertStringStartsWith('Гарантийный', $result->text);
        self::assertStringNotContainsString('SOURCES', $result->text);
    }

    public function testCutAnswerShowsOnlyWhatPassedTheGate(): void
    {
        $stream = Sse::of("SOURCES: 1\nГарантийный талон выдают при оформлении заказа.");
        // Поток обрывается до конца ответа: без итоговой строки и без [DONE].
        $cut = substr($stream, 0, (int) strrpos($stream, 'data: {', -80));
        $cut = substr($cut, 0, (int) strrpos($cut, 'data: {'));
        $runner = new TurnRunner(
            $this->f->skills, $this->settings(),
            $this->f->gateway(new MockHttpClient(static fn (): MockResponse => self::stream($cut)), maxRetries: 0),
            [new FixedGrounding(self::evidence())],
        );

        $result = $runner->run('grounded', [], 'Что такое гарантийный талон?', null, new RecordingListener());

        self::assertSame(TurnResult::INTERRUPTED, $result->status);
        self::assertStringStartsWith('Гарантийный талон', $result->text);
        self::assertStringNotContainsString('SOURCES', $result->text);
    }

    public function testSubscribersLearnAboutEveryTurnAndCannotBreakIt(): void
    {
        $result = $this->runner('HANDOFF: request', new FixedGrounding([]), failingSubscriber: true)->run('grounded', [], 'Позовите человека', Subject::guest('subject-1'));

        self::assertSame(TurnResult::HANDOFF, $result->status, 'Подписчик упал, а ход закончился как положено');
        self::assertCount(1, $this->events);
        self::assertInstanceOf(TurnFinished::class, $this->events[0]);
        self::assertSame('Позовите человека', $this->events[0]->userText);
        self::assertSame($result->text, $this->events[0]->result->text);
    }

    public function testSkillWithoutGroundingWorksAsBefore(): void
    {
        $result = $this->runner('Просто ответ.', new FixedGrounding(self::evidence()))->run('consultant', [], 'Привет', null, $listener = new RecordingListener());

        self::assertSame(TurnResult::ANSWERED, $result->status);
        self::assertSame('Просто ответ.', $result->text);
        self::assertSame([], $result->evidence);
        self::assertSame('Привет', $this->sent[0]['messages'][1]['content']);
        self::assertSame('Ты консультант.', $this->sent[0]['messages'][0]['content']);
        self::assertSame([['thinking', 'Думаю над ответом']], $listener->stages);
        self::assertArrayNotHasKey('temperature', $this->sent[0], 'Навыку без сведений разброс ответа не навязывается');
    }

    private function runner(string $answer, FixedGrounding $knowledge, bool $failingSubscriber = false): TurnRunner
    {
        $http = new MockHttpClient(function (string $method, string $url, array $options) use ($answer): MockResponse {
            $this->sent[] = json_decode((string) $options['body'], true);

            return self::stream(Sse::of($answer));
        });
        $events = new class($this->events, $failingSubscriber) implements EventDispatcherInterface {
            /**
             * @param list<object> $seen
             */
            public function __construct(private array &$seen, private readonly bool $fail)
            {
            }

            public function dispatch(object $event): object
            {
                $this->seen[] = $event;
                if ($this->fail) {
                    throw new \RuntimeException('подписчик упал');
                }

                return $event;
            }
        };

        return new TurnRunner($this->f->skills, $this->settings(), $this->f->gateway($http), [$knowledge], $events);
    }

    private function settings(): SkillSettingsStore
    {
        return new SkillSettingsStore($this->f->db, $this->f->models, $this->f->changes, $this->f->clock);
    }

    /**
     * @return list<Evidence>
     */
    private static function evidence(): array
    {
        return [
            new Evidence('articles:1#0', 'Что такое гарантийный талон?', 'Гарантийный талон — документ, который сервис выдаёт при оформлении заказа.'),
            new Evidence('articles:2#0', 'Как отследить заказ?', 'Отследить заказ можно в личном кабинете или по ссылке из письма.', '/articles/2'),
        ];
    }

    private static function stream(string $body): MockResponse
    {
        return new MockResponse(GatewayFactory::inPieces($body), [
            'http_code' => 200,
            'response_headers' => ['content-type' => 'text/event-stream', 'x-request-id' => 'chat-test-1'],
        ]);
    }
}
