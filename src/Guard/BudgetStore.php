<?php

declare(strict_types=1);

namespace XDep\AiBundle\Guard;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\RetryableException;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\DBAL\Types\Types;
use Symfony\Component\Clock\ClockInterface;
use XDep\AiBundle\Entity\ChangeRecord;
use XDep\AiBundle\State\ChangeLog;

/**
 * Бюджет ИИ: чтение, сохранение и замок на время проверки.
 *
 * Строка в таблице одна. Бюджет закрыт по умолчанию: пока в строке нет ни одного предела (день, неделя, месяц),
 * вызовы отклоняются. Если строки ещё нет, действует начальный бюджет из конфигурации (`xdep_ai.budget`); при первом
 * допуске вызова он записывается в строку, и с этого момента правка на странице имеет приоритет над конфигурацией.
 */
final class BudgetStore
{
    public const string SCOPE = 'budget';
    private const string TABLE = 'xdep_ai_budget';
    private const string INITIAL_AUTHOR = 'конфигурация';
    /** Верхняя граница суммы в настройках, рубли: защита от опечатки. */
    private const float MAX_RUB = 100_000_000.0;

    /**
     * @param array{day_rub?: float|int|null, week_rub?: float|int|null, month_rub?: float|int|null} $initial начальный бюджет из конфигурации, рубли
     */
    public function __construct(
        private readonly Connection $db,
        private readonly ChangeLog $changes,
        private readonly ClockInterface $clock,
        private readonly array $initial = [],
    ) {
    }

    /**
     * Проверяет начальный бюджет из конфигурации так же, как сохранение на странице.
     *
     * @param array<string, float|int|null> $initial
     *
     * @return array<string, int|null> период → миллионные доли рубля
     *
     * @throws \InvalidArgumentException
     */
    public static function checkedInitial(array $initial): array
    {
        return self::limitsOf([Period::DAY => $initial['day_rub'] ?? null, Period::WEEK => $initial['week_rub'] ?? null, Period::MONTH => $initial['month_rub'] ?? null]);
    }

    /**
     * Берёт замок на строку бюджета до конца текущей транзакции.
     *
     * Возвращает false, если строки ещё нет. Без транзакции замок отпускается сразу.
     */
    public function lock(bool $seedInitial = true): bool
    {
        $initial = $seedInitial ? $this->initialSettings() : null;
        if (null !== $initial && $this->db->getDatabasePlatform() instanceof AbstractMySQLPlatform) {
            // Одна операция создаёт строку или блокирует существующую. FOR UPDATE на пустом месте
            // позволил бы обеим транзакциям захватить промежуток перед одновременной вставкой.
            $this->insertRow($initial, self::INITIAL_AUTHOR, keepExisting: true);

            return true;
        }
        if ($this->lockExisting()) {
            return true;
        }
        if (null === $initial) {
            return false;
        }

        try {
            // Начальный бюджет задан конфигурацией, поэтому отдельной записи в журнале изменений нет.
            $this->db->transactional(fn () => $this->insertRow($initial, self::INITIAL_AUTHOR));
        } catch (UniqueConstraintViolationException) {
            // Строку уже записал другой вызов или администратор.
        }

        return $this->lockExisting();
    }

    private function lockExisting(): bool
    {
        if ($this->db->getDatabasePlatform() instanceof SQLitePlatform) {
            return 0 !== $this->db->executeStatement('UPDATE '.self::TABLE.' SET id = id WHERE id = 1');
        }

        return false !== $this->db->fetchOne('SELECT id FROM '.self::TABLE.' WHERE id = 1 FOR UPDATE');
    }

    /**
     * Начальный бюджет из конфигурации, если строки в таблице ещё нет.
     */
    private function initialSettings(): ?BudgetSettings
    {
        $limits = self::checkedInitial($this->initial);
        $settings = new BudgetSettings($limits);

        return $settings->isSet() ? $settings : null;
    }

    /**
     * Записана ли строка бюджета. Нет — действует начальный бюджет из конфигурации, если он задан.
     */
    public function isSaved(): bool
    {
        return false !== $this->db->fetchOne('SELECT 1 FROM '.self::TABLE.' WHERE id = 1');
    }

    public function current(): ?BudgetSettings
    {
        $row = $this->db->fetchAssociative('SELECT * FROM '.self::TABLE.' WHERE id = 1');
        if (false === $row) {
            return $this->initialSettings();
        }
        $amount = static fn (mixed $value): ?int => null === $value ? null : (int) $value;

        return new BudgetSettings(
            [
                Period::DAY => $amount($row['day_micro_rub']),
                Period::WEEK => $amount($row['week_micro_rub']),
                Period::MONTH => $amount($row['month_micro_rub']),
            ],
            $amount($row['guests_day_micro_rub']),
            (int) $row['warn_percent'],
            array_map('intval', self::decode($row['shares'])),
            array_map('strval', self::decode($row['marks'])),
        );
    }

    /** Отметки об уведомлениях меняются независимо от редактируемых настроек. */
    public static function revision(?BudgetSettings $settings): string
    {
        $shares = $settings->shares ?? [];
        ksort($shares);
        $values = [
            $settings?->limit(Period::DAY), $settings?->limit(Period::WEEK), $settings?->limit(Period::MONTH),
            $settings?->guestsDay, $settings->warnPercent ?? 80, $shares,
        ];

        return hash('sha256', json_encode($values, \JSON_THROW_ON_ERROR));
    }

    /**
     * Запоминает, о каких порогах уже сообщено. Вызывается под замком.
     *
     * @param array<string, string> $marks
     */
    public function mark(array $marks): void
    {
        $this->db->update(self::TABLE, ['marks' => json_encode($marks, \JSON_THROW_ON_ERROR)], ['id' => 1]);
    }

    /**
     * Сохраняет бюджет. Отметки о порогах сбрасываются: после повышения предела вызовы идут снова,
     * а о новом пороге будет сообщено заново.
     *
     * @param array<string, float|int|string|null> $limits    период → рубли; пусто — предела нет
     * @param bool|float|int|string|null           $guestsDay рубли в день на всех гостей; пусто — предела нет
     * @param array<string, float|int|string|null> $shares    ключ навыка → проценты; пусто — у навыка своего предела нет
     *
     * @throws \InvalidArgumentException значения не прошли проверку; текст можно показать человеку
     * @throws BudgetConflict            сохранённые настройки отличаются от тех, которые открыли в форме
     */
    public function save(array $limits, mixed $guestsDay, mixed $warnPercent, array $shares, string $reason, string $author, ?string $revision = null): BudgetSettings
    {
        $reason = trim($reason);
        if ('' === $reason) {
            throw new \InvalidArgumentException('Укажите, зачем меняется бюджет.');
        }
        $amounts = self::limitsOf($limits);
        $guests = self::microRub($guestsDay, 'Предел гостей на день');
        if (null !== $guests && isset($amounts[Period::DAY]) && $guests > $amounts[Period::DAY]) {
            throw new \InvalidArgumentException('Предел гостей не может быть больше общего предела на день.');
        }
        $warn = is_numeric($warnPercent) ? (int) $warnPercent : 0;
        if ($warn < 1 || $warn > 99 || (null !== $revision && (float) $warnPercent !== (float) $warn)) {
            throw new \InvalidArgumentException('Порог предупреждения — целое число от 1 до 99 процентов.');
        }
        $percents = [];
        foreach ($shares as $skill => $share) {
            if (null === $share || '' === $share) {
                continue;
            }
            if (!is_numeric($share) || $share < 1 || $share > 100 || (null !== $revision && (float) $share !== (float) (int) $share)) {
                throw new \InvalidArgumentException(\sprintf('Доля навыка «%s» — целое число от 1 до 100 процентов.', $skill));
            }
            $percents[(string) $skill] = (int) $share;
        }

        $settings = new BudgetSettings($amounts, $guests, $warn, $percents);
        $persist = function () use ($settings, $reason, $author, $revision): void {
            if (null !== $revision) {
                $this->db->executeStatement('UPDATE '.self::TABLE.' SET id = id WHERE id = 1');
                if (!hash_equals(self::revision($this->current()), $revision)) {
                    throw new BudgetConflict('Бюджет изменился, пока форма была открыта. Сейчас в форме действующие значения. Внесите свои изменения ещё раз.');
                }
            }
            $this->db->delete(self::TABLE, ['id' => 1]);
            $this->insertRow($settings, $author);
            $this->changes->add(self::SCOPE, ChangeRecord::SETTINGS, $reason.'. '.self::summary($settings), $author);
        };
        try {
            $this->db->transactional($persist);
        } catch (RetryableException|UniqueConstraintViolationException $e) {
            if (null === $revision) {
                throw $e;
            }
            // Не было строки бюджета либо она менялась одновременно. Снова проверяем ревизию под замком.
            $this->db->transactional($persist);
        }

        return $settings;
    }

    private function insertRow(BudgetSettings $settings, string $author, bool $keepExisting = false): void
    {
        $row = [
            'id' => 1,
            'day_micro_rub' => $settings->limit(Period::DAY),
            'week_micro_rub' => $settings->limit(Period::WEEK),
            'month_micro_rub' => $settings->limit(Period::MONTH),
            'guests_day_micro_rub' => $settings->guestsDay,
            'warn_percent' => $settings->warnPercent,
            'shares' => json_encode($settings->shares, \JSON_THROW_ON_ERROR | \JSON_FORCE_OBJECT),
            'marks' => '{}',
            'updated_at' => $this->clock->now(),
            'updated_by' => mb_substr($author, 0, 128),
        ];
        $types = ['updated_at' => Types::DATETIME_IMMUTABLE];
        if ($keepExisting) {
            $columns = array_keys($row);
            $this->db->executeStatement(
                'INSERT INTO '.self::TABLE.' ('.implode(', ', $columns).') VALUES (:'.implode(', :', $columns).') ON DUPLICATE KEY UPDATE id = id',
                $row, $types,
            );

            return;
        }
        $this->db->insert(self::TABLE, $row, $types);
    }

    /**
     * @param array<string, float|int|string|null> $limits период → рубли
     *
     * @return array<string, int|null>
     */
    private static function limitsOf(array $limits): array
    {
        $amounts = [];
        foreach (Period::ALL as $period) {
            $amounts[$period] = self::microRub($limits[$period] ?? null, 'Предел на '.Period::TITLES[$period]);
        }
        $set = array_filter($amounts, static fn (?int $amount): bool => null !== $amount);
        if ($set !== self::sorted($set)) {
            throw new \InvalidArgumentException('Предел на день не может быть больше недельного, а недельный — больше месячного.');
        }

        return $amounts;
    }

    public static function summary(BudgetSettings $settings): string
    {
        $rub = static fn (?int $amount): string => null === $amount ? 'без предела' : number_format($amount / 1_000_000, 2, ',', ' ').' ₽';
        $parts = [];
        foreach (Period::ALL as $period) {
            $parts[] = Period::TITLES[$period].' — '.$rub($settings->limit($period));
        }
        $parts[] = 'гости в день — '.$rub($settings->guestsDay);
        foreach ($settings->shares as $skill => $share) {
            $parts[] = \sprintf('доля «%s» — %d %%', $skill, $share);
        }

        return 'Бюджет: '.implode(', ', $parts);
    }

    private static function microRub(mixed $value, string $title): ?int
    {
        if (null === $value || '' === $value || (\is_string($value) && '' === trim($value))) {
            return null;
        }
        $number = \is_string($value) ? str_replace([' ', ','], ['', '.'], trim($value)) : $value;
        if (!is_numeric($number) || $number <= 0) {
            throw new \InvalidArgumentException(\sprintf('«%s» — сумма в рублях больше нуля. Пустое поле — без предела.', $title));
        }
        if ($number > self::MAX_RUB) {
            throw new \InvalidArgumentException(\sprintf('«%s» — сумма до %s ₽.', $title, number_format(self::MAX_RUB, 0, ',', ' ')));
        }

        $microRub = (int) round((float) $number * 1_000_000);
        if (0 === $microRub) {
            throw new \InvalidArgumentException(\sprintf('«%s» — укажите сумму не меньше 0,000001 ₽. Пустое поле — без предела.', $title));
        }

        return $microRub;
    }

    /**
     * @param array<string, int> $amounts
     *
     * @return array<string, int>
     */
    private static function sorted(array $amounts): array
    {
        $values = array_values($amounts);
        sort($values);

        return array_combine(array_keys($amounts), $values);
    }

    /**
     * @return array<string, mixed>
     */
    private static function decode(mixed $json): array
    {
        $data = \is_string($json) ? json_decode($json, true) : null;

        return \is_array($data) ? $data : [];
    }
}
