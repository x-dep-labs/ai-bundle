<?php

declare(strict_types=1);

namespace XDep\AiBundle\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * Бюджет ИИ: одна строка на всю установку. Пока её нет, бюджет не задан.
 *
 * Строка служит ещё и замком: допуск вызова блокирует её на время проверки, поэтому два одновременных
 * вызова не могут оба пройти в последний остаток. Читает и пишет её {@see \XDep\AiBundle\Guard\BudgetStore}.
 */
#[ORM\Entity(readOnly: true)]
#[ORM\Table(name: 'xdep_ai_budget')]
class Budget
{
    #[ORM\Id]
    #[ORM\Column(type: Types::SMALLINT)]
    public int $id = 1;

    /** Предел расхода за календарный день, миллионные доли рубля. Пусто — предела нет. */
    #[ORM\Column(name: 'day_micro_rub', type: Types::BIGINT, nullable: true)]
    public ?int $dayMicroRub = null;

    #[ORM\Column(name: 'week_micro_rub', type: Types::BIGINT, nullable: true)]
    public ?int $weekMicroRub = null;

    #[ORM\Column(name: 'month_micro_rub', type: Types::BIGINT, nullable: true)]
    public ?int $monthMicroRub = null;

    /** Сколько за день могут потратить все гости вместе. */
    #[ORM\Column(name: 'guests_day_micro_rub', type: Types::BIGINT, nullable: true)]
    public ?int $guestsDayMicroRub = null;

    /** На какой доле предела приходит предупреждение, проценты. */
    #[ORM\Column(name: 'warn_percent', type: Types::SMALLINT)]
    public int $warnPercent = 80;

    /** Доли навыков в каждом пределе: JSON «ключ навыка → проценты». */
    #[ORM\Column(type: Types::TEXT)]
    public string $shares = '{}';

    /** О каких порогах уже сообщено в текущих периодах: JSON. */
    #[ORM\Column(type: Types::TEXT)]
    public string $marks = '{}';

    #[ORM\Column(name: 'updated_at', type: Types::DATETIME_IMMUTABLE)]
    public \DateTimeImmutable $updatedAt;

    #[ORM\Column(name: 'updated_by', length: 128)]
    public string $updatedBy;
}
