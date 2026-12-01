<?php

declare(strict_types=1);

namespace XDep\AiBundle\Tests;

use Symfony\Component\Clock\MockClock;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use XDep\AiBundle\Command\PurgeConversationsCommand;
use XDep\AiBundle\Conversation\ConversationStore;
use XDep\AiBundle\Conversation\DoctrineConversationStore;
use XDep\AiBundle\Conversation\Message;
use XDep\AiBundle\Test\ConversationStoreContractTestCase;
use XDep\AiBundle\Tests\Support\TestDatabase;

final class ConversationStoreTest extends ConversationStoreContractTestCase
{
    private ?DoctrineConversationStore $doctrine = null;

    protected function store(): ConversationStore
    {
        return $this->doctrine = new DoctrineConversationStore(TestDatabase::create());
    }

    public function testForgetRemovesOneConversationAndPurgeRemovesOldMessages(): void
    {
        $store = $this->store();
        $store->append('old', new Message('o1', Message::USER, 'Давно', new \DateTimeImmutable('2026-01-01 10:00:00')));
        $store->append('new', new Message('n1', Message::USER, 'Сегодня', new \DateTimeImmutable('2026-11-16 10:00:00')));
        $store->append('gone', new Message('g1', Message::USER, 'Удалите меня', new \DateTimeImmutable('2026-11-16 10:00:00')));

        self::assertSame(1, $this->doctrine?->forget('gone'));
        $tester = new CommandTester(new PurgeConversationsCommand($this->doctrine, new MockClock('2026-11-16 12:00:00')));
        self::assertSame(Command::INVALID, $tester->execute([]));
        self::assertSame(Command::SUCCESS, $tester->execute(['--older-than-days' => '90']));

        self::assertStringContainsString('Удалено сообщений: 1.', $tester->getDisplay());
        self::assertSame([], $store->load('old'));
        self::assertSame([], $store->load('gone'));
        self::assertCount(1, $store->load('new'));
    }
}
