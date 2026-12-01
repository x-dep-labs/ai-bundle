<?php

declare(strict_types=1);

namespace XDep\AiBundle\Journal;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\DBAL\Query\QueryBuilder;
use Doctrine\DBAL\Types\Types;
use Symfony\Component\Clock\ClockInterface;
use XDep\AiBundle\Entity\CallRecord;
use XDep\AiBundle\Gateway\Call;
use XDep\AiBundle\Gateway\ChatRequest;
use XDep\AiBundle\Gateway\Usage;
use XDep\AiBundle\Guard\Period;

/**
 * Журнал обращений к провайдеру.
 *
 * Строка открывается до обращения и закрывается после него, поэтому вызова без строки не бывает,
 * а оборванный вызов остаётся виден как незакрытый. Запись идёт прямым запросом, мимо ORM:
 * журнал не должен сохранять заодно чужие несохранённые объекты проекта.
 *
 * Журнал — единственный учёт денег. Рядом с ним ведутся дневные итоги: они правятся той же транзакцией,
 * что и строка журнала, и нужны только затем, чтобы бюджет перед вызовом считался по десяткам строк, а не по всем вызовам месяца.
 */
final class CallJournal
{
    private const string TABLE = 'xdep_ai_call';
    private const string PARDONS = 'xdep_ai_pardon';
    /** Дневные итоги: сколько занято в бюджете за день навыком и видом собеседника. */
    private const string DAYS = 'xdep_ai_day';
    /**
     * Строка, не закрытая за это время, — след процесса, который умер посреди вызова: сам вызов столько не живёт.
     * Провайдер такой вызов мог принять и посчитать, поэтому сверка ищет его так же, как оборванный.
     */
    private const int ABANDONED_AFTER_SECONDS = 600;
    private const string AWAITING = 'cost_pending = :pending OR (outcome = :started AND created_at < :stale)';
    /**
     * Сколько вызов занимает в бюджете. Пока он идёт или его стоимость неизвестна — большее из резерва
     * и стоимости: провайдер мог потратить всё отложенное. Когда стоимость пришла, считается она.
     */
    private const string HAS_RESERVE = '(outcome = :started OR cost_pending = :yes) AND reserved_micro_rub > cost_micro_rub';
    private const string AMOUNT = 'CASE WHEN '.self::HAS_RESERVE.' THEN reserved_micro_rub ELSE cost_micro_rub END';

    private ?bool $pardonCheckpointAvailable = null;

    /** @internal служебный член модуля, проекту не нужен */
    public function __construct(
        private readonly Connection $db,
        private readonly ClockInterface $clock,
    ) {
    }

    /**
     * @param int $reserveMicroRub сколько отложено под вызов; держится, пока вызов идёт или его стоимость неизвестна
     *
     * @internal служебный член модуля, проекту не нужен
     */
    public function open(Call $call, int $attempt, int $reserveMicroRub = 0, ?string $providerContext = null): int
    {
        return $this->db->transactional(function () use ($call, $attempt, $reserveMicroRub, $providerContext): int {
            $now = $this->clock->now();
            $this->insert($call, $attempt, CallRecord::STARTED, null, $reserveMicroRub, $now, $providerContext);
            $id = (int) $this->db->lastInsertId();
            $this->book($now->format('Y-m-d'), (string) self::cut($call->skill, 64), (string) self::cut($call->caller, 8), $reserveMicroRub);

            return $id;
        });
    }

    /** @internal служебный член модуля, проекту не нужен */
    public function refused(Call $call, int $attempt, string $reason): void
    {
        $this->insert($call, $attempt, CallRecord::REFUSED, $reason, 0, $this->clock->now());
    }

    /** @internal служебный член модуля, проекту не нужен */
    public function close(
        int $id,
        string $outcome,
        int $durationMs,
        Usage $usage,
        ?string $reason = null,
        ?int $httpStatus = null,
        ?string $errorType = null,
        ?string $requestId = null,
        ?string $finishReason = null,
        ?string $modelUsed = null,
        ?int $firstTokenMs = null,
        bool $costPending = false,
    ): void {
        $this->change($id, [
            'outcome' => $outcome,
            'reason' => $reason,
            'http_status' => $httpStatus,
            'error_type' => self::cut($errorType, 64),
            'request_id' => self::cut($requestId, 64),
            'finish_reason' => self::cut($finishReason, 32),
            'model_used' => self::cut($modelUsed, 128),
            'prompt_tokens' => $usage->promptTokens,
            'completion_tokens' => $usage->completionTokens,
            'cached_tokens' => $usage->cachedTokens,
            'reasoning_tokens' => $usage->reasoningTokens,
            'cost_micro_rub' => $usage->costMicroRub(),
            'cost_pending' => $costPending,
            'duration_ms' => $durationMs,
            'first_token_ms' => $firstTokenMs,
        ]);
    }

    /**
     * Вызовы, стоимость которых провайдер в ответе не сообщил. Старые первыми.
     *
     * У вызова, оборванного до первого слова, нет и номера запроса: его ищут в журнале провайдера
     * по метке собеседника и времени.
     *
     * Сюда же входят строки, которые так и не закрылись: процесс умер посреди вызова.
     *
     * @return list<array{id: int, request_id: string|null, subject: string|null, provider_context: string|null, model: string, created_at: \DateTimeImmutable, duration_ms: int, abandoned: bool}>
     *
     * @internal служебный член модуля, проекту не нужен
     */
    public function awaitingCost(int $limit = 50, int $after = 0, bool $leastRecentlyAttempted = false): array
    {
        $query = $this->db->createQueryBuilder()
            ->select('id', 'request_id', 'subject', 'provider_context', 'model', 'created_at', 'duration_ms', 'outcome')
            ->from(self::TABLE)
            ->where('('.self::AWAITING.')')
            ->andWhere('id > :after')
            ->setParameter('pending', true, Types::BOOLEAN)
            ->setParameter('after', $after, Types::INTEGER)
            ->setParameter('started', CallRecord::STARTED)
            ->setParameter('stale', $this->abandonedBefore(), Types::DATETIME_IMMUTABLE)
            ->setMaxResults($limit);
        if ($leastRecentlyAttempted) {
            $query
                ->addOrderBy('COALESCE(reconcile_attempted_at, created_at)', 'ASC')
                ->addOrderBy('CASE WHEN reconcile_attempted_at IS NULL THEN 0 ELSE 1 END', 'ASC');
        }
        $rows = $query->addOrderBy('id', 'ASC')->executeQuery()->fetchAllAssociative();
        $zone = $this->clock->now()->getTimezone();

        return array_map(static fn (array $row): array => [
            'id' => (int) $row['id'],
            'request_id' => null === $row['request_id'] ? null : (string) $row['request_id'],
            'subject' => null === $row['subject'] ? null : (string) $row['subject'],
            'provider_context' => null === $row['provider_context'] ? null : (string) $row['provider_context'],
            'model' => (string) $row['model'],
            'created_at' => new \DateTimeImmutable((string) $row['created_at'], $zone),
            'duration_ms' => (int) $row['duration_ms'],
            'abandoned' => CallRecord::STARTED === $row['outcome'],
        ], $rows);
    }

    /** @internal служебный член модуля, проекту не нужен */
    public function markCostAttempt(int $id): void
    {
        $this->db->createQueryBuilder()
            ->update(self::TABLE)
            ->set('reconcile_attempted_at', ':attempted')
            ->where('id = :id')
            ->andWhere('('.self::AWAITING.')')
            ->setParameter('attempted', $this->clock->now(), Types::DATETIME_IMMUTABLE)
            ->setParameter('id', $id, Types::INTEGER)
            ->setParameter('pending', true, Types::BOOLEAN)
            ->setParameter('started', CallRecord::STARTED)
            ->setParameter('stale', $this->abandonedBefore(), Types::DATETIME_IMMUTABLE)
            ->executeStatement();
    }

    /**
     * Строка так и осталась открытой: закрываем её как сбой, чтобы она не числилась идущим вызовом.
     */
    /**
     * Что решил классификатор. Подходящая метка в режиме применения учитывается для временной блокировки.
     *
     * @param array<string, float|string> $scores
     *
     * @internal служебный член модуля, проекту не нужен
     */
    public function verdict(int $id, string $verdict, bool $enforced, array $scores): void
    {
        $this->db->update(
            self::TABLE,
            ['verdict' => self::cut($verdict, 16), 'enforced' => $enforced, 'scores' => json_encode($scores, \JSON_UNESCAPED_UNICODE)],
            ['id' => $id],
            ['enforced' => Types::BOOLEAN],
        );
    }

    /**
     * Сколько решений классификатора каждого вида записано с указанного времени, без эталонных прогонов.
     *
     * @return array{checked: int, attack: int, abuse: int, off_topic: int, enforced: int, missed: int}
     *
     * @internal служебный член модуля, проекту не нужен
     */
    public function verdictCounts(\DateTimeImmutable $since, ?\DateTimeImmutable $until = null, ?string $skill = null): array
    {
        $sql = "SELECT COUNT(*) AS checked, SUM(CASE WHEN verdict = 'attack' THEN 1 ELSE 0 END) AS attack, SUM(CASE WHEN verdict = 'abuse' THEN 1 ELSE 0 END) AS abuse, SUM(CASE WHEN verdict = 'off_topic' THEN 1 ELSE 0 END) AS off_topic,"
            .' SUM(CASE WHEN enforced = ? THEN 1 ELSE 0 END) AS enforced, SUM(CASE WHEN verdict IS NULL THEN 1 ELSE 0 END) AS missed'
            .' FROM '.self::TABLE.' WHERE role = ? AND created_at >= ? AND outcome <> ? AND caller <> ?';
        $params = [true, 'classifier', $since, CallRecord::REFUSED, Call::EVAL];
        $types = [Types::BOOLEAN, Types::STRING, Types::DATETIME_IMMUTABLE, Types::STRING, Types::STRING];
        if (null !== $until) {
            $sql .= ' AND created_at < ?';
            $params[] = $until;
            $types[] = Types::DATETIME_IMMUTABLE;
        }
        if (null !== $skill) {
            $sql .= ' AND skill = ?';
            $params[] = $skill;
            $types[] = Types::STRING;
        }
        $row = $this->db->fetchAssociative($sql, $params, $types) ?: [];

        return array_map('intval', ['checked' => $row['checked'] ?? 0, 'attack' => $row['attack'] ?? 0, 'abuse' => $row['abuse'] ?? 0, 'off_topic' => $row['off_topic'] ?? 0, 'enforced' => $row['enforced'] ?? 0, 'missed' => $row['missed'] ?? 0]);
    }

    /** @internal служебный член модуля, проекту не нужен */
    public function closeAbandoned(int $id): void
    {
        $this->change($id, ['outcome' => CallRecord::FAILED, 'reason' => 'abandoned'], onlyIf: CallRecord::STARTED);
    }

    /**
     * Какие из номеров запросов провайдера уже записаны в журнале.
     *
     * @param list<string> $requestIds
     *
     * @return list<string>
     *
     * @internal служебный член модуля, проекту не нужен
     */
    public function knownRequestIds(array $requestIds): array
    {
        if ([] === $requestIds) {
            return [];
        }

        return array_map('strval', $this->db->createQueryBuilder()
            ->select('request_id')
            ->from(self::TABLE)
            ->where('request_id IN (:ids)')
            ->setParameter('ids', $requestIds, ArrayParameterType::STRING)
            ->executeQuery()
            ->fetchFirstColumn());
    }

    /** @internal служебный член модуля, проекту не нужен */
    public function awaitingCostCount(?string $skill = null, ?\DateTimeImmutable $since = null, ?\DateTimeImmutable $until = null): int
    {
        $query = $this->db->createQueryBuilder()
            ->select('COUNT(*)')
            ->from(self::TABLE)
            ->where('('.self::AWAITING.')')
            ->setParameter('pending', true, Types::BOOLEAN)
            ->setParameter('started', CallRecord::STARTED)
            ->setParameter('stale', $this->abandonedBefore(), Types::DATETIME_IMMUTABLE);
        if (null !== $skill) {
            $query->andWhere('skill = :skill')->setParameter('skill', $skill);
        }
        if (null !== $since) {
            $query->andWhere('created_at >= :since')->setParameter('since', $since, Types::DATETIME_IMMUTABLE);
        }
        if (null !== $until) {
            $query->andWhere('created_at < :until')->setParameter('until', $until, Types::DATETIME_IMMUTABLE);
        }

        return (int) $query->executeQuery()->fetchOne();
    }

    /**
     * Дописывает расход, который нашёлся в журнале провайдера.
     *
     * @param array{prompt_tokens?: int, completion_tokens?: int, cached_tokens?: int, reasoning_tokens?: int} $tokens
     *
     * @internal служебный член модуля, проекту не нужен
     */
    public function settle(int $id, int $costMicroRub, array $tokens, ?string $provider, ?string $requestId = null): void
    {
        $values = [
            'cost_micro_rub' => $costMicroRub,
            'cost_pending' => false,
            'provider' => self::cut($provider, 64),
        ];
        if (null !== $requestId) {
            // Номер найден в журнале провайдера: у вызова, оборванного до первого слова, своего номера не было.
            $values['request_id'] = self::cut($requestId, 64);
        }
        $this->change($id, $values + $tokens);
    }

    private function abandonedBefore(): \DateTimeImmutable
    {
        return $this->clock->now()->modify('-'.self::ABANDONED_AFTER_SECONDS.' seconds');
    }

    /**
     * Провайдер такого запроса не видел: списывать было нечего.
     *
     * @internal служебный член модуля, проекту не нужен
     */
    public function settleAsUnseen(int $id): void
    {
        $this->change($id, ['cost_pending' => false], onlyNumberless: true);
    }

    /** @internal Номер уже найден, но цена ещё неизвестна. Резерв остаётся. */
    public function rememberRequestId(int $id, string $requestId): void
    {
        $this->change($id, ['request_id' => $requestId, 'cost_pending' => true], onlyNumberless: true);
    }

    /**
     * Расход в миллионных долях рубля с указанного момента: по одному навыку или по всем.
     *
     * @internal служебный член модуля, проекту не нужен
     */
    public function spentMicroRub(\DateTimeImmutable $since, ?string $skill = null, ?\DateTimeImmutable $until = null): int
    {
        return $this->totals($since, $skill, $until)['cost_micro_rub'];
    }

    /**
     * Оплаченные попытки по всем моделям одного хода. Сумма может уточниться после сверки.
     *
     * @return array{cost_micro_rub: int, cost_pending: bool}
     */
    public function turnCost(string $turnId): array
    {
        $totals = $this->db->fetchAssociative(
            'SELECT SUM(cost_micro_rub) AS cost, MAX(CASE WHEN cost_pending = ? OR outcome = ? THEN 1 ELSE 0 END) AS pending
             FROM '.self::TABLE.' WHERE turn_id = ?',
            [true, CallRecord::STARTED, $turnId], [Types::BOOLEAN, Types::STRING, Types::STRING],
        ) ?: [];

        // Выборка с SUM всегда отдаёт строку; без вызовов в ней NULL.
        return ['cost_micro_rub' => (int) ($totals['cost'] ?? 0), 'cost_pending' => (bool) ($totals['pending'] ?? false)];
    }

    /**
     * Расход нескольких ходов (например, всех ходов одного диалога) по моделям. Считаются только попытки, дошедшие до провайдера.
     * Сумма может уточниться после сверки: у модели с неоплаченным или незакрытым вызовом стоит `cost_pending`.
     *
     * @param list<string> $turnIds
     *
     * @return array<string, array{calls: int, cost_micro_rub: int, cost_pending: bool}> ключ — модель, на которую шёл запрос
     */
    public function costByModel(array $turnIds): array
    {
        $result = [];
        foreach (array_chunk(array_values(array_unique($turnIds)), 500) as $chunk) {
            $rows = $this->db->executeQuery(
                'SELECT model, COUNT(*) AS calls, COALESCE(SUM(cost_micro_rub), 0) AS cost,
                        MAX(CASE WHEN cost_pending = ? OR outcome = ? THEN 1 ELSE 0 END) AS pending
                 FROM '.self::TABLE.' WHERE outcome <> ? AND turn_id IN (?) GROUP BY model ORDER BY model',
                [true, CallRecord::STARTED, CallRecord::REFUSED, $chunk],
                [Types::BOOLEAN, Types::STRING, Types::STRING, ArrayParameterType::STRING],
            )->fetchAllAssociative();
            foreach ($rows as $row) {
                $model = (string) $row['model'];
                $result[$model] = [
                    'calls' => ($result[$model]['calls'] ?? 0) + (int) $row['calls'],
                    'cost_micro_rub' => ($result[$model]['cost_micro_rub'] ?? 0) + (int) $row['cost'],
                    'cost_pending' => ($result[$model]['cost_pending'] ?? false) || (bool) $row['pending'],
                ];
            }
        }
        ksort($result);

        return $result;
    }

    /**
     * Сколько ход уже занял в бюджете: оплаченные вызовы и незакрытые резервы. Отказанные попытки не считаются.
     *
     * @internal служебный член модуля, проекту не нужен
     */
    public function turnExposure(string $turnId): int
    {
        return (int) $this->db->fetchOne(
            'SELECT SUM('.self::AMOUNT.') FROM '.self::TABLE.' WHERE turn_id = :turn AND outcome <> :refused',
            ['started' => CallRecord::STARTED, 'yes' => true, 'turn' => $turnId, 'refused' => CallRecord::REFUSED],
            ['yes' => Types::BOOLEAN],
        );
    }

    /**
     * Уже оплаченные вызовы и незакрытые резервы одного изолированного прогона.
     *
     * @internal служебный член модуля, проекту не нужен
     */
    public function evalExposure(string $label): int
    {
        return (int) $this->db->fetchOne(
            'SELECT SUM('.self::AMOUNT.') FROM '.self::TABLE.' WHERE caller = :caller AND subject = :label',
            ['started' => CallRecord::STARTED, 'yes' => true, 'caller' => Call::EVAL, 'label' => $label],
            ['yes' => Types::BOOLEAN],
        );
    }

    public function evalBudgetHit(string $label): bool
    {
        return (bool) $this->db->fetchOne(
            'SELECT 1 FROM '.self::TABLE." WHERE caller = ? AND subject = ? AND reason = 'budget_eval' LIMIT 1",
            [Call::EVAL, $label],
        );
    }

    /**
     * @return array{calls: int, cost_micro_rub: int, pending: int, prompt_tokens: int, completion_tokens: int, cached_tokens: int}
     *
     * @internal служебный член модуля, проекту не нужен
     */
    public function totals(\DateTimeImmutable $since, ?string $skill = null, ?\DateTimeImmutable $until = null): array
    {
        $rows = $this->grouped(null, $since, $skill, $until);

        return $rows[''] ?? ['calls' => 0, 'cost_micro_rub' => 0, 'pending' => 0, 'prompt_tokens' => 0, 'completion_tokens' => 0, 'cached_tokens' => 0];
    }

    /**
     * Итоги по навыкам или по моделям. Считаются только попытки, дошедшие до провайдера.
     *
     * @param string $by «skill» или «model»; иное значение — исключение
     *
     * @return array<string, array{calls: int, cost_micro_rub: int, pending: int, prompt_tokens: int, completion_tokens: int, cached_tokens: int}>
     *
     * @internal служебный член модуля, проекту не нужен
     */
    public function totalsBy(string $by, \DateTimeImmutable $since, ?\DateTimeImmutable $until = null): array
    {
        if (!\in_array($by, ['skill', 'model'], true)) {
            throw new \InvalidArgumentException('Итоги считаются только по навыкам или по моделям.');
        }

        return $this->grouped($by, $since, null, $until);
    }

    /**
     * @return array<string, array{calls: int, cost_micro_rub: int, pending: int, prompt_tokens: int, completion_tokens: int, cached_tokens: int}>
     */
    private function grouped(?string $by, \DateTimeImmutable $since, ?string $skill, ?\DateTimeImmutable $until): array
    {
        $qb = $this->db->createQueryBuilder()
            ->select(
                'COUNT(*) AS calls',
                'COALESCE(SUM(cost_micro_rub), 0) AS cost_micro_rub',
                'COALESCE(SUM(CASE WHEN cost_pending OR outcome = :started THEN 1 ELSE 0 END), 0) AS pending',
                'COALESCE(SUM(prompt_tokens), 0) AS prompt_tokens',
                'COALESCE(SUM(completion_tokens), 0) AS completion_tokens',
                'COALESCE(SUM(cached_tokens), 0) AS cached_tokens',
            )
            ->from(self::TABLE)
            ->where('created_at >= :since')
            ->andWhere('outcome <> :refused')
            ->setParameter('since', $since, Types::DATETIME_IMMUTABLE)
            ->setParameter('refused', CallRecord::REFUSED)
            ->setParameter('started', CallRecord::STARTED);
        if (null !== $until) {
            $qb->andWhere('created_at < :until')->setParameter('until', $until, Types::DATETIME_IMMUTABLE);
        }
        if (null !== $skill) {
            $qb->andWhere('skill = :skill')->setParameter('skill', $skill);
        }
        if (null !== $by) {
            $qb->addSelect($by.' AS grp')->groupBy($by)->orderBy($by);
        }

        $result = [];
        foreach ($qb->executeQuery()->fetchAllAssociative() as $row) {
            $result[(string) ($row['grp'] ?? '')] = [
                'calls' => (int) $row['calls'],
                'cost_micro_rub' => (int) $row['cost_micro_rub'],
                'pending' => (int) $row['pending'],
                'prompt_tokens' => (int) $row['prompt_tokens'],
                'completion_tokens' => (int) $row['completion_tokens'],
                'cached_tokens' => (int) $row['cached_tokens'],
            ];
        }

        return $result;
    }

    private function insert(Call $call, int $attempt, string $outcome, ?string $reason, int $reserveMicroRub, \DateTimeImmutable $now, ?string $providerContext = null): void
    {
        $this->db->insert(self::TABLE, [
            'created_at' => $now,
            'turn_id' => self::cut($call->turnId, 36),
            'skill' => self::cut($call->skill, 64),
            'role' => self::cut($call->role, 32),
            'model' => self::cut($call->model, 128),
            'attempt' => $attempt,
            'outcome' => $outcome,
            'reason' => $reason,
            'prompt_tokens' => 0,
            'completion_tokens' => 0,
            'cached_tokens' => 0,
            'reasoning_tokens' => 0,
            'cost_micro_rub' => 0,
            'cost_pending' => false,
            'duration_ms' => 0,
            'max_tokens' => $call instanceof ChatRequest ? $call->maxTokens : 0,
            'tools_count' => $call instanceof ChatRequest ? \count($call->tools) : 0,
            'settings_version' => $call->settingsVersion,
            'subject' => self::cut($call->subject, 64),
            'reserved_micro_rub' => $reserveMicroRub,
            'caller' => self::cut($call->caller, 8),
            'enforced' => false,
        ] + (null === $providerContext ? [] : ['provider_context' => $providerContext]), ['created_at' => Types::DATETIME_IMMUTABLE, 'cost_pending' => Types::BOOLEAN, 'enforced' => Types::BOOLEAN]);
    }

    /**
     * Занято в бюджете за текущие день, неделю и месяц: всего, навыком и гостями.
     *
     * Допуск читает только дневные итоги. Для разбивки на административной странице дополнительно читаются резервы за те же периоды.
     *
     * @return array<string, array{all: int, skill: int, guests: int, reserved?: int, skill_reserved?: int, guests_reserved?: int}> ключи — периоды из {@see Period}
     *
     * @internal служебный член модуля, проекту не нужен
     */
    public function occupied(\DateTimeImmutable $now, ?string $skill = null, bool $withReserve = false): array
    {
        $starts = [];
        $result = [];
        foreach (Period::ALL as $period) {
            $starts[$period] = Period::start($period, $now)->format('Y-m-d');
            $result[$period] = ['all' => 0, 'skill' => 0, 'guests' => 0];
            if ($withReserve) {
                $result[$period] += ['reserved' => 0, 'skill_reserved' => 0, 'guests_reserved' => 0];
            }
        }
        $rows = $withReserve
            ? $this->budgetRowsWithReserve(min($starts), $now->getTimezone(), $skill)
            : $this->db->fetchAllAssociative('SELECT day, skill, caller, micro_rub FROM '.self::DAYS.' WHERE day >= ?', [min($starts)]);
        foreach ($rows as $row) {
            $isGuest = $withReserve ? (bool) $row['is_guest'] : Call::GUEST === $row['caller'];
            foreach ($starts as $period => $start) {
                if ($row['day'] < $start) {
                    continue;
                }
                $result[$period]['all'] += (int) $row['micro_rub'];
                if ($row['skill'] === $skill) {
                    $result[$period]['skill'] += (int) $row['micro_rub'];
                }
                if ($isGuest) {
                    $result[$period]['guests'] += (int) $row['micro_rub'];
                }
                if ($withReserve) {
                    // Ключи резерва заведены выше вместе с $withReserve.
                    $result[$period]['reserved'] = ($result[$period]['reserved'] ?? 0) + (int) $row['reserve'];
                    $result[$period]['skill_reserved'] = ($result[$period]['skill_reserved'] ?? 0) + (int) $row['skill_reserve'];
                    if ($isGuest) {
                        $result[$period]['guests_reserved'] = ($result[$period]['guests_reserved'] ?? 0) + (int) $row['reserve'];
                    }
                }
            }
        }

        return $result;
    }

    /** @return list<array{day: string, skill: string|null, is_guest: int|string, micro_rub: int|string, reserve: int|string, skill_reserve: int|string}> */
    private function budgetRowsWithReserve(string $from, \DateTimeZone $zone, ?string $skill): array
    {
        $day = 'SUBSTR(CAST(created_at AS CHAR(19)), 1, 10)';
        $isGuest = 'CASE WHEN caller = :guest THEN 1 ELSE 0 END';
        $reserve = 'reserved_micro_rub - cost_micro_rub';
        // Ярлыки навыков сравниваем точно, как при чтении дневных итогов, независимо от collation журнала.
        $skillKey = null === $skill ? null : strtoupper(bin2hex($skill));

        // Одна выборка читает итоги и активные резервы из одного снимка. Столбцы строк задаёт сам запрос.
        /** @var list<array{day: string, skill: string|null, is_guest: int|string, micro_rub: int|string, reserve: int|string, skill_reserve: int|string}> $rows */
        $rows = $this->db->fetchAllAssociative(
            'SELECT CAST(day AS CHAR(10)) AS day, skill, '.$isGuest.' AS is_guest, micro_rub, 0 AS reserve, 0 AS skill_reserve'
            .' FROM '.self::DAYS.' WHERE day >= :day'
            .' UNION ALL SELECT '.$day.' AS day, NULL AS skill, '.$isGuest.' AS is_guest, 0 AS micro_rub,'
            .' SUM('.$reserve.') AS reserve, SUM(CASE WHEN HEX(skill) = :skill_key THEN '.$reserve.' ELSE 0 END) AS skill_reserve'
            .' FROM '.self::TABLE.' WHERE created_at >= :since AND outcome <> :refused'
            .' AND '.self::HAS_RESERVE
            .' GROUP BY '.$day.', caller',
            ['day' => $from, 'since' => new \DateTimeImmutable($from, $zone), 'refused' => CallRecord::REFUSED, 'started' => CallRecord::STARTED, 'yes' => true, 'guest' => Call::GUEST, 'skill_key' => $skillKey],
            ['since' => Types::DATETIME_IMMUTABLE, 'yes' => Types::BOOLEAN],
        );

        return $rows;
    }

    /**
     * Пересчитывает дневные итоги по журналу с указанного дня.
     *
     * В обычной работе не нужен: итог правится той же транзакцией, что и строка журнала. Это починка на случай,
     * когда журнал правили мимо модуля. Запускается только явно: «xdep:ai:reconcile --rebuild-days».
     *
     * @return int сколько строк итогов записано
     *
     * @internal служебный член модуля, проекту не нужен
     */
    public function rebuildDays(\DateTimeImmutable $since): int
    {
        $from = $since->format('Y-m-d');

        return $this->db->transactional(function () use ($from, $since): int {
            // На время пересчёта журнал должен стоять. Новые вызовы ждут на замке бюджета, а строки, которые ещё могут
            // измениться, — начатые и ждущие стоимости — заблокированы: их закрытие применит поправку к готовому числу.
            $this->db->executeStatement('UPDATE xdep_ai_budget SET id = id WHERE id = 1');
            $this->db->fetchAllAssociative(
                'SELECT id FROM '.self::TABLE.' WHERE created_at >= ? AND (outcome = ? OR cost_pending = ?)'.$this->forUpdate(),
                [$since->setTime(0, 0), CallRecord::STARTED, true],
                [Types::DATETIME_IMMUTABLE, Types::STRING, Types::BOOLEAN],
            );
            $this->db->fetchAllAssociative('SELECT day FROM '.self::DAYS.' WHERE day >= ?'.$this->forUpdate(), [$from]);
            $day = 'SUBSTR(CAST(created_at AS CHAR(19)), 1, 10)';
            $rows = $this->db->createQueryBuilder()
                ->select($day.' AS day', 'skill', 'caller', \sprintf('SUM(%s) AS micro_rub', self::AMOUNT))
                ->from(self::TABLE)
                ->where('created_at >= :since')
                ->andWhere('outcome <> :refused')
                ->groupBy($day, 'skill', 'caller')
                ->setParameter('since', $since->setTime(0, 0), Types::DATETIME_IMMUTABLE)
                ->setParameter('refused', CallRecord::REFUSED)
                ->setParameter('started', CallRecord::STARTED)
                ->setParameter('yes', true, Types::BOOLEAN)
                ->executeQuery()
                ->fetchAllAssociative();
            $this->db->executeStatement('DELETE FROM '.self::DAYS.' WHERE day >= ?', [$from]);
            foreach ($rows as $row) {
                $this->db->insert(self::DAYS, ['day' => $row['day'], 'skill' => $row['skill'], 'caller' => $row['caller'], 'micro_rub' => (int) $row['micro_rub']]);
            }

            return \count($rows);
        });
    }

    /**
     * Что собеседник уже сделал в навыке: ходы за час и за день, расход за день, исполненные отказы классификатора за сутки.
     *
     * Чтобы несколько вызовов текущего хода не занимали новые ходы, текущий ход учитывается только в расходе.
     * Отказы шлюза и эталонные прогоны исключены из всех показателей.
     * Нарушения — защитные метки в режиме применения с вердиктом из $strikeKinds за последние $strikeDays суток, после ручного сброса.
     *
     * @param list<string> $strikeKinds вердикты, которые считаются нарушением; пусто — нарушения не считаются
     *
     * @return array{turns_hour: int, turns_day: int, spent_day: int, strikes: int, last_strike: \DateTimeImmutable|null}
     *
     * @internal служебный член модуля, проекту не нужен
     */
    public function subjectUse(string $subject, string $skill, string $turnId, \DateTimeImmutable $now, array $strikeKinds = [], int $strikeDays = 1): array
    {
        $pardon = [] === $strikeKinds ? [] : $this->latestPardon($subject);
        $lastCallId = $pardon['last_call_id'] ?? null;
        $pardonFilter = null === $lastCallId ? 'created_at > :pardoned' : 'id > :pardoned';
        $strike = [] === $strikeKinds ? '0 = 1' : 'turn_id <> :turn AND enforced = :yes AND verdict IN (:kinds) AND '.$pardonFilter;
        $row = $this->subjectCalls($subject, $skill)
            ->select(
                'COUNT(DISTINCT CASE WHEN turn_id <> :turn AND created_at >= :hour THEN turn_id END) AS turns_hour',
                'COUNT(DISTINCT CASE WHEN turn_id <> :turn AND created_at >= :day THEN turn_id END) AS turns_day',
                \sprintf('COALESCE(SUM(CASE WHEN created_at >= :day THEN %s ELSE 0 END), 0) AS spent_day', self::AMOUNT),
                \sprintf('COALESCE(SUM(CASE WHEN %s THEN 1 ELSE 0 END), 0) AS strikes', $strike),
                \sprintf('MAX(CASE WHEN %s THEN created_at END) AS last_strike', $strike),
            )
            ->andWhere('created_at >= :since')
            ->setParameter('turn', $turnId)
            ->setParameter('started', CallRecord::STARTED)
            ->setParameter('yes', true, Types::BOOLEAN)
            ->setParameter('since', $now->modify(\sprintf('-%d days', max(1, $strikeDays))), Types::DATETIME_IMMUTABLE)
            ->setParameter('hour', $now->modify('-1 hour'), Types::DATETIME_IMMUTABLE)
            ->setParameter('day', Period::start(Period::DAY, $now), Types::DATETIME_IMMUTABLE)
        ;
        if ([] !== $strikeKinds) {
            $row->setParameter('kinds', $strikeKinds, ArrayParameterType::STRING);
            if (null === $lastCallId) {
                $pardonedAt = $pardon['legacy_cutoff'] ?? null;
                $row->setParameter('pardoned', \is_string($pardonedAt) ? new \DateTimeImmutable($pardonedAt, $now->getTimezone()) : new \DateTimeImmutable('@0'), Types::DATETIME_IMMUTABLE);
            } else {
                $row->setParameter('pardoned', (int) $lastCallId, Types::BIGINT);
            }
        }
        $row = $row->executeQuery()->fetchAssociative() ?: [];
        $zone = $now->getTimezone();
        $time = static fn (mixed $value): ?\DateTimeImmutable => \is_string($value) && '' !== $value ? new \DateTimeImmutable($value, $zone) : null;

        return [
            'turns_hour' => (int) ($row['turns_hour'] ?? 0),
            'turns_day' => (int) ($row['turns_day'] ?? 0),
            'spent_day' => (int) ($row['spent_day'] ?? 0),
            'strikes' => (int) ($row['strikes'] ?? 0),
            'last_strike' => $time($row['last_strike'] ?? null),
        ];
    }

    /** @return array<string, mixed> */
    private function latestPardon(string $subject): array
    {
        // Чтение работает и до миграции. Для старых сбросов сохраняем прежнюю отсечку MAX(created_at).
        $sql = $this->db->getDatabasePlatform()->modifyLimitQuery(
            'SELECT p.*, (SELECT MAX(q.created_at) FROM '.self::PARDONS.' q WHERE q.subject = p.subject) AS legacy_cutoff '
            .'FROM '.self::PARDONS.' p WHERE p.subject = ? ORDER BY p.id DESC',
            1,
        );

        return $this->db->fetchAssociative($sql, [$subject]) ?: [];
    }

    /** @internal */
    public function supportsPardonCheckpoint(): bool
    {
        return $this->pardonCheckpointAvailable ??= isset($this->db->createSchemaManager()->listTableColumns(self::PARDONS)['last_call_id']);
    }

    /** Последний допущенный вызов человека. Вызывается из транзакции сброса под замком бюджета. @internal */
    public function pardonCheckpoint(string $subject): int
    {
        $sql = $this->db->getDatabasePlatform()->modifyLimitQuery(
            'SELECT id FROM '.self::TABLE.' WHERE subject = ? AND caller <> ? AND outcome <> ? ORDER BY id DESC',
            1,
        );

        return (int) $this->db->fetchOne($sql.$this->forUpdate(), [$subject, Call::EVAL, CallRecord::REFUSED]);
    }

    /**
     * Следующая попытка возможна, когда в окне останется меньше ходов, чем заданный предел.
     * Ход остаётся в окне до выхода последней допущенной попытки этого хода.
     *
     * @internal служебный член модуля, проекту не нужен
     */
    public function hourlyLimitUntil(string $subject, string $skill, string $turnId, \DateTimeImmutable $now, int $limit): \DateTimeImmutable
    {
        $lastCall = $this->subjectCalls($subject, $skill)
            ->select('MAX(created_at) AS last_call_at')
            ->andWhere('turn_id <> :turn')
            ->andWhere('created_at >= :hour')
            ->setParameter('turn', $turnId)
            ->setParameter('hour', $now->modify('-1 hour'), Types::DATETIME_IMMUTABLE)
            ->groupBy('turn_id')
            ->orderBy('last_call_at', 'DESC')
            ->setFirstResult($limit - 1)
            ->setMaxResults(1)
            ->fetchOne();

        return (\is_string($lastCall) ? new \DateTimeImmutable($lastCall, $now->getTimezone()) : $now)->modify('+1 hour');
    }

    private function subjectCalls(string $subject, string $skill): QueryBuilder
    {
        return $this->db->createQueryBuilder()
            ->from(self::TABLE)
            ->where('subject = :subject')
            ->andWhere('skill = :skill')
            ->andWhere('outcome <> :refused')
            ->andWhere('caller <> :eval')
            ->setParameter('subject', $subject)
            ->setParameter('skill', $skill)
            ->setParameter('refused', CallRecord::REFUSED)
            ->setParameter('eval', Call::EVAL);
    }

    /**
     * Метки для расчёта действующих блокировок по одному навыку. Как при допуске, только после ручного сброса.
     *
     * @param list<string> $kinds
     *
     * @return list<array{subject: string, last_strike: string, strikes: int|string, person: int|string, guest: int|string}>
     *
     * @internal
     */
    public function blockCandidates(string $skill, \DateTimeImmutable $now, array $kinds, int $strikeDays, int $threshold, string $subject = ''): array
    {
        if ([] === $kinds) {
            return [];
        }

        $pardonFilter = 'c.created_at > COALESCE((SELECT MAX(p.created_at) FROM '.self::PARDONS.' p WHERE p.subject = c.subject), :epoch)';
        if ($this->supportsPardonCheckpoint()) {
            $checkpoint = $this->db->getDatabasePlatform()->modifyLimitQuery(
                'SELECT p.last_call_id FROM '.self::PARDONS.' p WHERE p.subject = c.subject ORDER BY p.id DESC',
                1,
            );
            $pardonFilter = 'COALESCE(c.id > ('.$checkpoint.'), '.$pardonFilter.')';
        }

        $query = $this->db->createQueryBuilder()
            ->select('c.subject', 'MAX(c.created_at) AS last_strike', 'COUNT(*) AS strikes',
                'MAX(CASE WHEN c.caller = :person THEN 1 ELSE 0 END) AS person',
                'MAX(CASE WHEN c.caller = :guest THEN 1 ELSE 0 END) AS guest')
            ->from(self::TABLE, 'c')
            ->where('c.skill = :skill AND c.subject IS NOT NULL AND c.subject <> :empty')
            ->andWhere('c.outcome <> :refused AND c.caller <> :eval AND c.enforced = :yes AND c.verdict IN (:kinds)')
            ->andWhere('c.created_at >= :since')
            ->andWhere($pardonFilter)
            ->groupBy('c.subject')
            ->having('COUNT(*) >= :threshold')
            ->setParameter('skill', $skill)->setParameter('empty', '')
            ->setParameter('person', Call::PERSON)->setParameter('guest', Call::GUEST)->setParameter('eval', Call::EVAL)
            ->setParameter('refused', CallRecord::REFUSED)->setParameter('yes', true, Types::BOOLEAN)
            ->setParameter('kinds', $kinds, ArrayParameterType::STRING)
            ->setParameter('since', $now->modify(\sprintf('-%d days', max(1, $strikeDays))), Types::DATETIME_IMMUTABLE)
            ->setParameter('epoch', new \DateTimeImmutable('@0'), Types::DATETIME_IMMUTABLE)
            ->setParameter('threshold', $threshold, Types::INTEGER);
        if ('' !== $subject) {
            $query->andWhere('c.subject = :subject')->setParameter('subject', $subject);
        }

        /** @var list<array{subject: string, last_strike: string, strikes: int|string, person: int|string, guest: int|string}> $rows столбцы задаёт запрос выше */
        $rows = $query->fetchAllAssociative();

        return $rows;
    }

    /**
     * Сколько вызовов обошлось дороже отложенного под них. Не ноль — цена модели в каталоге занижена.
     *
     * @internal служебный член модуля, проекту не нужен
     */
    public function overReserveCount(\DateTimeImmutable $since): int
    {
        return (int) $this->db->createQueryBuilder()
            ->select('COUNT(*)')
            ->from(self::TABLE)
            ->where('created_at >= :since')
            ->andWhere('reserved_micro_rub > 0')
            ->andWhere('cost_micro_rub > reserved_micro_rub')
            ->setParameter('since', $since, Types::DATETIME_IMMUTABLE)
            ->executeQuery()
            ->fetchOne();
    }

    /**
     * Единственный путь, которым меняется строка журнала после открытия.
     *
     * Вместе со строкой в той же транзакции правится дневной итог: на разницу между тем, сколько вызов занимал
     * в бюджете до изменения, и тем, сколько занимает после. Поэтому итог не расходится с журналом.
     *
     * @param array<string, mixed> $values
     * @param string|null          $onlyIf менять, только если исход строки сейчас такой
     */
    private function change(int $id, array $values, ?string $onlyIf = null, bool $onlyNumberless = false): void
    {
        $this->db->transactional(function () use ($id, $values, $onlyIf, $onlyNumberless): void {
            // Строка заблокирована до конца транзакции: сверка и запоздавший ответ не поправят итог дважды.
            $row = $this->db->fetchAssociative(
                'SELECT created_at, skill, caller, outcome, cost_pending, cost_micro_rub, reserved_micro_rub, request_id FROM '.self::TABLE.' WHERE id = ?'.$this->forUpdate(),
                [$id],
            );
            if (false === $row || (null !== $onlyIf && $onlyIf !== $row['outcome'])
                || ($onlyNumberless && (null !== $row['request_id'] || (!(bool) $row['cost_pending'] && CallRecord::STARTED !== $row['outcome'])))
            ) {
                return;
            }
            $this->db->update(self::TABLE, $values, ['id' => $id], ['cost_pending' => Types::BOOLEAN]);
            $this->book(
                substr((string) $row['created_at'], 0, 10), (string) $row['skill'], (string) $row['caller'],
                self::amount($values + $row) - self::amount($row),
            );
        });
    }

    /**
     * Блокирующее чтение. У SQLite его нет: там пишущая транзакция и так одна на всю базу.
     */
    private function forUpdate(): string
    {
        return $this->db->getDatabasePlatform() instanceof SQLitePlatform ? '' : ' FOR UPDATE';
    }

    /**
     * То же, что {@see AMOUNT}, для строки, прочитанной в память.
     *
     * @param array<string, mixed> $row
     */
    private static function amount(array $row): int
    {
        $cost = (int) $row['cost_micro_rub'];
        $reserved = (int) $row['reserved_micro_rub'];
        $open = CallRecord::STARTED === $row['outcome'] || (bool) $row['cost_pending'];

        return CallRecord::REFUSED === $row['outcome'] ? 0 : ($open && $reserved > $cost ? $reserved : $cost);
    }

    /**
     * Прибавляет сумму к дневному итогу одним запросом: строка итога создаётся или правится без гонки между вызовами.
     */
    private function book(string $day, string $skill, string $caller, int $deltaMicroRub): void
    {
        if (0 === $deltaMicroRub) {
            return;
        }
        // Запрос «вставить или прибавить» у MySQL и у остальных баз пишется по-разному; смысл один.
        $onConflict = $this->db->getDatabasePlatform() instanceof AbstractMySQLPlatform
            ? 'ON DUPLICATE KEY UPDATE micro_rub = micro_rub + ?'
            : 'ON CONFLICT (day, skill, caller) DO UPDATE SET micro_rub = '.self::DAYS.'.micro_rub + ?';
        $this->db->executeStatement(
            'INSERT INTO '.self::DAYS.' (day, skill, caller, micro_rub) VALUES (?, ?, ?, ?) '.$onConflict,
            [$day, $skill, $caller, $deltaMicroRub, $deltaMicroRub],
        );
    }

    private static function cut(?string $value, int $length): ?string
    {
        return null === $value ? null : mb_substr($value, 0, $length);
    }
}
