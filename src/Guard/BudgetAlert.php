<?php

declare(strict_types=1);

namespace XDep\AiBundle\Guard;

/**
 * Событие: расход дошёл до порога бюджета. Приходит один раз за период на каждый порог.
 *
 * Кому и каким каналом об этом сообщить, решает проект: модуль только отправляет событие.
 * Суммы — в миллионных долях рубля. В расход входит и отложенное под вызовы, которые ещё идут.
 */
final readonly class BudgetAlert
{
    /** Мягкий порог: расход дошёл до доли предела, заданной в бюджете. ИИ работает. */
    public const string WARN = 'warn';
    /** Жёсткий порог: вызов не поместился в остаток. ИИ в этой области остановлен до конца периода. */
    public const string STOP = 'stop';

    public const string ALL = 'all';
    public const string GUESTS = 'guests';

    /**
     * @param string             $kind   {@see WARN} или {@see STOP}
     * @param string             $period период из {@see Period}
     * @param string             $scope  {@see ALL}, {@see GUESTS} или «skill:ключ навыка»
     * @param \DateTimeImmutable $until  когда период закончится и расход начнёт считаться заново
     */
    public function __construct(
        public string $kind,
        public string $period,
        public string $scope,
        public int $spentMicroRub,
        public int $limitMicroRub,
        public \DateTimeImmutable $until,
    ) {
    }

    public function describe(): string
    {
        $scope = match (true) {
            self::ALL === $this->scope => 'общий бюджет',
            self::GUESTS === $this->scope => 'бюджет гостей',
            default => 'доля навыка «'.substr($this->scope, 6).'»',
        };

        return \sprintf(
            '%s, %s: %s из %s ₽%s',
            $scope,
            Period::TITLES[$this->period] ?? $this->period,
            number_format($this->spentMicroRub / 1_000_000, 2, ',', ' '),
            number_format($this->limitMicroRub / 1_000_000, 2, ',', ' '),
            self::STOP === $this->kind ? '. Вызовы остановлены до '.$this->until->format('d.m H:i') : '',
        );
    }
}
