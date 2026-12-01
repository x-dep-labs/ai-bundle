<?php

declare(strict_types=1);

namespace XDep\AiBundle\Journal;

use Symfony\Component\Clock\ClockInterface;
use XDep\AiBundle\Gateway\AiTunnelAccount;
use XDep\AiBundle\Gateway\Usage;

/**
 * Сверка с журналом провайдера: дописывает стоимость вызовов, если провайдер не сообщил её в ответе.
 *
 * У такого вызова итог расхода в ответе не приходит, но провайдер его считает и хранит у себя.
 * Если вызов оборван после первого слова, у него есть номер запроса, и запись берётся по номеру.
 * Если до первого слова — номера нет: запись ищется по метке собеседника и времени.
 * Так же ищется вызов, строка которого осталась незакрытой: процесс умер, не дождавшись ответа.
 */
final class CostReconciler
{
    public const int BATCH_SIZE = 50;
    /** На столько секунд могут расходиться наши часы и часы провайдера. */
    private const int SKEW_SECONDS = 120;
    /** После окончания вызова AITunnel может уточнять расход до 20 минут. */
    private const int GRACE_SECONDS = 1200;
    /** Сколько страниц журнала провайдера читать на одну метку собеседника. */
    private const int PAGES = 5;

    public function __construct(
        private readonly CallJournal $journal,
        private readonly AiTunnelAccount $account,
        private readonly ClockInterface $clock,
    ) {
    }

    /**
     * @return array{settled: int, left: int, unseen: int} сколько строк дописано, сколько провайдер пока не отдал
     *                                                     и сколько запросов он не видел вовсе
     */
    public function run(int $limit = self::BATCH_SIZE): array
    {
        return $this->settle($this->journal->awaitingCost($limit, leastRecentlyAttempted: true), recordAttempts: true);
    }

    /** @return array{settled: int, left: int, unseen: int, next: int|null} */
    public function runBatch(int $after): array
    {
        $rows = $this->journal->awaitingCost(self::BATCH_SIZE + 1, $after);
        $next = null;
        if (\count($rows) > self::BATCH_SIZE) {
            array_pop($rows);
            $next = $rows[array_key_last($rows)]['id'];
        }

        return $this->settle($rows) + ['next' => $next];
    }

    /**
     * @param list<array{id: int, request_id: string|null, subject: string|null, provider_context: string|null, model: string, created_at: \DateTimeImmutable, duration_ms: int, abandoned: bool}> $rows
     *
     * @return array{settled: int, left: int, unseen: int}
     */
    private function settle(array $rows, bool $recordAttempts = false): array
    {
        $result = ['settled' => 0, 'left' => 0, 'unseen' => 0];
        $numberless = [];
        $context = $this->account->checkContext();
        foreach ($rows as $row) {
            if (null === $row['request_id'] && (null === $row['provider_context'] || $row['provider_context'] === $context)) {
                $numberless[$row['subject'] ?? ''][] = $row;

                continue;
            }
            $entry = null === $row['request_id'] ? null : $this->account->request($row['request_id']);
            if (null === $entry || null === Usage::reportedCost($entry['cost_rub'] ?? null)) {
                ++$result['left'];
                if ($recordAttempts) {
                    $this->journal->markCostAttempt($row['id']);
                }

                continue;
            }
            $this->settleEntry($row['id'], $entry);
            if ($row['abandoned']) {
                $this->journal->closeAbandoned($row['id']);
            }
            ++$result['settled'];
        }
        foreach ($numberless as $subject => $rows) {
            foreach ($this->settleNumberless('' === $subject ? null : (string) $subject, $rows, $context) as $id => $outcome) {
                ++$result[$outcome];
                if ($recordAttempts && 'left' === $outcome) {
                    $this->journal->markCostAttempt($id);
                }
            }
        }

        return $result;
    }

    /**
     * Вызовы одного собеседника, у которых нет номера запроса.
     *
     * Кандидаты — записи провайдера с той же меткой, которых ещё нет в нашем журнале: все прочие вызовы
     * собеседника номер получили. Из кандидатов берётся ближайший по времени, сначала среди записей той же модели.
     *
     * @param non-empty-list<array{id: int, request_id: string|null, subject: string|null, provider_context: string|null, model: string, created_at: \DateTimeImmutable, duration_ms: int, abandoned: bool}> $rows
     *
     * @return array<int, 'settled'|'left'|'unseen'> результат по номеру строки журнала
     */
    private function settleNumberless(?string $subject, array $rows, ?string $context): array
    {
        // Порядок фоновой очереди влияет на выбор пачки, но не на подбор совпадений внутри неё.
        usort($rows, static fn (array $a, array $b): int => $a['id'] <=> $b['id']);
        $oldest = min(array_map(static fn (array $row): int => $row['created_at']->getTimestamp(), $rows)) - self::SKEW_SECONDS;
        $entries = [];
        $covered = false;
        $cursor = null;
        for ($page = 0; $page < self::PAGES && !$covered; ++$page) {
            $list = $this->account->requests($subject, $cursor);
            if (null === $list) {
                return array_fill_keys(array_column($rows, 'id'), 'left');
            }
            foreach ($list['data'] as $entry) {
                $at = \is_string($entry['created_at'] ?? null) ? strtotime($entry['created_at']) : false;
                if (false === $at) {
                    continue;
                }
                if ($at < $oldest) {
                    $covered = true;

                    break;
                }
                if (($entry['user'] ?? null) === $subject && AiTunnelAccount::canReadRequestId($entry['id'] ?? null)) {
                    $entries[] = $entry + ['_at' => $at];
                }
            }
            $cursor = $list['next_cursor'];
            $covered = $covered || null === $cursor;
        }

        $known = array_flip($this->journal->knownRequestIds(array_column($entries, 'id')));
        $entries = array_filter($entries, static fn (array $entry): bool => !isset($known[$entry['id']]));

        $now = $this->clock->now()->getTimestamp();
        $outcomes = [];
        foreach ($rows as $row) {
            $id = $row['id'];
            $started = $row['created_at']->getTimestamp();
            $finished = $started + intdiv($row['duration_ms'] + 999, 1000);
            $best = null;
            foreach ($entries as $index => $entry) {
                if ($entry['_at'] < $started - self::SKEW_SECONDS || $entry['_at'] > $started + intdiv($row['duration_ms'], 1000) + self::SKEW_SECONDS) {
                    continue;
                }
                $rank = [($entry['model'] ?? null) === $row['model'] ? 0 : 1, abs($entry['_at'] - $started)];
                if (null === $best || $rank < $best[1]) {
                    $best = [$index, $rank];
                }
            }
            if (null !== $best) {
                $entry = $entries[$best[0]];
                unset($entries[$best[0]]);
                if (null === Usage::reportedCost($entry['cost_rub'] ?? null)) {
                    $this->journal->rememberRequestId($id, $entry['id']);
                    $outcomes[$id] = 'left';

                    continue;
                }
                $this->settleEntry($id, $entry, $entry['id']);
                $outcomes[$id] = 'settled';
            } elseif ($covered && null !== $context && $row['provider_context'] === $context && $now - $finished >= self::GRACE_SECONDS) {
                $this->journal->settleAsUnseen($id);
                $outcomes[$id] = 'unseen';
            } else {
                $outcomes[$id] = 'left';

                continue;
            }
            if ($row['abandoned']) {
                $this->journal->closeAbandoned($id);
            }
        }

        return $outcomes;
    }

    /**
     * @param array<string, mixed> $entry
     */
    private function settleEntry(int $id, array $entry, ?string $requestId = null): void
    {
        $usage = \is_array($entry['usage'] ?? null) ? $entry['usage'] : [];
        $cost = Usage::fromProvider(['cost_rub' => $entry['cost_rub']])->costMicroRub();
        $provider = \is_string($entry['provider'] ?? null) ? $entry['provider'] : null;
        $this->journal->settle($id, $cost, Usage::reportedTokens($usage), $provider, $requestId);
    }
}
