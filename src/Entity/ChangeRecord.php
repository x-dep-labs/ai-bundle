<?php

declare(strict_types=1);

namespace XDep\AiBundle\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * Кто, когда и зачем переключил рубильник или сменил настройки навыка.
 */
#[ORM\Entity(readOnly: true)]
#[ORM\Table(name: 'xdep_ai_change')]
#[ORM\Index(name: 'xdep_ai_change_time', columns: ['created_at'])]
class ChangeRecord
{
    public const string SWITCHED_OFF = 'off';
    public const string SWITCHED_ON = 'on';
    public const string SETTINGS = 'settings';

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(type: Types::INTEGER)]
    public ?int $id = null;

    #[ORM\Column(name: 'created_at', type: Types::DATETIME_IMMUTABLE)]
    public \DateTimeImmutable $createdAt;

    #[ORM\Column(length: 128)]
    public string $author;

    /** «ai» или «skill:ключ». */
    #[ORM\Column(length: 80)]
    public string $scope;

    #[ORM\Column(length: 16)]
    public string $action;

    #[ORM\Column(length: 500)]
    public string $reason;
}
