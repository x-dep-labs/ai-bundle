<?php

declare(strict_types=1);

namespace XDep\AiBundle\Tests\MySql;

use PHPUnit\Framework\Attributes\Group;
use XDep\AiBundle\Conversation\ConversationStore;
use XDep\AiBundle\Conversation\DoctrineConversationStore;
use XDep\AiBundle\Test\ConversationStoreContractTestCase;
use XDep\AiBundle\Tests\Support\TestDatabase;

/** Контракт хранилища переписки на MySQL: порядок, длинные тексты, повторная запись. */
#[Group('mysql')]
final class DoctrineConversationStoreTest extends ConversationStoreContractTestCase
{
    protected function store(): ConversationStore
    {
        return new DoctrineConversationStore(TestDatabase::mysql());
    }
}
