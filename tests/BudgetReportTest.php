<?php

declare(strict_types=1);

namespace XDep\AiBundle\Tests;

use PHPUnit\Framework\TestCase;
use XDep\AiBundle\Admin\BudgetReport;
use XDep\AiBundle\Admin\JournalFilter;
use XDep\AiBundle\Admin\SpendChart;
use XDep\AiBundle\Entity\CallRecord;
use XDep\AiBundle\Gateway\Call;
use XDep\AiBundle\Gateway\CallRefused;
use XDep\AiBundle\Gateway\ChatRequest;
use XDep\AiBundle\Gateway\Usage;
use XDep\AiBundle\Guard\Limits;
use XDep\AiBundle\Tests\Support\GatewayFactory;

/**
 * Данные страницы бюджета: динамика, «кто потратил», отказы; параметры журнала; геометрия столбиков.
 */
final class BudgetReportTest extends TestCase
{
    private GatewayFactory $f;
    private BudgetReport $report;

    protected function setUp(): void
    {
        $this->f = new GatewayFactory();
        $this->report = new BudgetReport($this->f->db);
    }

    public function testDailySpendIsThirtyDaysOldToNewWithZerosAndComesFromDayTotals(): void
    {
        $this->call('a', Call::PERSON, 20_000);
        $this->f->clock->sleep(2 * 86400);
        $this->call('a', Call::GUEST, 30_000);
        $this->call('b', Call::PERSON, 5_000);

        $days = $this->report->dailySpend($this->f->clock->now());
        self::assertCount(30, $days);
        self::assertSame('2026-10-20', array_key_first($days));
        self::assertSame('2026-11-18', array_key_last($days));
        self::assertSame(20_000, $days['2026-11-16']);
        self::assertSame(0, $days['2026-11-17']);
        self::assertSame(35_000, $days['2026-11-18'], 'Гости и клиенты вместе, как в бюджете');
        self::assertSame(55_000, array_sum($days));
    }

    public function testTopSubjectsRanksByCostSplitsCallersAndSkipsRefusals(): void
    {
        $this->call('guest-cheap', Call::GUEST, 1_000);
        $this->call('guest-rich', Call::GUEST, 9_000);
        $this->call('guest-rich', Call::GUEST, 2_000);
        $this->call('client-1', Call::PERSON, 4_000);
        $this->call('guest-rich', Call::GUEST, 3_000, pending: true);
        // Отказ стоит ноль и в расход не идёт.
        $this->f->journal->refused($this->request('guest-refused', Call::GUEST), 1, CallRefused::LIMIT_HOUR);
        $since = $this->f->clock->now()->setTime(0, 0);

        $guests = $this->report->topSubjects($since, Call::GUEST);
        self::assertSame(['guest-rich', 'guest-cheap'], array_column($guests, 'subject'));
        self::assertSame([11_000, 1_000], array_column($guests, 'cost_micro_rub'));
        self::assertSame([3, 1], array_column($guests, 'calls'));
        self::assertSame([1, 0], array_column($guests, 'pending'), 'Вызов с неизвестной стоимостью отмечен');
        self::assertSame(['client-1'], array_column($this->report->topSubjects($since, Call::PERSON), 'subject'));
        self::assertSame([], $this->report->topSubjects($since->modify('+1 day'), Call::GUEST), 'За пустой период — пусто');
    }

    public function testTopSubjectsShowsTenAtMost(): void
    {
        for ($i = 1; $i <= 12; ++$i) {
            $this->call('guest-'.$i, Call::GUEST, $i * 1_000);
        }
        $top = $this->report->topSubjects($this->f->clock->now()->setTime(0, 0), Call::GUEST);

        self::assertCount(10, $top);
        self::assertSame('guest-12', $top[0]['subject']);
        self::assertSame('guest-3', $top[9]['subject']);
    }

    public function testRefusalsAreCountedByReasonMostFrequentFirstAndOnlyInThePeriod(): void
    {
        $refuse = function (string $reason, int $times, string $subject = 'client-1'): void {
            for ($i = 0; $i < $times; ++$i) {
                $this->f->journal->refused($this->request($subject, Call::PERSON), 1, $reason);
            }
        };
        $refuse(CallRefused::BUDGET_NOT_SET, 1);
        $refuse(CallRefused::LIMIT_HOUR, 3);
        $refuse(CallRefused::LIMIT_TURN, 2);
        $this->call('client-1', Call::PERSON, 1_000);
        $this->f->clock->sleep(10 * 86400);
        $refuse(CallRefused::LIMIT_DAY, 5);

        $since = $this->f->clock->now()->modify('-6 days');
        self::assertSame([['reason' => 'limit_day', 'calls' => 5]], $this->report->refusals($since), 'Старые отказы в неделю не входят, ответ — не отказ');
        self::assertSame(
            [['limit_day', 5], ['limit_hour', 3], ['limit_turn', 2], ['budget_not_set', 1]],
            array_map(static fn (array $row): array => [$row['reason'], $row['calls']], $this->report->refusals($since->modify('-30 days'))),
        );
    }

    public function testHasCallsTellsAnEmptyJournalFromAnEmptyPeriod(): void
    {
        self::assertFalse($this->report->hasCalls());
        $this->call('client-1', Call::PERSON, 1_000);
        self::assertTrue($this->report->hasCalls());
    }

    public function testJournalFilterAcceptsGoodValuesAndRebuildsLinks(): void
    {
        $outcomes = [CallRecord::OK, CallRecord::REFUSED];
        $filter = JournalFilter::fromQuery(['skill' => 'consultant', 'outcome' => 'refused', 'subject' => 'guest-0123456789abcdef', 'from' => '2026-11-01', 'to' => '2026-11-15', 'page' => '3'], $outcomes);

        self::assertSame([], $filter->errors);
        self::assertSame(['consultant', 'refused', 'guest-0123456789abcdef', '2026-11-01', '2026-11-15', 3], [$filter->skill, $filter->outcome, $filter->subject, $filter->from?->format('Y-m-d'), $filter->to?->format('Y-m-d'), $filter->page]);
        self::assertSame(['skill' => 'consultant', 'outcome' => 'refused', 'subject' => 'guest-0123456789abcdef', 'from' => '2026-11-01', 'to' => '2026-11-15', 'page' => 4], $filter->toQuery(4));
        self::assertArrayNotHasKey('page', $filter->toQuery(1));
        self::assertSame([], (new JournalFilter())->toQuery());
    }

    public function testJournalFilterPreservesReportConditionsAcrossPages(): void
    {
        $query = [
            'skill' => 'продажи/42', 'outcome' => 'attempted', 'subject' => 'guest-0123456789abcdef',
            'from' => '2026-11-01', 'to' => '2026-11-07', 'caller' => 'users', 'model' => 'vendor/model:latest',
        ];
        $filter = JournalFilter::fromQuery($query, [JournalFilter::ATTEMPTED, CallRecord::REFUSED]);

        self::assertSame([], $filter->errors);
        self::assertSame($query + ['page' => 2], $filter->toQuery(2));

        $filter = JournalFilter::fromQuery(['reason' => 'unknown', 'caller' => 'eval'], [CallRecord::REFUSED]);
        self::assertSame(['outcome' => 'refused', 'caller' => 'eval', 'reason' => 'unknown'], $filter->toQuery());

        $filter = JournalFilter::fromQuery(['outcome' => 'attempted', 'reason' => 'budget_day'], [JournalFilter::ATTEMPTED]);
        self::assertCount(1, $filter->errors);
        self::assertSame(['outcome' => 'attempted'], $filter->toQuery());
    }

    /**
     * @param array<string, mixed> $query
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('badQueries')]
    public function testJournalFilterDropsBadValuesWithAnExplanation(array $query, string $expectedError): void
    {
        $filter = JournalFilter::fromQuery($query, [CallRecord::OK]);

        self::assertCount(1, $filter->errors);
        self::assertStringContainsString($expectedError, $filter->errors[0]);
        self::assertSame([], $filter->toQuery(1), 'Негодный фильтр в запрос не попадает');
        self::assertSame(1, $filter->page);
    }

    /**
     * @return iterable<string, array{array<string, mixed>, string}>
     */
    public static function badQueries(): iterable
    {
        yield 'навык с кавычкой' => [['skill' => "x' OR '1'='1"], 'навык'];
        yield 'навык с управляющим символом' => [['skill' => "\tпродажи/42"], 'навык'];
        yield 'исход не из списка' => [['outcome' => 'weird'], 'исхода'];
        yield 'группа не из списка' => [['caller' => 'outside'], 'Группа'];
        yield 'модель с управляющим символом' => [['model' => "vendor\nmodel"], 'модели'];
        yield 'код причины с кавычкой' => [['reason' => "budget_day'"], 'Код причины'];
        yield 'метка с управляющим символом' => [['subject' => "a\nb"], 'Метка'];
        yield 'метка длиннее 64' => [['subject' => str_repeat('я', 65)], 'Метка'];
        yield 'дата не по формату' => [['from' => '15.11.2026'], 'дата'];
        yield 'несуществующая дата' => [['to' => '2026-02-31'], 'дата'];
        yield 'даты наоборот' => [['from' => '2026-11-20', 'to' => '2026-11-10'], 'позже'];
        yield 'страница не число' => [['page' => 'abc'], 'страницы'];
        yield 'страница ноль' => [['page' => '0'], 'страницы'];
        yield 'страница отрицательная' => [['page' => '-3'], 'страницы'];
    }

    public function testJournalFilterIgnoresArraysInsteadOfStrings(): void
    {
        $filter = JournalFilter::fromQuery(['skill' => ['a'], 'subject' => ['b'], 'page' => ['2']], []);

        self::assertSame(['', '', 1], [$filter->skill, $filter->subject, $filter->page]);
    }

    public function testChartHasABarPerDayALimitLineAndAnEmptyFlag(): void
    {
        $days = [];
        for ($i = 1; $i <= 30; ++$i) {
            $days[\sprintf('2026-11-%02d', $i)] = 0;
        }
        self::assertTrue(SpendChart::build($days, 1_000_000)['empty'], 'Предел есть, а расхода нет — рисовать нечего');

        $days['2026-11-10'] = 400_000;
        $days['2026-11-11'] = 2_000_000;
        $chart = SpendChart::build($days, 1_000_000);
        self::assertFalse($chart['empty']);
        self::assertCount(30, $chart['bars']);
        self::assertSame([false, true], [$chart['bars'][9]['over'], $chart['bars'][10]['over']], 'Выше предела — отмечено');
        self::assertNotNull($chart['limit_y']);
        self::assertLessThan($chart['bars'][9]['y'], $chart['limit_y'], 'Линия предела выше столбика в 0,4 ₽ и ниже столбика в 2 ₽');
        self::assertGreaterThan($chart['bars'][10]['y'], $chart['limit_y']);
        self::assertSame([0, 1_000_000, 2_000_000], array_column($chart['ticks'], 'micro_rub'));
        self::assertNull(SpendChart::build($days, null)['limit_y']);
        self::assertSame('10.11', $chart['bars'][9]['label']);

        $farLimit = SpendChart::build($days, 100_000_000_000_000, compact: true);
        self::assertNull($farLimit['limit_y']);
        self::assertSame(100_000_000_000_000, $farLimit['limit']);
        self::assertGreaterThan(0, $farLimit['bars'][9]['h']);
        self::assertSame('30.11', $farLimit['x_labels'][array_key_last($farLimit['x_labels'])]['label']);

        $days['2026-11-12'] = 100_000_000_000_000;
        $large = SpendChart::build($days, 100_000_000_000_000);
        self::assertSame('100 000 000 ₽', $large['ticks'][2]['label']);
        self::assertGreaterThan($chart['left'], $large['left'], 'Для длинной подписи шкалы нужен больший отступ');
        self::assertGreaterThan($large['left'], $large['bars'][0]['x'], 'Столбики рисуются после области подписей');
    }

    private function request(string $subject, string $caller, string $turn = ''): ChatRequest
    {
        static $n = 0;

        return new ChatRequest('consultant', 'test-model', [['role' => 'user', 'content' => 'Привет']], 300, '' === $turn ? 'turn-'.++$n : $turn, subject: $subject, caller: $caller);
    }

    private function call(string $subject, string $caller, int $costMicroRub, bool $pending = false): void
    {
        $id = $this->f->admission->admit($this->request($subject, $caller), 1, 30_000, new Limits());
        // Стоимость остановленного вызова неизвестна: в сумму идёт ноль, вызов отмечен как «уточняется».
        $this->f->journal->close($id, $pending ? CallRecord::CANCELLED : CallRecord::OK, 10, new Usage(costRub: $pending ? '0' : \sprintf('%.6f', $costMicroRub / 1_000_000)), costPending: $pending);
    }
}
