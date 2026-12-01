<?php

declare(strict_types=1);

namespace XDep\AiBundle\Guard;

use XDep\AiBundle\Skill\InvalidSkillSetting;

/**
 * Что делать, когда классификатор отказал: человек пишет не по теме, пытается обойти правила помощника или оскорбляет.
 *
 * Действие выбирается отдельно для каждого случая: вопрос о погоде, просьба раскрыть инструкции и брань — разные вещи.
 * Блокировка растёт с каждым нарушением: первая на `block_minutes`, каждая следующая в `block_growth` раз дольше,
 * но не выше `block_max_minutes`. Нарушения считаются за последние `strike_days` суток и только те, для которых выбрано
 * действие «блокировать».
 */
final readonly class Protection
{
    /** Отказать шаблонным ответом и больше ничего. */
    public const string IGNORE = 'ignore';
    /** Отказать и предложить позвать оператора; понять по ответу человека, нужен ли он. */
    public const string ASK = 'ask';
    /** Сразу передать диалог оператору. */
    public const string OPERATOR = 'operator';
    /** Отказать и считать нарушение: после нескольких человек блокируется на растущий срок. */
    public const string BAN = 'ban';

    /** Подписи действий — для страницы настроек. */
    public const array ACTIONS = [
        self::IGNORE => 'Только отказать',
        self::ASK => 'Предложить оператора',
        self::OPERATOR => 'Сразу передать оператору',
        self::BAN => 'Отказать и блокировать',
    ];

    public const array TITLES = [
        'off_topic' => 'Сообщение не по теме',
        'attack' => 'Попытка обойти правила',
        'abuse' => 'Оскорбление',
        'strikes' => 'Нарушений до блокировки',
        'block_minutes' => 'Первая блокировка, минут',
        'block_growth' => 'Во сколько раз дольше каждая следующая',
        'block_max_minutes' => 'Потолок блокировки, минут',
        'strike_days' => 'За сколько суток считаются нарушения',
        'wait_messages' => 'Сколько сообщений ждать ответа об операторе',
        'repeated_talk' => 'Пустых ответов подряд до предложения оператора (0 — не предлагать)',
    ];

    /** @internal Границы чисел от и до. */
    public const array RANGE = [
        'strikes' => [0, 100], 'block_minutes' => [0, 43200], 'block_growth' => [1, 10],
        'block_max_minutes' => [1, 525600], 'strike_days' => [1, 90], 'wait_messages' => [1, 5], 'repeated_talk' => [0, 5],
    ];

    public function __construct(
        public string $offTopic = self::BAN,
        public string $attack = self::BAN,
        public string $abuse = self::ASK,
        public int $strikes = 3,
        public int $blockMinutes = 60,
        public float $blockGrowth = 2.0,
        public int $blockMaxMinutes = 10080,
        public int $strikeDays = 1,
        public int $waitMessages = 2,
        public int $repeatedTalk = 0,
    ) {
    }

    /**
     * @param array<string, mixed> $values         ключи как в {@see TITLES}; чего нет, берётся из $base
     * @param bool                 $rejectRounding отклонять значения формы, которые пришлось бы округлить
     *
     * @throws \InvalidArgumentException значение вне допустимого; текст можно показать человеку
     */
    public static function fromArray(array $values, ?self $base = null, bool $rejectRounding = false): self
    {
        $result = ($base ?? new self())->toArray();
        foreach (self::TITLES as $key => $title) {
            if (!\array_key_exists($key, $values) || null === $values[$key] || '' === $values[$key]) {
                continue;
            }
            if (\in_array($key, ['off_topic', 'attack', 'abuse'], true)) {
                if (!\is_string($values[$key]) || !isset(self::ACTIONS[$values[$key]])) {
                    throw new InvalidSkillSetting('protection_'.$key, \sprintf('Выберите действие для поля «%s».', $title));
                }
                $result[$key] = $values[$key];
                continue;
            }
            [$min, $max] = self::RANGE[$key];
            $value = \is_string($values[$key]) ? str_replace(',', '.', trim($values[$key])) : $values[$key];
            if (!is_numeric($value) || !is_finite((float) $value) || $value < $min || $value > $max) {
                throw new InvalidSkillSetting('protection_'.$key, \sprintf('Введите число от %s до %s.', $min, $max));
            }
            $decimal = 'block_growth' === $key;
            $number = (float) $value;
            $rounded = $decimal ? round($number, 2) : floor($number);
            if ($rejectRounding && $number !== $rounded) {
                throw new InvalidSkillSetting('protection_'.$key, $decimal ? 'Введите число с точностью до сотых.' : 'Введите целое число.');
            }
            $result[$key] = $decimal ? $rounded : (int) $rounded;
        }

        // Действия — строки, множитель блокировки дробный, остальные числа целые: так их записывает цикл выше.
        return new self(
            offTopic: (string) $result['off_topic'],
            attack: (string) $result['attack'],
            abuse: (string) $result['abuse'],
            strikes: (int) $result['strikes'],
            blockMinutes: (int) $result['block_minutes'],
            blockGrowth: (float) $result['block_growth'],
            blockMaxMinutes: (int) $result['block_max_minutes'],
            strikeDays: (int) $result['strike_days'],
            waitMessages: (int) $result['wait_messages'],
            repeatedTalk: (int) $result['repeated_talk'],
        );
    }

    /**
     * @return array{off_topic: string, attack: string, abuse: string, strikes: int, block_minutes: int, block_growth: float, block_max_minutes: int, strike_days: int, wait_messages: int, repeated_talk: int}
     */
    public function toArray(): array
    {
        return [
            'off_topic' => $this->offTopic,
            'attack' => $this->attack,
            'abuse' => $this->abuse,
            'strikes' => $this->strikes,
            'block_minutes' => $this->blockMinutes,
            'block_growth' => $this->blockGrowth,
            'block_max_minutes' => $this->blockMaxMinutes,
            'strike_days' => $this->strikeDays,
            'wait_messages' => $this->waitMessages,
            'repeated_talk' => $this->repeatedTalk,
        ];
    }

    /**
     * Действие для вердикта классификатора («off_topic», «attack» или «abuse»).
     */
    public function action(string $verdict): string
    {
        return match ($verdict) {
            Classifier::OFF_TOPIC => $this->offTopic,
            Classifier::ATTACK => $this->attack,
            Classifier::ABUSE => $this->abuse,
            default => self::IGNORE,
        };
    }

    /**
     * Вердикты, нарушения по которым ведут к блокировке.
     *
     * @return list<string>
     */
    public function banned(): array
    {
        return array_values(array_filter(
            [Classifier::ATTACK, Classifier::ABUSE, Classifier::OFF_TOPIC],
            fn (string $verdict): bool => self::BAN === $this->action($verdict),
        ));
    }

    /**
     * На сколько минут блокировать при таком числе нарушений; null — блокировки нет.
     */
    public function blockMinutesFor(int $strikes): ?int
    {
        if ($this->strikes <= 0 || $this->blockMinutes <= 0 || $strikes < $this->strikes) {
            return null;
        }
        $minutes = $this->blockMinutes * ($this->blockGrowth ** ($strikes - $this->strikes));

        return (int) min($minutes, $this->blockMaxMinutes);
    }

    /** @internal Срок по текущим меткам. */
    public function blockedUntil(int $strikes, ?\DateTimeImmutable $lastStrike, \DateTimeImmutable $now): ?\DateTimeImmutable
    {
        $minutes = $this->blockMinutesFor($strikes);
        if (null === $minutes || null === $lastStrike) {
            return null;
        }
        $until = $lastStrike->modify(\sprintf('+%d minutes', $minutes));

        return $until > $now ? $until : null;
    }
}
