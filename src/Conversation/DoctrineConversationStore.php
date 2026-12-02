<?php

declare(strict_types=1);

namespace XDep\AiBundle\Conversation;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\DBAL\Types\Types;

/**
 * Переписка в таблице модуля xdep_ai_message (соединение Doctrine по умолчанию). Включается настройкой
 * conversation_store: doctrine.
 *
 * Здесь лежит сырой текст людей: срок хранения и удаление по запросу — обязанность проекта. Для этого есть
 * forget() и purgeOlderThan(), а по расписанию — команда xdep:ai:conversations:purge.
 *
 * @deprecated since 2.1, use x-dep/chat-bundle; removed in 3.0
 */
final class DoctrineConversationStore implements ConversationStore
{
    public const string TABLE = 'xdep_ai_message';

    /** @internal служебный член модуля, проекту не нужен */
    public function __construct(private readonly Connection $db)
    {
    }

    public function load(string $conversationId, ?int $limit = null): array
    {
        $query = $this->db->createQueryBuilder()
            ->select('id', 'role', 'body', 'meta', 'created_at')
            ->from(self::TABLE)
            ->where('conversation_id = :conversation')
            ->setParameter('conversation', $conversationId)
            ->orderBy('position', 'DESC');
        if (null !== $limit) {
            $query->setMaxResults(max(1, $limit));
        }
        $messages = [];
        foreach ($query->executeQuery()->fetchAllAssociative() as $row) {
            $meta = null === $row['meta'] ? [] : json_decode((string) $row['meta'], true, flags: \JSON_THROW_ON_ERROR);
            $messages[] = new Message(
                (string) $row['id'], (string) $row['role'], (string) $row['body'],
                new \DateTimeImmutable((string) $row['created_at']), \is_array($meta) ? $meta : [],
            );
        }

        return array_reverse($messages);
    }

    public function append(string $conversationId, Message ...$messages): void
    {
        foreach ($messages as $message) {
            try {
                $this->db->insert(self::TABLE, [
                    'id' => $message->id,
                    'conversation_id' => $conversationId,
                    'role' => $message->role,
                    'body' => $message->text,
                    'meta' => [] === $message->meta ? null : json_encode($message->meta, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_UNICODE),
                    'created_at' => $message->createdAt,
                ], ['created_at' => Types::DATETIME_IMMUTABLE]);
            } catch (UniqueConstraintViolationException) {
                // Сообщение уже записано прежней попыткой.
            }
        }
    }

    /** Удаляет диалог целиком (запрос человека на удаление). Возвращает число удалённых сообщений. */
    public function forget(string $conversationId): int
    {
        return (int) $this->db->delete(self::TABLE, ['conversation_id' => $conversationId]);
    }

    /** Удаляет сообщения старше $before (срок хранения). Возвращает число удалённых сообщений. */
    public function purgeOlderThan(\DateTimeImmutable $before): int
    {
        return (int) $this->db->executeStatement(
            'DELETE FROM '.self::TABLE.' WHERE created_at < ?',
            [$before],
            [Types::DATETIME_IMMUTABLE],
        );
    }
}
