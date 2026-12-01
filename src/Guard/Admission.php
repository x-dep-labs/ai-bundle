<?php

declare(strict_types=1);

namespace XDep\AiBundle\Guard;

use Doctrine\DBAL\Connection;
use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\LogLevel;
use Symfony\Component\Clock\ClockInterface;
use XDep\AiBundle\Entity\ChangeRecord;
use XDep\AiBundle\Gateway\Call;
use XDep\AiBundle\Gateway\CallRefused;
use XDep\AiBundle\Journal\CallJournal;
use XDep\AiBundle\State\ChangeLog;

/**
 * Допуск вызова: лимиты человека и бюджет проверяются, и строка журнала открывается одной транзакцией.
 *
 * Учёт один — журнал вызовов. Строка «вызов начат» несёт отложенную сумму, поэтому следующий вызов видит
 * и потраченное, и то, что тратится прямо сейчас. На время проверки строка бюджета заблокирована:
 * два одновременных вызова не могут оба пройти в последний остаток. Обращение к провайдеру идёт уже
 * после транзакции, замок на это время не держится.
 */
final class Admission
{
    private ?string $evalLabel = null;
    private int $evalLimit = 0;

    /** Временный лимит конкретного консольного прогона. Обычные обращения сохраняют свои правила допуска. */
    public function withEvalBudget(string $label, int $microRub, \Closure $run): mixed
    {
        if ('' === $label || $microRub < 1 || null !== $this->evalLabel) {
            throw new \InvalidArgumentException('Нужны метка и положительный бюджет отдельного прогона.');
        }
        $this->evalLabel = $label;
        $this->evalLimit = $microRub;
        try {
            return $run();
        } finally {
            $this->evalLabel = null;
            $this->evalLimit = 0;
        }
    }

    /** @internal служебный член модуля, проекту не нужен */
    public function __construct(
        private readonly Connection $db,
        private readonly CallJournal $journal,
        private readonly BudgetStore $budgets,
        private readonly ChangeLog $changes,
        private readonly ClockInterface $clock,
        private readonly ?EventDispatcherInterface $events = null,
        private readonly ?LoggerInterface $logger = null,
    ) {
    }

    /**
     * @param int $reserveMicroRub верхняя граница стоимости вызова
     *
     * @return int номер открытой строки журнала
     *
     * @throws CallRefused вызов не помещается в лимит человека или в бюджет; отказ записан в журнал
     *
     * @internal служебный член модуля, проекту не нужен
     */
    public function admit(Call $call, int $attempt, int $reserveMicroRub, Limits $limits, Protection $protection = new Protection(), ?string $providerContext = null): int
    {
        $now = $this->clock->now();
        /** @var list<BudgetAlert> $alerts */
        $alerts = [];

        try {
            $result = $this->db->transactional(function () use ($call, $attempt, $reserveMicroRub, $limits, $protection, $providerContext, $now, &$alerts): int|CallRefused {
                $budgetLocked = $this->budgets->lock();
                $refusal = $this->outsideEvalRun($call) ?? $this->personal($call, $reserveMicroRub, $limits, $protection, $now) ?? $this->turnCap($call, $reserveMicroRub, $limits);
                // Первый бюджет мог появиться после попытки взять замок. Живой вызов открывается только под замком.
                $refusal ??= !$budgetLocked && Call::EVAL !== $call->caller
                    ? new CallRefused(CallRefused::BUDGET_NOT_SET)
                    : $this->budget($call, $reserveMicroRub, $now, $alerts);
                if (null === $refusal && Call::EVAL === $call->caller
                    && $this->journal->evalExposure($this->evalLabel ?? throw new \LogicException('Эталонный вызов допущен вне прогона.')) + $reserveMicroRub > $this->evalLimit) {
                    $refusal = new CallRefused('budget_eval');
                }
                if (null !== $refusal) {
                    $this->journal->refused($call, $attempt, $refusal->reason);

                    return $refusal;
                }

                return $this->journal->open($call, $attempt, $reserveMicroRub, $providerContext);
            });
        } catch (\Throwable $error) {
            // Лимиты и бюджет проверить нельзя: вызов не делается, а человек получает заготовленный текст. В лог — только место сбоя.
            $this->logger?->error('Допуск вызова не выполнен: {class} в {file}:{line}.', [
                'class' => $error::class, 'file' => $error->getFile(), 'line' => $error->getLine(),
            ]);

            throw new CallRefused(CallRefused::ADMISSION_UNAVAILABLE);
        }

        foreach ($alerts ?? [] as $alert) {
            // Модуль сообщает о пороге сам, даже если на событие никто не подписан. В описании нет данных людей.
            $this->logger?->log(BudgetAlert::STOP === $alert->kind ? LogLevel::CRITICAL : LogLevel::WARNING, 'Порог бюджета: {alert}', ['alert' => $alert->describe()]);
            // Вызов уже допущен или отклонён. Сбой у получателя оповещения этого не меняет.
            try {
                $this->events?->dispatch($alert);
            } catch (\Throwable $error) {
                $this->logger?->error('Получатель оповещения о бюджете упал: {class} в {file}:{line}.', [
                    'class' => $error::class, 'file' => $error->getFile(), 'line' => $error->getLine(),
                ]);
            }
        }
        if ($result instanceof CallRefused) {
            throw $result;
        }

        return $result;
    }

    /**
     * Бесплатная реплика соблюдает активные блокировки. Она не занимает деньги и не открывает платный ход.
     *
     * @internal служебный член модуля, проекту не нужен
     */
    public function canAnswerLocally(Call $call, int $minimumReserve, Limits $limits, Protection $protection): bool
    {
        $now = $this->clock->now();
        $alerts = null;

        try {
            return null === $this->outsideEvalRun($call)
                && null === $this->personal($call, $minimumReserve, $limits, $protection, $now)
                && null === $this->budget($call, $minimumReserve, $now, $alerts);
        } catch (\Throwable $error) {
            // Проверить нельзя — бесплатный ответ не выдаётся: закрыто по умолчанию.
            $this->logger?->error('Проверка допуска не выполнена: {class} в {file}:{line}.', [
                'class' => $error::class, 'file' => $error->getFile(), 'line' => $error->getLine(),
            ]);

            return false;
        }
    }

    /**
     * Лимиты одного человека. Считаются по журналу: сколько ходов и рублей уже записано на его метку.
     */
    private function personal(Call $call, int $reserve, Limits $limits, Protection $protection, \DateTimeImmutable $now): ?CallRefused
    {
        if (Call::EVAL === $call->caller || null === $call->subject || '' === $call->subject) {
            return null;
        }
        $use = $this->journal->subjectUse($call->subject, $call->skill, $call->turnId, $now, $protection->banned(), $protection->strikeDays);

        $blocked = $protection->blockedUntil($use['strikes'], $use['last_strike'], $now);
        if (null !== $blocked) {
            return new CallRefused(CallRefused::BLOCKED, until: $blocked);
        }
        $perHour = $limits->turnsHour($call->caller);
        if ($perHour > 0 && $use['turns_hour'] >= $perHour) {
            $until = $this->journal->hourlyLimitUntil($call->subject, $call->skill, $call->turnId, $now, $perHour);

            return new CallRefused(CallRefused::LIMIT_HOUR, until: $until);
        }
        $tomorrow = Period::end(Period::DAY, $now);
        $perDay = $limits->turnsDay($call->caller);
        if ($perDay > 0 && $use['turns_day'] >= $perDay) {
            return new CallRefused(CallRefused::LIMIT_DAY, until: $tomorrow);
        }
        $spendDay = $limits->microRubDay($call->caller);
        if ($spendDay > 0 && $use['spent_day'] + $reserve > $spendDay) {
            return new CallRefused(CallRefused::LIMIT_SPEND, until: $tomorrow);
        }

        return null;
    }

    /**
     * Прогон эталонного набора обходит лимиты человека, поэтому идёт только внутри {@see withEvalBudget} и только под меткой этого прогона.
     * Иначе вызов с признаком прогона из живого потока не имел бы ни личных лимитов, ни собственного потолка.
     */
    private function outsideEvalRun(Call $call): ?CallRefused
    {
        if (Call::EVAL === $call->caller && (null === $this->evalLabel || $call->subject !== $this->evalLabel)) {
            return new CallRefused(CallRefused::EVAL_OUTSIDE_RUN);
        }

        return null;
    }

    /**
     * Предел рублей на один ход: уже занятое ходом плюс резерв этого вызова не должно его превышать.
     * Ограничивает ход, который разросся (повторы, длинная история), а не человека: до бюджета такой вызов не доходит.
     */
    private function turnCap(Call $call, int $reserve, Limits $limits): ?CallRefused
    {
        $cap = $limits->microRubTurn($call->caller);
        if ($cap > 0 && $this->journal->turnExposure($call->turnId) + $reserve > $cap) {
            return new CallRefused(CallRefused::LIMIT_TURN);
        }

        return null;
    }

    /**
     * Бюджет: общий, доля навыка и дневной предел гостей. Вызов проходит, только если бюджет задан и его резерв помещается везде.
     *
     * @param list<BudgetAlert>|null $alerts сюда добавляются оповещения; null — только проверить без изменения бюджета
     */
    private function budget(Call $call, int $reserve, \DateTimeImmutable $now, ?array &$alerts): ?CallRefused
    {
        $budget = $this->budgets->current();
        if (null === $budget || !$budget->isSet()) {
            // Бюджет закрыт по умолчанию. У эталонной кампании свой потолок, общий бюджет ей не нужен.
            return Call::EVAL === $call->caller ? null : new CallRefused(CallRefused::BUDGET_NOT_SET);
        }
        // Что проверяется для этого вызова: период, область, чей расход, предел, причина отказа.
        $checks = [];
        foreach (Period::ALL as $period) {
            $checks[] = [$period, BudgetAlert::ALL, 'all', $budget->limit($period), CallRefused::BUDGET.'_'.$period];
            $checks[] = [$period, 'skill:'.$call->skill, 'skill', $budget->skillLimit($period, $call->skill), CallRefused::BUDGET.'_skill_'.$period];
        }
        if (Call::GUEST === $call->caller) {
            $checks[] = [Period::DAY, BudgetAlert::GUESTS, 'guests', $budget->guestsDay, CallRefused::BUDGET.'_guests'];
        }
        $marks = $budget->marks;
        // Жёсткий порог — защёлка. Остановленное остаётся остановленным до конца периода или до правки бюджета,
        // даже если резервы начатых вызовов потом вернулись: иначе ИИ мигал бы у самого предела.
        foreach ($checks as [$period, $scope, , $limit, $reason]) {
            if (null !== $limit && ($marks[BudgetAlert::STOP.':'.$period.':'.$scope] ?? null) === Period::key($period, $now)) {
                return new CallRefused($reason, until: Period::end($period, $now));
            }
        }
        $occupied = $this->journal->occupied($now, $call->skill);
        $refusal = null;

        $check = static function (string $period, string $scope, int $spent, ?int $limit, string $reason) use ($reserve, $now, $budget, &$marks, &$alerts, &$refusal): void {
            if (null === $limit) {
                return;
            }
            $until = Period::end($period, $now);
            $kind = match (true) {
                $spent + $reserve > $limit => BudgetAlert::STOP,
                BudgetAlert::ALL === $scope && ($spent + $reserve) * 100 >= $limit * $budget->warnPercent => BudgetAlert::WARN,
                default => null,
            };
            if (BudgetAlert::STOP === $kind) {
                $refusal ??= new CallRefused($reason, until: $until);
            }
            if (null === $kind || null === $alerts) {
                return;
            }
            // Об одном пороге сообщается один раз за период: отметка хранит имя периода, в котором сообщили.
            $mark = $kind.':'.$period.':'.$scope;
            $key = Period::key($period, $now);
            if (($marks[$mark] ?? null) !== $key) {
                $marks[$mark] = $key;
                $alerts[] = new BudgetAlert($kind, $period, $scope, $spent, $limit, $until);
            }
        };

        foreach ($checks as [$period, $scope, $whose, $limit, $reason]) {
            $check($period, $scope, $occupied[$period][$whose], $limit, $reason);
        }

        if (null !== $alerts && $marks !== $budget->marks) {
            $this->budgets->mark($marks);
            foreach ($alerts as $alert) {
                if (BudgetAlert::STOP === $alert->kind) {
                    // Остановка по бюджету видна там же, где ручные переключения: в журнале изменений.
                    $this->changes->add(BudgetStore::SCOPE, ChangeRecord::SWITCHED_OFF, 'Остановлено по бюджету: '.$alert->describe(), 'система');
                }
            }
        }

        return $refusal;
    }
}
