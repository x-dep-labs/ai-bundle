<?php

declare(strict_types=1);

namespace XDep\AiBundle\Conversation;

/** Переписка в памяти процесса: для тестов проекта и для проверки своего хранилища по контрактному тесту. */
final class InMemoryConversationStore implements ConversationStore
{
    /** @var array<string, array<string, Message>> */
    private array $conversations = [];

    public function load(string $conversationId, ?int $limit = null): array
    {
        $messages = array_values($this->conversations[$conversationId] ?? []);

        return null === $limit ? $messages : \array_slice($messages, -max(1, $limit));
    }

    public function append(string $conversationId, Message ...$messages): void
    {
        foreach ($messages as $message) {
            $this->conversations[$conversationId][$message->id] ??= $message;
        }
    }
}
