<?php

declare(strict_types=1);

namespace XDep\AiBundle\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * Сообщение переписки в таблице модуля. Пишет и читает его {@see \XDep\AiBundle\Conversation\DoctrineConversationStore};
 * сущность нужна, чтобы схема Doctrine проекта знала таблицу и не предлагала её удалить.
 *
 * @internal устройство хранилища, проект работает через ConversationStore
 */
#[ORM\Entity(readOnly: true)]
#[ORM\Table(name: 'xdep_ai_message')]
#[ORM\UniqueConstraint(name: 'xdep_ai_message_id', columns: ['conversation_id', 'id'])]
#[ORM\Index(name: 'xdep_ai_message_conversation', columns: ['conversation_id', 'position'])]
#[ORM\Index(name: 'xdep_ai_message_created', columns: ['created_at'])]
class MessageRecord
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(type: Types::BIGINT)]
    public ?int $position = null;

    #[ORM\Column(length: 64)]
    public string $id;

    #[ORM\Column(name: 'conversation_id', length: 191)]
    public string $conversationId;

    #[ORM\Column(length: 16)]
    public string $role;

    #[ORM\Column(type: Types::TEXT, length: 16777215)]
    public string $body;

    #[ORM\Column(type: Types::TEXT, length: 16777215, nullable: true)]
    public ?string $meta = null;

    #[ORM\Column(name: 'created_at', type: Types::DATETIME_IMMUTABLE)]
    public \DateTimeImmutable $createdAt;
}
