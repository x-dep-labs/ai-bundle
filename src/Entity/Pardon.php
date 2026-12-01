<?php

declare(strict_types=1);

namespace XDep\AiBundle\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * Блокировка человека снята вручную: нарушения до этого момента больше не считаются.
 */
#[ORM\Entity(readOnly: true)]
#[ORM\Table(name: 'xdep_ai_pardon')]
#[ORM\Index(name: 'xdep_ai_pardon_subject', columns: ['subject', 'created_at'])]
class Pardon
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(type: Types::INTEGER)]
    public ?int $id = null;

    /** Метка человека, как в журнале вызовов. */
    #[ORM\Column(length: 64)]
    public string $subject;

    #[ORM\Column(name: 'created_at', type: Types::DATETIME_IMMUTABLE)]
    public \DateTimeImmutable $createdAt;

    /** Последний начатый вызов при сбросе. У прежних записей действует отсечка по времени. */
    #[ORM\Column(name: 'last_call_id', type: Types::BIGINT, nullable: true)]
    public ?int $lastCallId = null;

    #[ORM\Column(length: 128)]
    public string $author;

    #[ORM\Column(length: 500)]
    public string $reason;
}
