<?php

declare(strict_types=1);

namespace XDep\AiBundle\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * Дневной итог: сколько занято в бюджете за день одним навыком и одним видом собеседника.
 *
 * Правится вместе с каждой строкой журнала вызовов, в той же транзакции. Сюда входит и потраченное,
 * и отложенное под вызовы, которые ещё идут или ждут стоимости. Пишет {@see \XDep\AiBundle\Journal\CallJournal}.
 */
#[ORM\Entity(readOnly: true)]
#[ORM\Table(name: 'xdep_ai_day')]
class DayTotal
{
    /** День в виде «ГГГГ-ММ-ДД» — тот, в который вызов начат. */
    #[ORM\Id]
    #[ORM\Column(length: 10)]
    public string $day;

    #[ORM\Id]
    #[ORM\Column(length: 64)]
    public string $skill;

    #[ORM\Id]
    #[ORM\Column(length: 8)]
    public string $caller;

    #[ORM\Column(name: 'micro_rub', type: Types::BIGINT)]
    public int $microRub = 0;
}
