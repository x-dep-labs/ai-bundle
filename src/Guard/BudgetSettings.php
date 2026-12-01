<?php

declare(strict_types=1);

namespace XDep\AiBundle\Guard;

/**
 * Бюджет ИИ, как он задан сейчас. Суммы — в миллионных долях рубля.
 */
final readonly class BudgetSettings
{
    /**
     * @param array<string, int|null> $limits    период из {@see Period} → предел; null — предела нет
     * @param int|null                $guestsDay сколько за день могут потратить все гости вместе
     * @param array<string, int>      $shares    ключ навыка → его доля в каждом пределе, проценты
     * @param array<string, string>   $marks     о каких порогах уже сообщено: «вид:период:область» → имя периода
     */
    public function __construct(
        public array $limits = [],
        public ?int $guestsDay = null,
        public int $warnPercent = 80,
        public array $shares = [],
        public array $marks = [],
    ) {
    }

    public function limit(string $period): ?int
    {
        return $this->limits[$period] ?? null;
    }

    /**
     * Предел навыка в периоде: его доля общего предела. null — у навыка своего предела нет.
     */
    public function skillLimit(string $period, string $skill): ?int
    {
        $limit = $this->limit($period);

        return null === $limit || !isset($this->shares[$skill]) ? null : intdiv($limit * $this->shares[$skill], 100);
    }

    /**
     * Задан ли хоть один предел на день, неделю или месяц. Без него бюджет закрыт: вызовы отклоняются.
     */
    public function isSet(): bool
    {
        return [] !== array_filter($this->limits, static fn (?int $limit): bool => null !== $limit);
    }
}
