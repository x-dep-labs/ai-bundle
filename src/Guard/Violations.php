<?php

declare(strict_types=1);

namespace XDep\AiBundle\Guard;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Query\QueryBuilder;
use Doctrine\DBAL\Types\Types;
use Symfony\Component\Clock\ClockInterface;
use XDep\AiBundle\Gateway\Call;
use XDep\AiBundle\Journal\CallJournal;
use XDep\AiBundle\Skill\SkillRegistry;
use XDep\AiBundle\Skill\SkillSettingsStore;
use XDep\AiBundle\State\ChangeLog;

/**
 * Нарушения и блокировки: кто и сколько раз писал не по теме или пытался обойти правила, действует ли блокировка,
 * и снятие блокировки вручную. Учёт один — журнал вызовов; модуль переписку не хранит.
 *
 * Метки в переписке (оператору проекта) строятся по номеру хода: {@see marks()}.
 */
final class Violations
{
    /** @internal служебный член модуля, проекту не нужен */
    public const string PARDON = 'pardon';
    /** Роль строки журнала, где записано решение классификатора. */
    private const string CLASSIFIER = 'classifier';
    private const array SIGNALS = [Classifier::ATTACK, Classifier::ABUSE, Classifier::OFF_TOPIC];

    /** @internal служебный член модуля, проекту не нужен */
    public function __construct(
        private readonly Connection $db,
        private readonly CallJournal $journal,
        private readonly SkillRegistry $skills,
        private readonly SkillSettingsStore $settings,
        private readonly ChangeLog $changes,
        private readonly ClockInterface $clock,
        private readonly BudgetStore $budgets,
    ) {
    }

    /**
     * Собеседники с защитными метками в режиме применения, свежие сверху.
     *
     * @return list<array{subject: string, skill: string, person: bool, guest: bool, attacks: int, abuses: int, off_topic: int, last_at: \DateTimeImmutable, banned_until: \DateTimeImmutable|null, strikes: int}>
     *
     * @internal служебный член модуля, проекту не нужен
     */
    public function offenders(int $limit = 50, int $offset = 0, string $skill = '', string $caller = '', string $subject = '', ?\DateTimeImmutable $now = null): array
    {
        $query = $this->db->createQueryBuilder()
            ->select('subject', 'skill', 'SUM(CASE WHEN verdict = :attack THEN 1 ELSE 0 END) AS attacks',
                'SUM(CASE WHEN verdict = :abuse THEN 1 ELSE 0 END) AS abuses', 'SUM(CASE WHEN verdict = :off_topic THEN 1 ELSE 0 END) AS off_topic',
                'MAX(CASE WHEN caller = :person THEN 1 ELSE 0 END) AS person', 'MAX(CASE WHEN caller = :guest THEN 1 ELSE 0 END) AS guest',
                'MAX(created_at) AS last_at')
            ->from('xdep_ai_call')
            ->where('role = :classifier AND enforced = :yes AND caller <> :eval AND subject IS NOT NULL AND subject <> :empty')
            ->andWhere('verdict IN (:kinds)')
            ->groupBy('subject', 'skill')->orderBy('last_at', 'DESC')->addOrderBy('subject')->addOrderBy('skill')
            ->setParameter('attack', Classifier::ATTACK)->setParameter('abuse', Classifier::ABUSE)->setParameter('off_topic', Classifier::OFF_TOPIC)
            ->setParameter('classifier', self::CLASSIFIER)->setParameter('yes', true, Types::BOOLEAN)->setParameter('empty', '')
            ->setParameter('person', Call::PERSON)->setParameter('guest', Call::GUEST)->setParameter('eval', Call::EVAL)
            ->setParameter('kinds', [Classifier::ATTACK, Classifier::ABUSE, Classifier::OFF_TOPIC], ArrayParameterType::STRING)
            ->setFirstResult($offset)->setMaxResults($limit);
        if ('' !== $skill) {
            $query->andWhere('skill = :skill')->setParameter('skill', $skill);
        }
        if ('' !== $subject) {
            $query->andWhere('subject = :subject')->setParameter('subject', $subject);
        }
        if ('' !== $caller) {
            $query->having('MAX(CASE WHEN caller = :caller THEN 1 ELSE 0 END) = 1')->setParameter('caller', $caller);
        }

        $now ??= $this->clock->now();
        $protections = [];
        $result = [];
        foreach ($query->fetchAllAssociative() as $row) {
            $key = (string) $row['skill'];
            $strikes = 0;
            $until = null;
            if ($this->skills->has($key)) {
                $protection = $protections[$key] ??= $this->settings->current($this->skills->get($key))->protection;
                $use = $this->journal->subjectUse((string) $row['subject'], $key, '', $now, $protection->banned(), $protection->strikeDays);
                $strikes = $use['strikes'];
                $until = $protection->blockedUntil($strikes, $use['last_strike'], $now);
            }
            $result[] = [
                'subject' => (string) $row['subject'], 'skill' => $key, 'person' => (bool) $row['person'], 'guest' => (bool) $row['guest'],
                'attacks' => (int) $row['attacks'], 'abuses' => (int) $row['abuses'], 'off_topic' => (int) $row['off_topic'],
                'last_at' => new \DateTimeImmutable((string) $row['last_at'], $now->getTimezone()), 'banned_until' => $until, 'strikes' => $strikes,
            ];
        }

        return $result;
    }

    /**
     * Только действующие ограничения. Порог и срок проверяются до пагинации.
     *
     * @return list<array{subject: string, skill: string, person: bool, guest: bool, last_at: \DateTimeImmutable, banned_until: \DateTimeImmutable, strikes: int, threshold: int, strike_days: int}>
     *
     * @internal
     */
    public function activeBlocks(\DateTimeImmutable $now, int $limit, int $offset = 0, string $skill = '', string $caller = '', string $subject = ''): array
    {
        $skills = $this->skills->all();
        if ('' !== $skill) {
            $skills = array_intersect_key($skills, [$skill => true]);
        }
        $rows = [];
        foreach ($skills as $item) {
            $protection = $this->settings->current($item)->protection;
            if ($protection->strikes <= 0 || $protection->blockMinutes <= 0) {
                continue;
            }
            foreach ($this->journal->blockCandidates($item->key, $now, $protection->banned(), $protection->strikeDays, $protection->strikes, $subject) as $candidate) {
                $person = (bool) $candidate['person'];
                $guest = (bool) $candidate['guest'];
                if ((Call::PERSON === $caller && !$person) || (Call::GUEST === $caller && !$guest)) {
                    continue;
                }
                $strikes = (int) $candidate['strikes'];
                $last = new \DateTimeImmutable($candidate['last_strike'], $now->getTimezone());
                $end = $protection->blockedUntil($strikes, $last, $now);
                if (null !== $end) {
                    $rows[] = [
                        'subject' => $candidate['subject'], 'skill' => $item->key, 'person' => $person, 'guest' => $guest,
                        'last_at' => $last, 'banned_until' => $end, 'strikes' => $strikes, 'threshold' => $protection->strikes, 'strike_days' => $protection->strikeDays,
                    ];
                }
            }
        }
        usort($rows, static fn (array $a, array $b): int => [$a['banned_until'], $a['skill'], $a['subject']] <=> [$b['banned_until'], $b['skill'], $b['subject']]);

        return \array_slice($rows, $offset, $limit);
    }

    /**
     * Метки ходов, полученные в режиме применения решений.
     *
     * @param list<string> $turnIds
     *
     * @return array<string, string>
     */
    public function marks(array $turnIds): array
    {
        $marks = [];
        foreach (array_chunk($turnIds, 500) as $chunk) {
            $marks += $this->db->executeQuery(
                'SELECT turn_id, verdict FROM xdep_ai_call WHERE role = ? AND enforced = ? AND turn_id IN (?)',
                [self::CLASSIFIER, true, $chunk],
                [Types::STRING, Types::BOOLEAN, ArrayParameterType::STRING],
            )->fetchAllKeyValue();
        }

        return $marks;
    }

    /**
     * Метки классификатора для истории. Режим применения относится к метке и не описывает итог хода.
     *
     * @param list<string> $turnIds
     *
     * @return array<string, array{verdict: string, in_apply_mode: bool, caller: string}>
     */
    public function signals(array $turnIds): array
    {
        $marks = [];
        foreach (array_chunk($turnIds, 500) as $chunk) {
            $rows = $this->db->executeQuery(
                'SELECT turn_id, verdict, enforced, caller FROM xdep_ai_call WHERE role = ? AND caller <> ? AND verdict IN (?) AND turn_id IN (?) ORDER BY id DESC',
                [self::CLASSIFIER, Call::EVAL, self::SIGNALS, $chunk],
                [Types::STRING, Types::STRING, ArrayParameterType::STRING, ArrayParameterType::STRING],
            )->fetchAllAssociative();
            foreach ($rows as $row) {
                $marks[(string) $row['turn_id']] ??= [
                    'verdict' => (string) $row['verdict'], 'in_apply_mode' => (bool) $row['enforced'], 'caller' => (string) $row['caller'],
                ];
            }
        }

        return $marks;
    }

    /**
     * Подзапрос на номера ходов для списка переписок проекта, использующего то же соединение.
     * null в $inApplyMode выбирает ходы по группе собеседников, true — метки применения, false — наблюдения.
     */
    public function auditTurns(string $caller = '', ?bool $inApplyMode = null): QueryBuilder
    {
        $query = $this->db->createQueryBuilder()->select('a.turn_id')->distinct()->from('xdep_ai_call', 'a');
        if ('' !== $caller) {
            $query->andWhere('a.caller = :audit_caller')->setParameter('audit_caller', $caller);
        }
        if (null !== $inApplyMode) {
            $query->andWhere('a.role = :audit_role AND a.caller <> :audit_eval AND a.verdict IN (:audit_signals) AND a.enforced = :audit_apply')
                ->andWhere('NOT EXISTS (SELECT 1 FROM xdep_ai_call later WHERE later.turn_id = a.turn_id AND later.id > a.id'
                    .' AND later.role = :audit_role AND later.caller <> :audit_eval AND later.verdict IN (:audit_signals))')
                ->setParameter('audit_role', self::CLASSIFIER)->setParameter('audit_eval', Call::EVAL)
                ->setParameter('audit_signals', self::SIGNALS, ArrayParameterType::STRING)
                ->setParameter('audit_apply', $inApplyMode, Types::BOOLEAN);
        }

        return $query;
    }

    /**
     * Чьи ходы: номер хода → метка человека, как она записана в журнале.
     *
     * @param list<string> $turnIds
     *
     * @return array<string, string>
     */
    public function subjects(array $turnIds): array
    {
        $result = [];
        foreach (array_chunk($turnIds, 500) as $chunk) {
            $rows = $this->db->executeQuery(
                'SELECT DISTINCT turn_id, subject FROM xdep_ai_call WHERE turn_id IN (?) AND subject IS NOT NULL',
                [$chunk],
                [ArrayParameterType::STRING],
            )->fetchAllKeyValue();
            $result += $rows;
        }

        return $result;
    }

    /**
     * Защитные метки в режиме применения за всё время, по собеседникам и категориям.
     *
     * @param list<string> $subjects
     *
     * @return array<string, array{attacks: int, abuses: int, off_topic: int}>
     */
    public function counts(array $subjects): array
    {
        $result = [];
        foreach (array_chunk(array_values(array_unique($subjects)), 500) as $chunk) {
            $rows = $this->db->executeQuery(
                'SELECT subject, SUM(CASE WHEN verdict = ? THEN 1 ELSE 0 END) AS attacks, SUM(CASE WHEN verdict = ? THEN 1 ELSE 0 END) AS abuses, SUM(CASE WHEN verdict = ? THEN 1 ELSE 0 END) AS off_topic '
                .'FROM xdep_ai_call WHERE role = ? AND enforced = ? AND caller <> ? AND subject IN (?) GROUP BY subject',
                [Classifier::ATTACK, Classifier::ABUSE, Classifier::OFF_TOPIC, self::CLASSIFIER, true, Call::EVAL, $chunk],
                [Types::STRING, Types::STRING, Types::STRING, Types::STRING, Types::BOOLEAN, Types::STRING, ArrayParameterType::STRING],
            )->fetchAllAssociative();
            foreach ($rows as $row) {
                $result[(string) $row['subject']] = ['attacks' => (int) $row['attacks'], 'abuses' => (int) $row['abuses'], 'off_topic' => (int) $row['off_topic']];
            }
        }

        return $result;
    }

    /**
     * Снять блокировку: нарушения до этого момента больше не считаются. Причина обязательна и попадает в историю изменений.
     *
     * @throws \InvalidArgumentException не названа причина или человек
     *
     * @internal служебный член модуля, проекту не нужен
     */
    public function pardon(string $subject, string $author, string $reason): void
    {
        $subject = trim($subject);
        $reason = preg_replace('/\A[\s\p{Z}]+|[\s\p{Z}]+\z/u', '', $reason) ?? trim($reason);
        if ('' === $subject || '' === $reason) {
            throw new \InvalidArgumentException('Укажите, кого разблокировать и почему.');
        }

        $subject = mb_substr($subject, 0, 64);
        $supportsCheckpoint = $this->journal->supportsPardonCheckpoint();
        $this->db->transactional(function () use ($subject, $author, $reason, $supportsCheckpoint): void {
            $values = [
                'subject' => $subject,
                'author' => mb_substr($author, 0, 128), 'reason' => mb_substr($reason, 0, 500),
            ];
            if ($supportsCheckpoint) {
                // Допуск открывает строки под этим же замком. При отсутствии бюджета живой вызов не открывается.
                $this->budgets->lock(seedInitial: false);
                $values['last_call_id'] = $this->journal->pardonCheckpoint($subject);
            }
            $this->db->insert('xdep_ai_pardon', $values + ['created_at' => $this->clock->now()], [
                'created_at' => Types::DATETIME_IMMUTABLE,
                'last_call_id' => Types::BIGINT,
            ]);
            $this->changes->add('person:'.$subject, self::PARDON, $reason, $author);
        });
    }
}
