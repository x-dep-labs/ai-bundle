<?php

declare(strict_types=1);

namespace XDep\AiBundle\Conversation;

/**
 * Где лежит переписка, решает проект: своя таблица, CRM, внешний сервис. Модуль только читает и дописывает.
 *
 * Готовые реализации: {@see DoctrineConversationStore} (таблица модуля) и {@see InMemoryConversationStore} (тесты).
 * Своё хранилище проверяется наследником {@see \XDep\AiBundle\Test\ConversationStoreContractTestCase}.
 *
 * Сбой хранилища — исключение любого типа: модуль его поймает, запишет в лог без текста и не уронит ход.
 */
interface ConversationStore
{
    /**
     * Последние сообщения диалога, от раннего к позднему.
     *
     * @param int|null $limit сколько последних сообщений вернуть; null — все
     *
     * @return list<Message> пустой список, если диалога ещё нет
     */
    public function load(string $conversationId, ?int $limit = null): array;

    /**
     * Дописывает сообщения в конец диалога в переданном порядке. Message::$id уникален в пределах диалога:
     * повтор с тем же id ничего не меняет, и проект может безопасно повторить запись после сбоя.
     */
    public function append(string $conversationId, Message ...$messages): void;
}
