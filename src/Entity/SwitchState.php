<?php

declare(strict_types=1);

namespace XDep\AiBundle\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * Положение рубильника: общего («ai») или одного навыка («skill:ключ»).
 *
 * Строки нет — значит включено. Пишет строки только AiSwitch.
 */
#[ORM\Entity(readOnly: true)]
#[ORM\Table(name: 'xdep_ai_switch')]
class SwitchState
{
    #[ORM\Id]
    #[ORM\Column(length: 80)]
    public string $scope;

    #[ORM\Column(type: Types::BOOLEAN)]
    public bool $enabled;

    #[ORM\Column(length: 500)]
    public string $reason;

    #[ORM\Column(name: 'changed_by', length: 128)]
    public string $changedBy;

    #[ORM\Column(name: 'changed_at', type: Types::DATETIME_IMMUTABLE)]
    public \DateTimeImmutable $changedAt;
}
