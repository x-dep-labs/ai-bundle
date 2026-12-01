<?php

declare(strict_types=1);

namespace XDep\AiBundle\Tests;

use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use XDep\AiBundle\Entity\CallRecord;
use XDep\AiBundle\Gateway\AiTunnelGateway;
use XDep\AiBundle\Gateway\Call;
use XDep\AiBundle\Gateway\CallRefused;
use XDep\AiBundle\Gateway\ChatRequest;
use XDep\AiBundle\Gateway\Usage;
use XDep\AiBundle\Guard\Admission;
use XDep\AiBundle\Guard\BudgetAlert;
use XDep\AiBundle\Guard\BudgetStore;
use XDep\AiBundle\Guard\Limits;
use XDep\AiBundle\Guard\Period;
use XDep\AiBundle\Tests\Support\GatewayFactory;
use XDep\AiBundle\Tests\Support\MemoryLogger;
use XDep\AiBundle\Tests\Support\Sse;
use XDep\AiBundle\Turn\Subject;
use XDep\AiBundle\Turn\TurnResult;
use XDep\AiBundle\Turn\TurnRunner;

/**
 * Допуск вызова: резерв, пороги бюджета, лимиты человека.
 *
 * Числа теста. Вызов провайдера стоит 0,01 ₽ ({@see Sse}). Под вызов откладывается 300 токенов ответа
 * по 100 и знаки запроса по 10 миллионных рубля — чуть больше 0,03 ₽.
 */
final class AdmissionTest extends TestCase
{
    private GatewayFactory $f;
    private AiTunnelGateway $gateway;
    private MemoryLogger $log;
    private int $sent = 0;
    /** @var list<BudgetAlert> */
    private array $alerts = [];

    protected function setUp(): void
    {
        $this->f = new GatewayFactory(logger: $this->log = new MemoryLogger());
        $this->gateway = $this->f->gateway(new MockHttpClient(function (): MockResponse {
            ++$this->sent;

            return new MockResponse(Sse::of('Ответ.'), ['http_code' => 200, 'response_headers' => ['content-type' => 'text/event-stream', 'x-request-id' => 'chat-'.$this->sent]]);
        }));
        $this->f->events->addListener(BudgetAlert::class, function (BudgetAlert $alert): void {
            $this->alerts[] = $alert;
        });
    }

    /**
     * После любого сценария дневные итоги совпадают с тем, что получается пересчётом по журналу.
     */
    protected function assertPostConditions(): void
    {
        $days = fn (): array => $this->f->db->fetchAllAssociative('SELECT day, skill, caller, micro_rub FROM xdep_ai_day WHERE micro_rub <> 0 ORDER BY day, skill, caller');
        $kept = $days();
        $this->f->journal->rebuildDays($this->f->clock->now()->modify('-40 days'));

        self::assertEquals($days(), $kept, 'Дневные итоги разошлись с журналом');
    }

    public function testEvalLimitCountsPreviousSpendAndPendingCallsOnlyForItsCampaign(): void
    {
        $this->f->admission->withEvalBudget('qa', 60000, function (): void {
            $pending = $this->f->admission->admit($this->request(subject: 'qa', caller: Call::EVAL), 1, 30000, new Limits());
            $this->f->journal->close($pending, CallRecord::OK, 1, new Usage(costRub: '0.01'));
            $this->f->admission->admit($this->request(subject: 'qa', caller: Call::EVAL), 1, 30000, new Limits());
            self::assertSame(40000, $this->f->journal->evalExposure('qa'));
            try {
                $this->f->admission->admit($this->request(subject: 'qa', caller: Call::EVAL), 1, 20001, new Limits());
                self::fail('Новый вызов превысил бы бюджет кампании.');
            } catch (CallRefused $refused) {
                self::assertSame('budget_eval', $refused->reason);
            }
            self::assertTrue($this->f->journal->evalBudgetHit('qa'));
            self::assertFalse($this->f->journal->evalBudgetHit('другой'));
        });
    }

    public function testCallsCarryTheirReserveAndClosedCallOccupiesItsCost(): void
    {
        $this->gateway->complete($this->request());

        $row = $this->f->rows()[0];
        self::assertSame('ok', $row['outcome']);
        self::assertGreaterThan(30_000, (int) $row['reserved_micro_rub'], 'Отложен весь потолок ответа и весь запрос');
        self::assertLessThan(32_000, (int) $row['reserved_micro_rub']);
        self::assertSame(10_000, (int) $row['cost_micro_rub']);
        self::assertSame(['all' => 10_000, 'skill' => 10_000, 'guests' => 0], $this->f->journal->occupied($this->f->clock->now(), 'consultant')[Period::DAY], 'Закрытый вызов занимает в бюджете свою стоимость, а не резерв');
    }

    public function testWithoutBudgetTheCallIsRefusedBeforeProviderAndJournaled(): void
    {
        $f = new GatewayFactory(logger: $this->log, withBudget: false);
        $gateway = $f->gateway(new MockHttpClient(function (): MockResponse {
            ++$this->sent;

            return new MockResponse(Sse::of('Ответ.'), ['http_code' => 200, 'response_headers' => ['content-type' => 'text/event-stream']]);
        }));
        try {
            $gateway->complete($this->request());
            self::fail('Бюджет не задан: бюджет закрыт по умолчанию.');
        } catch (CallRefused $refused) {
            self::assertSame(CallRefused::BUDGET_NOT_SET, $refused->reason);
            self::assertSame('budget_not_set', $refused->reason);
            self::assertTrue($refused->byBudget());
        }
        self::assertSame(0, $this->sent, 'К провайдеру вызов не ходил');
        $row = $f->rows()[0];
        self::assertSame(['refused', 'budget_not_set', 0], [$row['outcome'], $row['reason'], (int) $row['cost_micro_rub']]);

        // Человек получает заготовленный текст навыка, как при остановке бюджета.
        $runner = new TurnRunner($f->skills, $f->settings, $gateway, journal: $f->journal, clock: $f->clock);
        $turn = $runner->run('consultant', [], 'Здравствуйте', Subject::guest('guest-a'));
        self::assertSame([TurnResult::REFUSED, 'budget_not_set', 'Сейчас я не могу ответить.'], [$turn->status, $turn->reason, $turn->text]);
        self::assertSame(0, $this->sent);
    }

    public function testDatabaseFailureDuringAdmissionGivesFallbackNotException(): void
    {
        // Принцип 10: сбой допуска кончается заготовленным текстом и записью в лог без текста исключения, а не исключением в проект.
        $this->f->db->executeStatement('ALTER TABLE xdep_ai_budget RENAME TO xdep_ai_budget_gone');
        $runner = new TurnRunner($this->f->skills, $this->f->settings, $this->gateway, journal: $this->f->journal, clock: $this->f->clock);

        $turn = $runner->run('consultant', [], 'Здравствуйте', Subject::guest('guest-a'));

        self::assertSame([TurnResult::REFUSED, CallRefused::ADMISSION_UNAVAILABLE, 'Сейчас я не могу ответить.'], [$turn->status, $turn->reason, $turn->text]);
        self::assertSame(0, $this->sent, 'Без проверки лимитов вызов не делается');
        $logged = array_filter($this->log->records, static fn (array $r): bool => str_contains($r['line'], 'Допуск вызова не выполнен'));
        self::assertNotEmpty($logged);
        self::assertStringNotContainsString('xdep_ai_budget', $this->log->dump(), 'Текст исключения (имя таблицы) в лог не попадает');
        $this->f->db->executeStatement('ALTER TABLE xdep_ai_budget_gone RENAME TO xdep_ai_budget');
    }

    public function testBudgetWithoutAnyPeriodLimitIsStillNotSet(): void
    {
        // Пустая форма и один только предел гостей — предела на день, неделю или месяц нет.
        $this->f->budgets->save([], null, 80, [], 'тест', 'tester');
        self::assertSame('budget_not_set', $this->refusalOf($this->request()));
        $this->f->budgets->save([], '5', 80, [], 'тест', 'tester');
        self::assertSame('budget_not_set', $this->refusalOf($this->request(caller: Call::GUEST, subject: 'guest-a')));
        self::assertSame(0, $this->sent);

        $this->f->budgets->save([Period::MONTH => '100'], null, 80, [], 'тест', 'tester');
        self::assertNull($this->refusalOf($this->request()), 'Хватает одного предела');
    }

    public function testEvalCampaignKeepsItsOwnCeilingWithoutBudget(): void
    {
        $f = new GatewayFactory(withBudget: false);
        $f->admission->withEvalBudget('qa', 100_000, static function () use ($f): void {
            $call = new ChatRequest('consultant', 'test-model', [['role' => 'user', 'content' => 'Привет']], 300, 'eval-turn', subject: 'qa', caller: Call::EVAL);
            self::assertIsInt($f->admission->admit($call, 1, 30_000, new Limits()), 'Кампания не нуждается в общем бюджете');
        });
        // Живой вызов при этом по-прежнему не идёт.
        try {
            $f->admission->admit(new ChatRequest('consultant', 'test-model', [], 300, 'live-turn', subject: 'c', caller: Call::PERSON), 1, 30_000, new Limits());
            self::fail('Без бюджета живой вызов не допускается.');
        } catch (CallRefused $refused) {
            self::assertSame('budget_not_set', $refused->reason);
        }
    }

    public function testInitialBudgetFromConfigurationAppliesOnlyUntilOneIsSaved(): void
    {
        $f = new GatewayFactory(withBudget: false);
        $store = new BudgetStore($f->db, $f->changes, $f->clock, ['day_rub' => 0.05, 'week_rub' => null, 'month_rub' => 100]);
        $admission = new Admission($f->db, $f->journal, $store, $f->changes, $f->clock);
        $call = $this->request();

        self::assertSame(50_000, $store->current()?->limit(Period::DAY), 'Страница видит начальный бюджет до первого вызова');
        self::assertSame(0, (int) $f->db->fetchOne('SELECT COUNT(*) FROM xdep_ai_budget'), 'Читать — не писать');

        self::assertIsInt($admission->admit($call, 1, 30_000, new Limits()), 'Начальный бюджет открывает вызовы');
        self::assertSame([['day_micro_rub' => 50_000, 'week_micro_rub' => null, 'month_micro_rub' => 100_000_000, 'updated_by' => 'конфигурация']],
            $f->db->fetchAllAssociative('SELECT day_micro_rub, week_micro_rub, month_micro_rub, updated_by FROM xdep_ai_budget'), 'Записан один раз');
        try {
            $admission->admit($this->request(), 1, 30_000, new Limits());
            self::fail('Начальный бюджет — настоящий предел: 0,06 ₽ в 0,05 не помещаются.');
        } catch (CallRefused $refused) {
            self::assertSame('budget_day', $refused->reason);
        }

        // Сохранённое на странице имеет приоритет, в том числе пустое: конфигурация второй раз не применяется.
        $store->save([Period::DAY => 1], null, 80, [], 'тест', 'tester');
        self::assertSame(1_000_000, $store->current()?->limit(Period::DAY));
        self::assertNull($store->current()->limit(Period::MONTH));
        self::assertIsInt($admission->admit($this->request(), 1, 30_000, new Limits()));
        $store->save([], null, 80, [], 'закрыли', 'tester');
        $store->lock();
        self::assertFalse($store->current()?->isSet(), 'Пустой сохранённый бюджет не заменяется конфигурацией');
        try {
            $admission->admit($this->request(), 1, 30_000, new Limits());
            self::fail('Бюджет закрыт.');
        } catch (CallRefused $refused) {
            self::assertSame('budget_not_set', $refused->reason);
        }
    }

    public function testInitialBudgetFromConfigurationIsChecked(): void
    {
        self::assertSame([Period::DAY => 1_500_000, Period::WEEK => null, Period::MONTH => 9_000_000], BudgetStore::checkedInitial(['day_rub' => 1.5, 'month_rub' => 9]));
        $this->expectException(\InvalidArgumentException::class);
        BudgetStore::checkedInitial(['day_rub' => 10, 'week_rub' => 5]);
    }

    public function testCallThatDoesNotFitIsRefusedBeforeProviderAndAnnouncedOnce(): void
    {
        $this->f->budgets->save([Period::DAY => '0,05'], null, 80, [], 'тест', 'tester');

        $this->gateway->complete($this->request());
        self::assertSame([], $this->alerts, 'Первый вызов: занято 0,03 из 0,05 — ниже порога предупреждения');

        $this->gateway->complete($this->request());
        self::assertCount(1, $this->alerts, 'Второй вызов: 0,01 потрачено и 0,03 отложено — это 80 % предела');
        self::assertSame([BudgetAlert::WARN, Period::DAY, BudgetAlert::ALL, 50_000], [$this->alerts[0]->kind, $this->alerts[0]->period, $this->alerts[0]->scope, $this->alerts[0]->limitMicroRub]);

        try {
            $this->gateway->complete($this->request());
            self::fail('Третий вызов: 0,02 потрачено и 0,03 отложено — в 0,05 не помещается.');
        } catch (CallRefused $refused) {
            self::assertSame('budget_day', $refused->reason);
            self::assertTrue($refused->byBudget());
            self::assertSame('2026-11-17 00:00', $refused->until?->format('Y-m-d H:i'), 'Отказ действует до начала следующего дня');
        }
        self::assertSame(2, $this->sent, 'К провайдеру отклонённый вызов не ходил');
        self::assertSame(['ok', 'ok', 'refused'], array_column($this->f->rows(), 'outcome'));
        self::assertSame('budget_day', $this->f->rows()[2]['reason']);
        self::assertSame([BudgetAlert::WARN, BudgetAlert::STOP], array_map(static fn (BudgetAlert $a): string => $a->kind, $this->alerts));
        self::assertSame(20_000, $this->alerts[1]->spentMicroRub);

        try {
            $this->gateway->complete($this->request());
            self::fail('Четвёртый вызов тоже не помещается.');
        } catch (CallRefused) {
        }
        self::assertCount(2, $this->alerts, 'О пороге сообщается один раз за период');

        $changes = $this->f->db->fetchFirstColumn("SELECT reason FROM xdep_ai_change WHERE scope = 'budget' AND action = 'off'");
        self::assertCount(1, $changes, 'Остановка записана в журнал изменений один раз');
        self::assertStringContainsString('общий бюджет, день: 0,02 из 0,05 ₽', $changes[0]);
    }

    public function testNextPeriodAndRaisedLimitLetCallsThroughAgain(): void
    {
        $this->f->budgets->save([Period::DAY => '0,03'], null, 80, [], 'тест', 'tester');
        self::assertSame('budget_day', $this->refusalOf($this->request()), 'Резерв больше предела');

        $this->f->budgets->save([Period::DAY => '0,05'], null, 80, [], 'подняли предел', 'tester');
        $this->gateway->complete($this->request());
        self::assertSame([], $this->f->budgets->current()?->marks, 'Сохранение бюджета сбрасывает отметки о порогах');

        $this->gateway->complete($this->request());
        self::assertSame('budget_day', $this->refusalOf($this->request()));

        $this->f->clock->modify('+1 day');
        $this->gateway->complete($this->request());
        self::assertSame(3, $this->sent, 'С началом нового дня расход считается заново');
    }

    public function testCallInFlightHoldsItsReserveUntilCostIsKnown(): void
    {
        $day = fn (): int => $this->f->journal->occupied($this->f->clock->now())[Period::DAY]['all'];
        $first = $this->f->journal->open($this->request(), 1, 30_600);
        self::assertSame(30_600, $day(), 'Идущий вызов занимает весь свой резерв');

        // Вызов остановлен: провайдер стоимость не сообщил, она придёт сверкой.
        $this->f->journal->close($first, CallRecord::CANCELLED, 900, new Usage(), costPending: true);
        self::assertSame(30_600, $day(), 'Пока стоимость неизвестна, резерв не отпущен');

        $this->f->journal->settle($first, 4_000, [], 'provider-x');
        self::assertSame(4_000, $day(), 'Стоимость пришла — резерв заменён ею');
    }

    public function testAbandonedCallHoldsReserveUntilReconciled(): void
    {
        $day = fn (): int => $this->f->journal->occupied($this->f->clock->now())[Period::DAY]['all'];
        // Процесс умер посреди вызова: строка осталась открытой.
        $first = $this->f->journal->open($this->request(), 1, 30_600);
        $this->f->clock->modify('+20 minutes');
        self::assertSame(30_600, $day(), 'Брошенный вызов держит резерв: провайдер мог его исполнить');

        // Сверка нашла его у провайдера и закрыла строку.
        $this->f->journal->settle($first, 2_000, [], 'provider-x', 'chat-found');
        self::assertSame(30_600, $day(), 'Пока строка открыта, считается резерв');
        $this->f->journal->closeAbandoned($first);
        $this->f->journal->closeAbandoned($first);
        self::assertSame(2_000, $day(), 'Повторное закрытие итог второй раз не правит');
    }

    /**
     * Остановка — защёлка. Резерв идущего вызова в разы больше его цены, и когда он вернётся, место в бюджете
     * появится снова. ИИ при этом не включается сам: на странице и в оповещении сказано «остановлено до конца периода».
     */
    public function testStopHoldsUntilPeriodEndsEvenWhenReservesComeBack(): void
    {
        $this->f->budgets->save([Period::DAY => '0,05'], null, 80, [], 'тест', 'tester');
        $first = $this->f->journal->open($this->request(), 1, 30_600);
        self::assertSame('budget_day', $this->refusalOf($this->request(subject: 'client-2')));

        $this->f->journal->close($first, CallRecord::OK, 900, new Usage(costRub: '0.004'));
        self::assertSame(4_000, $this->f->journal->occupied($this->f->clock->now())[Period::DAY]['all'], 'Место в бюджете есть');
        self::assertSame('budget_day', $this->refusalOf($this->request(subject: 'client-3')), 'Но остановленное остаётся остановленным');
        self::assertSame(0, $this->sent);
        self::assertCount(1, array_filter($this->alerts, static fn (BudgetAlert $a): bool => BudgetAlert::STOP === $a->kind), 'Об остановке сообщено один раз');

        // Тот, кто отвечает за бюджет, сохранил его заново — вызовы пошли.
        $this->f->budgets->save([Period::DAY => '0,05'], null, 80, [], 'снова включаем', 'tester');
        $this->gateway->complete($this->request(subject: 'client-3'));
        self::assertSame(1, $this->sent);
    }

    public function testDayTotalsBelongToTheDayTheCallStarted(): void
    {
        $this->f->clock->modify('2026-11-15 23:59:58');
        $late = $this->f->journal->open($this->request(), 1, 30_600);
        $this->f->clock->modify('2026-11-16 00:00:03');
        $this->f->journal->close($late, CallRecord::OK, 5000, new Usage(costRub: '0.01'));
        $this->gateway->complete($this->request(skill: 'grounded', subject: 'guest-a', caller: Call::GUEST));

        $now = $this->f->clock->now();
        self::assertSame(['all' => 10_000, 'skill' => 10_000, 'guests' => 10_000], $this->f->journal->occupied($now, 'grounded')[Period::DAY], 'Сегодня — только сегодняшний вызов');
        self::assertSame(10_000, $this->f->journal->occupied($now, 'consultant')[Period::MONTH]['skill'], 'Вчерашний вызов остался во вчерашнем дне и входит в месяц');
        self::assertSame(20_000, $this->f->journal->occupied($now)[Period::MONTH]['all']);
        self::assertSame(10_000, $this->f->journal->occupied($now)[Period::WEEK]['all'], '16 ноября 2026 — понедельник: неделя началась сегодня');
    }

    public function testRequestThatProviderNeverSawReleasesItsReserve(): void
    {
        $this->f->budgets->save([Period::DAY => '0,05'], null, 80, [], 'тест', 'tester');
        $first = $this->f->journal->open($this->request(), 1, 30_600);
        $this->f->journal->close($first, CallRecord::FAILED, 100, new Usage(), reason: 'timeout', costPending: true);
        $this->f->journal->settleAsUnseen($first);

        $this->gateway->complete($this->request());

        self::assertSame(1, $this->sent);
    }

    public function testSkillSpendsOnlyItsShare(): void
    {
        $this->f->budgets->save([Period::DAY => '0,10', Period::MONTH => 1], null, 80, ['consultant' => 40], 'тест', 'tester');

        $this->gateway->complete($this->request());
        self::assertSame('budget_skill_day', $this->refusalOf($this->request()), 'Доля навыка — 0,04: второй вызов в неё не помещается');

        $this->gateway->complete($this->request(skill: 'grounded'));
        self::assertSame(2, $this->sent, 'У навыка без доли своего предела нет: он тратит общий бюджет');
        self::assertSame(['stop:day:skill:consultant'], array_keys($this->f->budgets->current()?->marks ?? []));
    }

    public function testAllGuestsTogetherHaveTheirOwnDayLimit(): void
    {
        $this->f->budgets->save([Period::DAY => 1], '0,04', 80, [], 'тест', 'tester');

        $this->gateway->complete($this->request(subject: 'guest-a', caller: Call::GUEST));
        self::assertSame('budget_guests', $this->refusalOf($this->request(subject: 'guest-b', caller: Call::GUEST)), 'Другой гость упирается в тот же общий предел');

        $this->gateway->complete($this->request(subject: 'client-1'));
        self::assertSame(2, $this->sent, 'Клиента предел гостей не касается');
    }

    public function testBudgetSettingsAreChecked(): void
    {
        $save = fn (array $limits, mixed $guests = null, mixed $warn = 80, array $shares = [], string $reason = 'тест'): string => (function () use ($limits, $guests, $warn, $shares, $reason): string {
            try {
                $this->f->budgets->save($limits, $guests, $warn, $shares, $reason, 'tester');

                return '';
            } catch (\InvalidArgumentException $e) {
                return $e->getMessage();
            }
        })();

        self::assertStringContainsString('зачем', $save([Period::DAY => 10], reason: ' '));
        self::assertStringContainsString('не может быть больше', $save([Period::DAY => 100, Period::MONTH => 50]));
        self::assertStringContainsString('Предел гостей', $save([Period::DAY => 10], 20));
        self::assertStringContainsString('сумма в рублях', $save([Period::WEEK => '-5']));
        self::assertStringContainsString('0,000001 ₽', $save([Period::WEEK => '0,0000004']));
        self::assertStringContainsString('от 1 до 99', $save([Period::DAY => 10], null, 100));
        self::assertStringContainsString('от 1 до 100', $save([Period::DAY => 10], null, 80, ['consultant' => 150]));
        self::assertSame(1_000_000_000, $this->f->budgets->current()?->limit(Period::DAY), 'Ошибочные значения не сохранены: остался прежний бюджет');

        self::assertSame('', $save([Period::DAY => '1 500,50', Period::WEEK => '', Period::MONTH => 20000], '100', 70, ['consultant' => '60', 'grounded' => '']));
        $saved = $this->f->budgets->current();
        self::assertSame([Period::DAY => 1_500_500_000, Period::WEEK => null, Period::MONTH => 20_000_000_000], $saved?->limits);
        self::assertSame(100_000_000, $saved->guestsDay);
        self::assertSame(['consultant' => 60], $saved->shares);
        self::assertSame(900_300_000, $saved->skillLimit(Period::DAY, 'consultant'));
        self::assertNull($saved->skillLimit(Period::WEEK, 'consultant'));
    }

    public function testPersonIsLimitedByTurnsPerHourWhateverTheDialog(): void
    {
        $this->limits(['guest_turns_hour' => 2]);

        $this->gateway->complete($this->request(subject: 'guest-a', caller: Call::GUEST, turn: 'turn-1'));
        // Второй вызов того же хода — не новый ход.
        $this->gateway->complete($this->request(subject: 'guest-a', caller: Call::GUEST, turn: 'turn-1'));
        $this->f->clock->modify('+10 minutes');
        $this->gateway->complete($this->request(subject: 'guest-a', caller: Call::GUEST, turn: 'turn-2'));

        try {
            $this->gateway->complete($this->request(subject: 'guest-a', caller: Call::GUEST, turn: 'turn-3'));
            self::fail('Третий ход за час.');
        } catch (CallRefused $refused) {
            self::assertSame(CallRefused::LIMIT_HOUR, $refused->reason);
            self::assertSame('13:00', $refused->until?->format('H:i'), 'Через час после самого раннего из сосчитанных ходов');
        }
        self::assertSame('limit_hour', $this->f->rows()[3]['reason'], 'Отказ записан в журнал');

        $this->gateway->complete($this->request(subject: 'guest-b', caller: Call::GUEST, turn: 'turn-4'));
        $this->gateway->complete($this->request(subject: 'guest-a', caller: Call::GUEST, skill: 'grounded', turn: 'turn-5'));
        self::assertSame(5, $this->sent, 'Другой человек и другой навык считаются отдельно');

        $this->f->clock->modify('+51 minutes');
        $this->gateway->complete($this->request(subject: 'guest-a', caller: Call::GUEST, turn: 'turn-6'));
        self::assertSame(6, $this->sent, 'Час прошёл — можно писать снова');
    }

    public function testHourlyRetryWaitsForEnoughTurnsToExpireAfterLoweringTheLimit(): void
    {
        $this->gateway->complete($this->request(turn: 'first'));
        $this->f->clock->modify('+10 minutes');
        $this->gateway->complete($this->request(turn: 'second'));
        $this->f->clock->modify('+2 minutes 15 seconds');
        $this->gateway->complete($this->request(turn: 'second'));
        $this->f->clock->modify('+7 minutes 45 seconds');
        $this->gateway->complete($this->request(turn: 'third'));
        $this->limits(['person_turns_hour' => 2, 'person_turns_day' => 3]);

        $this->f->clock->modify('+10 minutes');
        try {
            $this->gateway->complete($this->request(turn: 'next'));
            self::fail('Часовой предел должен сработать после снижения.');
        } catch (CallRefused $refused) {
            self::assertSame(CallRefused::LIMIT_HOUR, $refused->reason);
            self::assertSame('13:12:15', $refused->until?->format('H:i:s'), 'Должны выйти первый ход и последняя попытка второго хода.');
        }

        $runner = new TurnRunner($this->f->skills, $this->f->settings, $this->gateway, journal: $this->f->journal, clock: $this->f->clock);
        $reply = $runner->run('consultant', [], 'Можно уже написать?', Subject::person('client', 'client-1'));
        self::assertSame(CallRefused::LIMIT_HOUR, $reply->reason);
        self::assertStringContainsString('после 13:13', $reply->text);

        $this->f->clock->modify('+43 minutes');
        self::assertSame(CallRefused::LIMIT_DAY, $this->refusalOf($this->request(turn: 'next')));
        $this->f->clock->modify('+1 day');
        self::assertNull($this->refusalOf($this->request(turn: 'next')));
        self::assertSame(5, $this->sent);
    }

    public function testDayLimitsCountTurnsAndRoubles(): void
    {
        $this->limits(['person_turns_day' => 2, 'guest_rub_day' => 0.035]);

        $this->gateway->complete($this->request(subject: 'client-1', turn: 'turn-1'));
        $this->gateway->complete($this->request(subject: 'client-1', turn: 'turn-2'));
        try {
            $this->gateway->complete($this->request(subject: 'client-1', turn: 'turn-3'));
            self::fail('Третий ход клиента за день.');
        } catch (CallRefused $refused) {
            self::assertSame(CallRefused::LIMIT_DAY, $refused->reason);
            self::assertSame('2026-11-17 00:00', $refused->until?->format('Y-m-d H:i'));
        }

        $this->gateway->complete($this->request(subject: 'guest-a', caller: Call::GUEST, turn: 'turn-4'));
        self::assertSame(CallRefused::LIMIT_SPEND, $this->refusalOf($this->request(subject: 'guest-a', caller: Call::GUEST, turn: 'turn-5')), 'После первого вызова новый резерв уже не помещается');

        // Прогон эталонного набора идёт в своей кампании под её меткой и в лимит человека не попадает.
        $this->f->admission->withEvalBudget('client-1', 1_000_000, function (): void {
            $this->gateway->complete($this->request(subject: 'client-1', caller: Call::EVAL, turn: 'turn-6'));
        });
        self::assertSame(4, $this->sent);
    }

    public function testDailySpendLimitIncludesNewReserveAndOtherCallsOfCurrentTurn(): void
    {
        $previous = $this->request(turn: 'previous-turn');
        $current = $this->request(turn: 'current-turn');
        $limits = new Limits(personRubDay: 0.10);
        $completed = $this->f->admission->admit($previous, 1, 90_000, $limits);
        $this->f->journal->close($completed, CallRecord::OK, 1, new Usage(costRub: '0.09'));

        try {
            $this->f->admission->admit($current, 1, 80_000, $limits);
            self::fail('Резерв очередного вызова превышает остаток дня.');
        } catch (CallRefused $refused) {
            self::assertSame(CallRefused::LIMIT_SPEND, $refused->reason);
            self::assertSame('2026-11-17 00:00', $refused->until?->format('Y-m-d H:i'));
        }

        $exact = $this->f->admission->admit($current, 2, 10_000, $limits);
        $this->f->journal->close($exact, CallRecord::OK, 1, new Usage(), costPending: true);
        try {
            $this->f->admission->admit($current, 3, 1, $limits);
            self::fail('Резерв предыдущего вызова этого хода занимает остаток дня.');
        } catch (CallRefused $refused) {
            self::assertSame(CallRefused::LIMIT_SPEND, $refused->reason);
        }

        $this->f->journal->settle($exact, 5_000, [], null);
        self::assertIsInt($this->f->admission->admit($current, 4, 5_000, $limits));
    }

    public function testEvalCallsOutsideACampaignOrUnderAForeignLabelAreRefused(): void
    {
        $this->limits(['person_turns_day' => 1]);
        $this->gateway->complete($this->request(subject: 'client-1', turn: 'turn-1'));

        // Вызов с признаком прогона из живого потока обошёл бы личные лимиты: без кампании его не допускают.
        self::assertSame(CallRefused::EVAL_OUTSIDE_RUN, $this->refusalOf($this->request(subject: 'client-1', caller: Call::EVAL, turn: 'turn-2')));
        $this->f->admission->withEvalBudget('qa', 1_000_000, function (): void {
            self::assertSame(CallRefused::EVAL_OUTSIDE_RUN, $this->refusalOf($this->request(subject: 'client-1', caller: Call::EVAL, turn: 'turn-3')), 'Чужая метка внутри кампании');
            self::assertNull($this->refusalOf($this->request(subject: 'qa', caller: Call::EVAL, turn: 'turn-4')));
        });
        self::assertSame(2, $this->sent, 'К провайдеру дошли обычный ход и ход кампании');
        self::assertSame('eval_outside_run', $this->f->rows()[1]['reason'], 'Отказ записан в журнал');
    }

    public function testDefaultTurnCapsAreNonZeroAndGuestIsStricter(): void
    {
        $limits = new Limits();
        self::assertSame([2_000_000, 1_000_000], [$limits->microRubTurn(Call::PERSON), $limits->microRubTurn(Call::GUEST)]);
        self::assertSame(0, Limits::fromArray(['person_rub_turn' => '0'])->microRubTurn(Call::PERSON), 'Ноль — без ограничения');
        self::assertSame(0.25, Limits::fromArray(['guest_rub_turn' => '0,25'])->guestRubTurn);
    }

    public function testCallThatWouldPushTurnOverItsRubleCapIsRefusedAndJournaled(): void
    {
        // Вызов занимает чуть больше 0,03 ₽ резерва, стоит 0,01 ₽. Третий вызов хода: 0,02 уже потрачено, и резерв не помещается в 0,05.
        $this->limits(['person_rub_turn' => 0.05]);

        self::assertNull($this->refusalOf($this->request(turn: 'one-turn')));
        self::assertNull($this->refusalOf($this->request(turn: 'one-turn')));
        try {
            $this->gateway->complete($this->request(turn: 'one-turn'));
            self::fail('Ход вышел бы за предел рублей.');
        } catch (CallRefused $refused) {
            self::assertSame(CallRefused::LIMIT_TURN, $refused->reason);
            self::assertFalse($refused->byBudget());
        }
        self::assertSame(2, $this->sent, 'К провайдеру отказанный вызов не ходил');
        $rows = $this->f->rows();
        self::assertSame(['ok', 'ok', 'refused'], array_column($rows, 'outcome'));
        self::assertSame('limit_turn', $rows[2]['reason'], 'Отказ записан в журнал с причиной');

        // Предел у каждого хода свой.
        self::assertNull($this->refusalOf($this->request(turn: 'next-turn')));
        // Гость в своём пределе: предел считается по тому, кто пишет.
        $this->limits(['guest_rub_turn' => 0.02]);
        self::assertSame(CallRefused::LIMIT_TURN, $this->refusalOf($this->request(subject: 'guest-a', caller: Call::GUEST, turn: 'guest-turn')), 'Резерв одного вызова уже больше 0,02');
    }

    public function testBudgetThresholdsAreLoggedByTheModuleOncePerEvent(): void
    {
        $this->f->budgets->save([Period::DAY => '0,05'], null, 80, [], 'тест', 'tester');

        $this->gateway->complete($this->request(subject: 'client-secret-1'));
        self::assertSame([], $this->log->records, 'Ниже порога лога нет');
        $this->gateway->complete($this->request(subject: 'client-secret-1'));
        self::assertSame('warning', $this->log->records[0]['level'], 'Порог предупреждения');
        self::assertStringContainsString('общий бюджет, день', $this->log->records[0]['line']);

        self::assertSame('budget_day', $this->refusalOf($this->request(subject: 'client-secret-1')));
        self::assertSame(['warning', 'critical'], array_column($this->log->records, 'level'), 'Остановка — critical');
        self::assertStringContainsString('Вызовы остановлены', $this->log->records[1]['line']);

        // Остановка держится, но об ней уже сообщено: новых записей нет.
        self::assertSame('budget_day', $this->refusalOf($this->request(subject: 'client-secret-1')));
        self::assertCount(2, $this->log->records);
        self::assertStringNotContainsString('client-secret-1', $this->log->dump(), 'Персональных меток в логе нет');
    }

    public function testTurnTellsPersonWhenToComeBack(): void
    {
        $this->limits(['guest_turns_hour' => 1, 'person_turns_day' => 1]);
        $runner = new TurnRunner($this->f->skills, $this->f->settings, $this->gateway, journal: $this->f->journal, clock: $this->f->clock);

        self::assertSame(TurnResult::ANSWERED, $runner->run('consultant', [], 'Здравствуйте', Subject::guest('guest-a'))->status);
        $hour = $runner->run('consultant', [], 'И ещё вопрос', Subject::guest('guest-a'));
        self::assertSame([TurnResult::REFUSED, CallRefused::LIMIT_HOUR], [$hour->status, $hour->reason]);
        self::assertSame('Вы пишете очень часто. Я смогу ответить после 13:00.', $hour->text);

        self::assertSame(TurnResult::ANSWERED, $runner->run('consultant', [], 'Здравствуйте', Subject::person('7', 'client-7'))->status);
        $day = $runner->run('consultant', [], 'И ещё вопрос', Subject::person('7', 'client-7'));
        self::assertSame([TurnResult::HANDOFF, CallRefused::LIMIT_DAY], [$day->status, $day->reason], 'Клиента, исчерпавшего дневной лимит, не оставляют без ответа');
        self::assertStringContainsString('передаю ваш вопрос специалисту', $day->text);
        self::assertSame(2, $this->sent);
    }

    public function testTooLongMessageAndTooLongDialogDoNotReachModel(): void
    {
        $this->limits(['message_chars' => 20, 'dialog_turns' => 2]);
        $runner = new TurnRunner($this->f->skills, $this->f->settings, $this->gateway, journal: $this->f->journal, clock: $this->f->clock);

        $long = $runner->run('consultant', [], str_repeat('я', 21), Subject::guest('guest-a'));
        self::assertSame([TurnResult::REFUSED, 'message_too_long'], [$long->status, $long->reason]);
        self::assertStringContainsString('до 20 знаков', $long->text);

        $history = [['role' => 'user', 'content' => 'раз'], ['role' => 'assistant', 'content' => 'ответ'], ['role' => 'user', 'content' => 'два'], ['role' => 'assistant', 'content' => 'ответ']];
        $full = $runner->run('consultant', $history, 'три', Subject::guest('guest-a'));
        self::assertSame([TurnResult::REFUSED, 'dialog_too_long'], [$full->status, $full->reason]);
        self::assertStringContainsString('Начните, пожалуйста, новый', $full->text);

        self::assertSame(0, $this->sent);
        self::assertSame(['message_too_long', 'dialog_too_long'], array_column($this->f->rows(), 'reason'), 'Оба отказа записаны в журнал');
        self::assertSame(['refused', 'refused'], array_column($this->f->rows(), 'outcome'));
    }

    /**
     * @param array<string, int|float> $limits
     */
    private function limits(array $limits): void
    {
        foreach (['consultant', 'grounded'] as $key) {
            $skill = $this->f->skills->get($key);
            $this->f->settings->save($skill, $skill->prompt, $skill->model, $skill->maxTokens, 'тест', 'tester', $limits);
        }
    }

    private function refusalOf(ChatRequest $request): ?string
    {
        try {
            $this->gateway->complete($request);
        } catch (CallRefused $refused) {
            return $refused->reason;
        }

        return null;
    }

    private function request(string $skill = 'consultant', ?string $subject = 'client-1', string $caller = Call::PERSON, ?string $turn = null): ChatRequest
    {
        static $number = 0;

        return new ChatRequest($skill, 'test-model', [['role' => 'user', 'content' => 'Привет']], 300, $turn ?? 'turn-auto-'.++$number, subject: $subject, caller: $caller);
    }
}
