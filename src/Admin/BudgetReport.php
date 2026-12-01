<?php

declare(strict_types=1);

namespace XDep\AiBundle\Admin;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Types\Types;
use XDep\AiBundle\Entity\CallRecord;
use XDep\AiBundle\Gateway\Call;

/**
 * Выборки для страницы бюджета: динамика, «кто потратил», отказы. Только чтение, только из журнала и дневных итогов.
 *
 * @internal
 */
final class BudgetReport
{
    public function __construct(private readonly Connection $db)
    {
    }

    /**
     * Занято в бюджете по дням: от старого дня к новому, дни без вызовов — с нулём. Читаются дневные итоги.
     *
     * @return array<string, int> «ГГГГ-ММ-ДД» → миллионные доли рубля
     */
    public function dailySpend(\DateTimeImmutable $now, int $days = 30): array
    {
        $result = [];
        for ($back = $days - 1; $back >= 0; --$back) {
            $result[$now->modify('-'.$back.' days')->format('Y-m-d')] = 0;
        }
        $rows = $this->db->fetchAllAssociative('SELECT day, SUM(micro_rub) AS micro_rub FROM xdep_ai_day WHERE day >= ? GROUP BY day', [array_key_first($result)]);
        foreach ($rows as $row) {
            if (isset($result[$row['day']])) {
                $result[$row['day']] = (int) $row['micro_rub'];
            }
        }

        return $result;
    }

    /**
     * Самые затратные метки собеседников. Метки обезличены ({@see \XDep\AiBundle\Turn\Subject::$label}).
     *
     * @param Call::PERSON|Call::GUEST $caller клиенты или гости
     *
     * @return list<array{subject: string, calls: int, cost_micro_rub: int, pending: int}> pending — вызовы, у которых стоимость ещё уточняется
     */
    public function topSubjects(\DateTimeImmutable $since, string $caller, int $limit = 10, ?\DateTimeImmutable $until = null): array
    {
        $query = $this->db->createQueryBuilder()
            ->select('subject', 'COUNT(*) AS calls', 'COALESCE(SUM(cost_micro_rub), 0) AS cost_micro_rub', 'SUM(CASE WHEN cost_pending OR outcome = :started THEN 1 ELSE 0 END) AS pending')
            ->from('xdep_ai_call')
            ->where('created_at >= :since')
            ->andWhere('outcome <> :refused')
            ->andWhere('caller = :caller')
            ->andWhere('subject IS NOT NULL')
            ->groupBy('subject')
            ->orderBy('cost_micro_rub', 'DESC')
            ->addOrderBy('calls', 'DESC')
            ->addOrderBy('subject')
            ->setMaxResults($limit)
            ->setParameter('since', $since, Types::DATETIME_IMMUTABLE)
            ->setParameter('refused', CallRecord::REFUSED)
            ->setParameter('started', CallRecord::STARTED)
            ->setParameter('caller', $caller);
        if (null !== $until) {
            $query->andWhere('created_at < :until')->setParameter('until', $until, Types::DATETIME_IMMUTABLE);
        }
        $rows = $query->executeQuery()->fetchAllAssociative();

        return array_map(static fn (array $row): array => [
            'subject' => (string) $row['subject'], 'calls' => (int) $row['calls'],
            'cost_micro_rub' => (int) $row['cost_micro_rub'], 'pending' => (int) $row['pending'],
        ], $rows);
    }

    /**
     * Отказы шлюза по причинам, самые частые первыми.
     *
     * @param list<string>|null $callers группы собеседников или null для всех групп
     *
     * @return list<array{reason: string, calls: int}>
     */
    public function refusals(\DateTimeImmutable $since, ?array $callers = null, ?\DateTimeImmutable $until = null): array
    {
        $query = $this->db->createQueryBuilder()
            ->select('COALESCE(reason, :none) AS reason_group', 'COUNT(*) AS calls')
            ->from('xdep_ai_call')
            ->where('created_at >= :since')
            ->andWhere('outcome = :refused')
            ->groupBy('reason_group')
            ->orderBy('calls', 'DESC')
            ->addOrderBy('reason_group')
            ->setParameter('since', $since, Types::DATETIME_IMMUTABLE)
            ->setParameter('refused', CallRecord::REFUSED)
            ->setParameter('none', 'unknown');
        if (null !== $callers) {
            $query->andWhere('caller IN (:callers)')->setParameter('callers', $callers, ArrayParameterType::STRING);
        }
        if (null !== $until) {
            $query->andWhere('created_at < :until')->setParameter('until', $until, Types::DATETIME_IMMUTABLE);
        }
        $rows = $query->executeQuery()->fetchAllAssociative();

        return array_map(static fn (array $row): array => ['reason' => (string) $row['reason_group'], 'calls' => (int) $row['calls']], $rows);
    }

    /**
     * Был ли в журнале хоть один вызов: чтобы отличить «вызовов ещё не было» от «за период ничего нет».
     */
    public function hasCalls(): bool
    {
        return false !== $this->db->fetchOne('SELECT 1 FROM xdep_ai_call LIMIT 1');
    }
}
