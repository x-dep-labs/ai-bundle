<?php

declare(strict_types=1);

namespace XDep\AiBundle\Test;

use PHPUnit\Framework\TestCase;
use XDep\AiBundle\Conversation\ConversationStore;
use XDep\AiBundle\Conversation\Message;

/**
 * Контракт хранилища переписки. Своё хранилище (CRM, внешний сервис) проект проверяет наследником:
 *
 *     final class CrmConversationStoreTest extends ConversationStoreContractTestCase
 *     {
 *         protected function store(): ConversationStore { return new CrmConversationStore($this->fakeCrm()); }
 *     }
 *
 * Нужен phpunit/phpunit в require-dev проекта.
 */
abstract class ConversationStoreContractTestCase extends TestCase
{
    /** Пустое хранилище для одного теста. */
    abstract protected function store(): ConversationStore;

    public function testUnknownConversationIsEmpty(): void
    {
        self::assertSame([], $this->store()->load('contract-'.bin2hex(random_bytes(6))));
    }

    public function testMessagesComeBackInOrderWithTheirFields(): void
    {
        $store = $this->store();
        $id = 'contract-'.bin2hex(random_bytes(6));
        $at = new \DateTimeImmutable('2026-01-02 03:04:05');
        $user = new Message('m1-'.$id, Message::USER, 'Где мой заказ? Пишите на anna@example.com', $at, ['turn_id' => 't1', 'refusal' => 'off_topic']);
        $reply = new Message('m2-'.$id, Message::ASSISTANT, 'Заказ в пути.', $at, ['status' => 'answered', 'tools' => [['name' => 'show_order', 'outcome' => 'shown']], 'widgets' => ['fact_choices' => ['show_order' => '42']]]);
        $staff = new Message('m3-'.$id, Message::STAFF, 'Уточню у склада.', $at->modify('+1 minute'));

        $store->append($id, $user, $reply);
        $store->append($id, $staff);
        $loaded = $store->load($id);

        self::assertSame(['m1-'.$id, 'm2-'.$id, 'm3-'.$id], array_map(static fn (Message $m): string => $m->id, $loaded));
        self::assertSame($user->toArray(), $loaded[0]->toArray(), 'Текст хранится как есть, без маскирования; служебные поля целы');
        self::assertSame($reply->toArray(), $loaded[1]->toArray());
        self::assertSame($staff->toArray(), $loaded[2]->toArray());
    }

    public function testLimitReturnsTheLatestMessagesInOrder(): void
    {
        $store = $this->store();
        $id = 'contract-'.bin2hex(random_bytes(6));
        $at = new \DateTimeImmutable('2026-01-02 03:04:05');
        foreach (range(1, 5) as $n) {
            $store->append($id, new Message("n$n-$id", Message::USER, "Сообщение $n", $at));
        }

        self::assertSame(['Сообщение 4', 'Сообщение 5'], array_map(static fn (Message $m): string => $m->text, $store->load($id, 2)));
    }

    public function testRepeatedAppendDoesNotDuplicate(): void
    {
        $store = $this->store();
        $id = 'contract-'.bin2hex(random_bytes(6));
        $message = new Message('once-'.$id, Message::USER, 'Привет', new \DateTimeImmutable('2026-01-02 03:04:05'));

        $store->append($id, $message);
        $store->append($id, $message);

        self::assertCount(1, $store->load($id));
    }

    public function testSameIdInDifferentConversationsIsKeptInBoth(): void
    {
        $store = $this->store();
        $a = 'contract-a-'.bin2hex(random_bytes(6));
        $b = 'contract-b-'.bin2hex(random_bytes(6));
        $at = new \DateTimeImmutable('2026-01-02 03:04:05');
        $store->append($a, new Message('crm-1', Message::USER, 'Вопрос в A', $at));
        $store->append($b, new Message('crm-1', Message::USER, 'Вопрос в B', $at));

        self::assertSame(['Вопрос в A'], array_map(static fn (Message $m): string => $m->text, $store->load($a)));
        self::assertSame(['Вопрос в B'], array_map(static fn (Message $m): string => $m->text, $store->load($b)));
    }

    public function testConversationsAreSeparate(): void
    {
        $store = $this->store();
        $a = 'contract-a-'.bin2hex(random_bytes(6));
        $b = 'contract-b-'.bin2hex(random_bytes(6));
        $store->append($a, new Message('only-'.$a, Message::USER, 'Только в A', new \DateTimeImmutable('2026-01-02 03:04:05')));

        self::assertSame([], $store->load($b));
        self::assertCount(1, $store->load($a));
    }
}
