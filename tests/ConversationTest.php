<?php

declare(strict_types=1);

namespace XDep\AiBundle\Tests;

use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ServiceLocator;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use XDep\AiBundle\Conversation\Conversation;
use XDep\AiBundle\Conversation\ConversationStore;
use XDep\AiBundle\Conversation\InMemoryConversationStore;
use XDep\AiBundle\Conversation\Message;
use XDep\AiBundle\Image\Image;
use XDep\AiBundle\Image\Inspection;
use XDep\AiBundle\Image\SeenImage;
use XDep\AiBundle\State\AiSwitch;
use XDep\AiBundle\Tests\Support\GatewayFactory;
use XDep\AiBundle\Tests\Support\MemoryLogger;
use XDep\AiBundle\Tests\Support\PhotoInspector;
use XDep\AiBundle\Tests\Support\Sse;
use XDep\AiBundle\Turn\Subject;
use XDep\AiBundle\Turn\TurnResult;
use XDep\AiBundle\Turn\TurnRunner;

final class ConversationTest extends TestCase
{
    private GatewayFactory $f;
    private MemoryLogger $log;
    /** @var list<array<string, mixed>> */
    private array $sent = [];
    private bool $providerDown = false;

    protected function setUp(): void
    {
        $this->log = new MemoryLogger();
        $this->f = new GatewayFactory(logger: $this->log);
    }

    public function testTurnReadsHistoryFromStoreAndWritesBothMessagesWithRawText(): void
    {
        $store = new InMemoryConversationStore();
        $conversation = $this->conversation($store);

        $first = $conversation->reply('d-1', 'consultant', 'Мой телефон +7 912 345-67-89, где заказ?', Subject::guest('g-1'));
        $second = $conversation->reply('d-1', 'consultant', 'А когда привезут?', Subject::guest('g-1'));

        self::assertTrue($first->persisted);
        self::assertSame(TurnResult::ANSWERED, $first->result->status);
        self::assertSame([Message::USER, Message::ASSISTANT], array_map(static fn (Message $m): string => $m->role, $first->messages));
        $stored = $store->load('d-1');
        self::assertCount(4, $stored);
        self::assertSame('Мой телефон +7 912 345-67-89, где заказ?', $stored[0]->text, 'В хранилище — оригинал реплики');
        self::assertSame($first->result->turnId, $stored[1]->meta['turn_id']);
        self::assertSame(['system', 'user', 'assistant', 'user'], array_column($this->sent[1]['messages'], 'role'), 'Второй ход видит первый из хранилища');
        self::assertStringNotContainsString('345-67-89', json_encode($this->sent, \JSON_UNESCAPED_UNICODE), 'Модель получает маскированный текст');
        self::assertSame($second->result->text, $stored[3]->text);
    }

    public function testFailedTurnIsStoredForPeopleButHiddenFromTheModel(): void
    {
        $store = new InMemoryConversationStore();
        $conversation = $this->conversation($store);
        $this->providerDown = true;
        $failed = $conversation->reply('d-2', 'consultant', 'Первый вопрос');
        $this->providerDown = false;
        $conversation->reply('d-2', 'consultant', 'Второй вопрос');

        self::assertSame(TurnResult::FAILED, $failed->result->status);
        self::assertCount(4, $store->load('d-2'));
        self::assertFalse($store->load('d-2')[0]->inHistory());
        $last = $this->sent[array_key_last($this->sent)];
        self::assertSame(['system', 'user'], array_column($last['messages'], 'role'), 'Несостоявшийся ход модели не показывается');
    }

    public function testRefusedTurnIsStoredAndTheModelSeesItNextTime(): void
    {
        $store = new InMemoryConversationStore();
        $conversation = $this->conversation($store);
        $this->f->switch->set(AiSwitch::AI, false, 'проверка', 'тест');
        $refused = $conversation->reply('d-3', 'consultant', 'Первый вопрос');
        $this->f->switch->set(AiSwitch::AI, true, 'проверка', 'тест');
        $conversation->reply('d-3', 'consultant', 'Второй вопрос');

        self::assertSame(TurnResult::REFUSED, $refused->result->status);
        self::assertCount(1, $this->sent, 'Отказ не обращается к модели');
        self::assertTrue($store->load('d-3')[1]->inHistory());
        self::assertSame(['system', 'user', 'assistant', 'user'], array_column($this->sent[0]['messages'], 'role'), 'Отказ остаётся в истории');
    }

    public function testStoreThatCannotLoadStopsTheTurnWithFallbackAndNoCall(): void
    {
        $store = new class implements ConversationStore {
            public function load(string $conversationId, ?int $limit = null): array
            {
                throw new \RuntimeException('CRM недоступна, клиент Тест Тестов');
            }

            public function append(string $conversationId, Message ...$messages): void
            {
                throw new \LogicException('Запись не ожидается');
            }
        };

        $reply = $this->conversation($store)->reply('d-3', 'consultant', 'Где заказ?');

        self::assertSame(TurnResult::FAILED, $reply->result->status);
        self::assertSame('store_unavailable', $reply->result->reason);
        self::assertSame('Сейчас я не могу ответить.', $reply->result->text);
        self::assertFalse($reply->persisted);
        self::assertSame([], $this->sent, 'Без истории ход не идёт');
        self::assertStringNotContainsString('Тестов', json_encode($this->log->records, \JSON_UNESCAPED_UNICODE), 'Текст исключения в лог не идёт');
    }

    public function testStoreThatCannotAppendStillAnswersAndReportsIt(): void
    {
        $store = new class implements ConversationStore {
            public function load(string $conversationId, ?int $limit = null): array
            {
                return [];
            }

            public function append(string $conversationId, Message ...$messages): void
            {
                throw new \RuntimeException('Таймаут CRM: '.$messages[0]->text);
            }
        };

        $reply = $this->conversation($store)->reply('d-4', 'consultant', 'Секретный вопрос');

        self::assertSame(TurnResult::ANSWERED, $reply->result->status);
        self::assertFalse($reply->persisted);
        self::assertCount(2, $reply->messages, 'Сообщения остаются у проекта для повторной записи');
        self::assertStringNotContainsString('Секретный', json_encode($this->log->records, \JSON_UNESCAPED_UNICODE));
    }

    public function testStaffReplyReachesTheModelMaskedAndSigned(): void
    {
        $store = new InMemoryConversationStore();
        $conversation = $this->conversation($store);
        $conversation->reply('d-5', 'consultant', 'Позовите оператора');

        self::assertTrue($conversation->staffSaid('d-5', 'Перезвоню на +7 912 345-67-89', 'Оператор'));
        $conversation->reply('d-5', 'consultant', 'Спасибо');

        $messages = $this->sent[array_key_last($this->sent)]['messages'];
        self::assertSame('Ответ Оператор: Перезвоню на [телефон]', $messages[3]['content']);
        self::assertSame('Перезвоню на +7 912 345-67-89', $store->load('d-5')[2]->text);
    }

    public function testMessageWrittenByTheCrmWithoutMetaIsReadable(): void
    {
        $store = new InMemoryConversationStore();
        $at = new \DateTimeImmutable('2026-11-16 11:00:00');
        $store->append('d-6', Message::fromArray(['id' => 'crm-1', 'role' => 'user', 'text' => 'Здравствуйте', 'created_at' => $at->format(\DATE_ATOM)]));
        $store->append('d-6', Message::fromArray(['id' => 'crm-2', 'role' => 'assistant', 'text' => 'Добрый день!', 'created_at' => $at->format(\DATE_ATOM)]));

        $this->conversation($store)->reply('d-6', 'consultant', 'Где заказ?');

        self::assertSame(['system', 'user', 'assistant', 'user'], array_column($this->sent[0]['messages'], 'role'));
    }

    public function testFormatRoundTripsAndRejectsNewerVersions(): void
    {
        $message = Message::user('Привет', new \DateTimeImmutable('2026-11-16 11:00:00'), 'attack', false, 'turn-1');
        self::assertSame($message->toArray(), Message::fromArray($message->toArray())->toArray());
        self::assertFalse($message->inHistory());

        $this->expectException(\InvalidArgumentException::class);
        Message::fromArray(['v' => Message::FORMAT + 1] + $message->toArray());
    }

    public function testPhotoRefusalIsStoredWithTextAndVerdicts(): void
    {
        $store = new InMemoryConversationStore();
        $http = new MockHttpClient(static function (string $method, string $url, array $options): MockResponse {
            self::assertArrayHasKey('response_format', json_decode((string) $options['body'], true), 'До чат-модели ход не дошёл');

            return new MockResponse(Sse::of('{"images":[{"kind":"nothing","quality":"good","items":0,"xdep_sensitive":false}]}'), ['response_headers' => ['content-type' => 'text/event-stream']]);
        });
        $gateway = $this->f->gateway($http);
        $inspector = new PhotoInspector();
        $runner = new TurnRunner($this->f->skills, $this->f->settings, $gateway, journal: $this->f->journal, clock: $this->f->clock,
            inspection: new Inspection($gateway, new ServiceLocator(['item' => static fn (): PhotoInspector => $inspector]), ['item' => PhotoInspector::attribute()]));
        $conversation = new Conversation($runner, $store, $this->f->skills, $this->f->settings, $this->f->clock);

        $reply = $conversation->reply('d-photo', 'photos', 'Вот', images: [new Image('p1', 'image/jpeg', "\xFF\xD8\xFFbytes")]);

        self::assertSame([TurnResult::REFUSED, 'image_rejected'], [$reply->result->status, $reply->result->reason]);
        $stored = $store->load('d-photo');
        self::assertCount(2, $stored, 'Реплика и текст отказа записаны');
        self::assertSame('Вот', $stored[0]->text);
        self::assertTrue($stored[0]->inHistory(), 'Отказ по фото модель увидит в следующих ходах');
        self::assertSame([['id' => 'p1', 'verdict' => 'rejected', 'observation' => ['kind' => 'nothing', 'quality' => 'good', 'items' => 0]]], $stored[0]->meta['images']);
        self::assertSame('На фото не видно предмета. Сфотографируйте его целиком.', $stored[1]->text);
        self::assertSame(['p1'], array_map(static fn (SeenImage $i): string => $i->id, $stored[0]->images()));
        self::assertSame($stored[0]->meta['images'], $stored[0]->toHistory()['images']);
    }

    public function testMessageWithoutOrWithDamagedPhotoRecordsIsRead(): void
    {
        $at = new \DateTimeImmutable('2026-12-01 10:00:00');
        $plain = Message::user('Привет', $at);
        self::assertArrayNotHasKey('images', $plain->meta);
        self::assertSame([], $plain->images());
        self::assertSame(['role' => 'user', 'content' => 'Привет'], $plain->toHistory());

        $damaged = Message::fromArray(['id' => 'm-1', 'role' => 'user', 'text' => 'Вот', 'created_at' => $at->format(\DATE_ATOM), 'meta' => ['images' => [
            ['id' => 'p1', 'verdict' => 'accepted', 'note' => 'предмет'],
            ['id' => 'p2', 'verdict' => 'lost'],
            'мусор',
            ['id' => 'p3', 'verdict' => 'accepted'],
        ]]]);
        self::assertSame(['p1'], array_map(static fn (SeenImage $i): string => $i->id, $damaged->images()), 'Повреждённые записи пропущены');
    }

    private function conversation(ConversationStore $store): Conversation
    {
        $http = new MockHttpClient(function (string $method, string $url, array $options): MockResponse {
            if ($this->providerDown) {
                return new MockResponse('', ['http_code' => 500]);
            }
            $this->sent[] = json_decode((string) $options['body'], true);

            return new MockResponse(Sse::of('Заказ уже в пути.'), ['response_headers' => ['content-type' => 'text/event-stream']]);
        });
        $runner = new TurnRunner($this->f->skills, $this->f->settings, $this->f->gateway($http, maxRetries: 0), logger: $this->log, journal: $this->f->journal, clock: $this->f->clock);

        return new Conversation($runner, $store, $this->f->skills, $this->f->settings, $this->f->clock, logger: $this->log);
    }
}
