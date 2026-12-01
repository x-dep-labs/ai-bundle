<?php

declare(strict_types=1);

namespace XDep\AiBundle\Tests;

use XDep\AiBundle\Conversation\ConversationStore;
use XDep\AiBundle\Conversation\InMemoryConversationStore;
use XDep\AiBundle\Test\ConversationStoreContractTestCase;

final class InMemoryConversationStoreTest extends ConversationStoreContractTestCase
{
    protected function store(): ConversationStore
    {
        return new InMemoryConversationStore();
    }
}
