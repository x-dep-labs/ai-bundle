<?php

declare(strict_types=1);

namespace XDep\AiBundle\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use XDep\AiBundle\Entity\CallRecord;
use XDep\AiBundle\Gateway\CallRefused;
use XDep\AiBundle\Gateway\ChatRequest;
use XDep\AiBundle\Gateway\DecisionRequest;
use XDep\AiBundle\Gateway\Usage;
use XDep\AiBundle\Guard\Admission;
use XDep\AiBundle\Guard\BudgetStore;
use XDep\AiBundle\Guard\Classifier;
use XDep\AiBundle\Guard\Limits;
use XDep\AiBundle\Guard\Protection;
use XDep\AiBundle\Guard\Violations;
use XDep\AiBundle\Tests\Support\GatewayFactory;

final class PardonTest extends TestCase
{
    private const string SUBJECT = 'client-a';
    private const string SKILL = 'consultant';

    private GatewayFactory $fixture;
    private Violations $violations;
    private Protection $protection;

    protected function setUp(): void
    {
        $f = $this->fixture = new GatewayFactory(['protection' => ['strikes' => 1]]);
        $this->protection = $f->settings->current($f->skills->get(self::SKILL))->protection;
        $this->violations = new Violations($f->db, $f->journal, $f->skills, $f->settings, $f->changes, $f->clock, $f->budgets);
    }

    public function testSameSecondPardonCountsOnlyCallsOpenedAfterIt(): void
    {
        $inFlight = $this->open('in-flight');
        $previous = $this->open('previous');
        $this->markAttack($previous);

        $this->violations->pardon(self::SUBJECT, 'оператор', 'Проверка сброса');
        self::assertSame($previous, (int) $this->fixture->db->fetchOne('SELECT last_call_id FROM xdep_ai_pardon'));
        $this->markAttack($inFlight);
        self::assertSame(0, $this->strikes());
        self::assertSame([], $this->activeBlocks());
        self::assertIsInt($this->admitChat('after-pardon'));

        $this->markAttack($this->open('new'));
        self::assertSame(1, $this->strikes());
        self::assertSame(1, $this->activeBlocks()[0]['strikes']);
        self::assertSame(3, $this->violations->counts([self::SUBJECT])[self::SUBJECT]['attacks']);
        self::assertSame('Проверка сброса', $this->fixture->db->fetchOne("SELECT reason FROM xdep_ai_change WHERE action = 'pardon'"));

        try {
            $this->admitChat('blocked');
            self::fail('Новая метка уже блокирует вызов.');
        } catch (CallRefused $refused) {
            self::assertSame(CallRefused::BLOCKED, $refused->reason);
        }
    }

    public function testPardonCanPrecedeTheFirstBudgetAndCall(): void
    {
        $f = new GatewayFactory(withBudget: false);
        $budget = new BudgetStore($f->db, $f->changes, $f->clock, ['day_rub' => 5]);
        $violations = new Violations($f->db, $f->journal, $f->skills, $f->settings, $f->changes, $f->clock, $budget);
        $violations->pardon(self::SUBJECT, 'оператор', 'Сброс до первого вызова');

        self::assertFalse($budget->isSaved(), 'Сброс сам не сохраняет стартовый бюджет.');
        self::assertSame(0, (int) $f->db->fetchOne('SELECT last_call_id FROM xdep_ai_pardon'));

        $admission = new Admission($f->db, $f->journal, $budget, $f->changes, $f->clock);
        $id = $admission->admit(new DecisionRequest(self::SKILL, 'test-judge', [], [], 'first', subject: self::SUBJECT), 1, 0, new Limits());
        $f->journal->close($id, CallRecord::OK, 100, new Usage());
        $f->journal->verdict($id, Classifier::ATTACK, true, []);

        self::assertTrue($budget->isSaved());
        self::assertSame(1, $f->journal->subjectUse(self::SUBJECT, self::SKILL, '', $f->clock->now(), [Classifier::ATTACK])['strikes']);
    }

    #[DataProvider('legacySchemas')]
    public function testLegacyPardonKeepsItsTimeCutoff(bool $withCheckpointColumn): void
    {
        $this->markAttack($this->open('previous'));
        if ($withCheckpointColumn) {
            $this->fixture->db->insert('xdep_ai_pardon', [
                'subject' => self::SUBJECT, 'created_at' => $this->fixture->clock->now()->format('Y-m-d H:i:s'),
                'author' => 'оператор', 'reason' => 'Сброс до обновления',
            ]);
        } else {
            $this->fixture->db->executeStatement('ALTER TABLE xdep_ai_pardon DROP COLUMN last_call_id');
            $this->violations->pardon(self::SUBJECT, 'оператор', 'Сброс до миграции');
        }

        $this->markAttack($this->open('same-second'));
        self::assertSame(0, $this->strikes());
        self::assertSame([], $this->activeBlocks());
        $this->fixture->clock->sleep(1);
        $this->markAttack($this->open('next-second'));
        self::assertSame(1, $this->strikes());
        self::assertSame(1, $this->activeBlocks()[0]['strikes']);
    }

    /** @return iterable<string, array{bool}> */
    public static function legacySchemas(): iterable
    {
        yield 'старый сброс после миграции' => [true];
        yield 'схема до миграции' => [false];
    }

    private function open(string $turn): int
    {
        return $this->fixture->admission->admit(
            new DecisionRequest(self::SKILL, 'test-judge', [], [], $turn, subject: self::SUBJECT),
            1, 0, new Limits(), $this->protection,
        );
    }

    private function markAttack(int $id): void
    {
        $this->fixture->journal->close($id, CallRecord::OK, 100, new Usage());
        $this->fixture->journal->verdict($id, Classifier::ATTACK, true, []);
    }

    private function admitChat(string $turn): int
    {
        return $this->fixture->admission->admit(
            new ChatRequest(self::SKILL, 'test-model', [], 10, $turn, subject: self::SUBJECT),
            1, 0, new Limits(), $this->protection,
        );
    }

    private function strikes(): int
    {
        $f = $this->fixture;

        return $f->journal->subjectUse(self::SUBJECT, self::SKILL, '', $f->clock->now(), $this->protection->banned())['strikes'];
    }

    /** @return list<array{strikes: int}> */
    private function activeBlocks(): array
    {
        return $this->violations->activeBlocks($this->fixture->clock->now(), 10);
    }
}
