<?php

declare(strict_types=1);

namespace XDep\AiBundle\Tests\MySql;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use XDep\AiBundle\Gateway\CallRefused;
use XDep\AiBundle\Gateway\ChatRequest;
use XDep\AiBundle\Guard\Limits;
use XDep\AiBundle\Tests\Support\GatewayFactory;
use XDep\AiBundle\Tests\Support\TestDatabase;

/**
 * Последний остаток бюджета при одновременных вызовах: проходит ровно один. На SQLite запись одна на базу,
 * гонку там не увидеть — поэтому настоящая MySQL и настоящие процессы.
 */
#[Group('mysql')]
final class AdmissionRaceTest extends TestCase
{
    private const int PROCESSES = 8;

    public function testOnlyOneOfParallelCallsGetsTheLastRemainder(): void
    {
        $setup = new GatewayFactory(db: TestDatabase::mysql());
        // День — 0,05 ₽, вызов резервирует 0,03 ₽: второй уже не помещается.
        $setup->db->executeStatement('UPDATE xdep_ai_budget SET day_micro_rub = 50000, week_micro_rub = 50000, month_micro_rub = 50000, warn_percent = 100');
        $setup->db->close();

        $start = microtime(true) + 1.0;
        $children = [];
        foreach (range(1, self::PROCESSES) as $n) {
            $pid = pcntl_fork();
            if (-1 === $pid) {
                self::fail('Процесс не запустился.');
            }
            if (0 === $pid) {
                exit(self::tryToAdmit($n, $start));
            }
            $children[] = $pid;
        }
        $codes = [];
        foreach ($children as $pid) {
            pcntl_waitpid($pid, $status);
            $codes[] = pcntl_wexitstatus($status);
        }
        sort($codes);

        self::assertSame(array_merge([0], array_fill(0, self::PROCESSES - 1, 1)), $codes, 'Ровно один вызов допущен (0), остальные отклонены бюджетом (1)');
        $check = TestDatabase::mysqlConnection();
        self::assertSame(1, (int) $check->fetchOne("SELECT COUNT(*) FROM xdep_ai_call WHERE outcome <> 'refused'"));
        self::assertSame(30000, (int) $check->fetchOne('SELECT SUM(micro_rub) FROM xdep_ai_day'));
    }

    /** Код выхода: 0 — допущен, 1 — отказ по бюджету, 2 — что-то другое. */
    private static function tryToAdmit(int $n, float $start): int
    {
        try {
            $f = new GatewayFactory(withBudget: false, db: TestDatabase::mysqlConnection());
            time_sleep_until($start);
            $f->admission->admit(new ChatRequest('consultant', 'test-model', [['role' => 'user', 'content' => 'Привет']], 300, 'race-'.$n, subject: 'client-'.$n), 1, 30000, new Limits());

            return 0;
        } catch (CallRefused $refused) {
            return str_starts_with($refused->reason, 'budget') ? 1 : 2;
        } catch (\Throwable) {
            return 2;
        }
    }
}
