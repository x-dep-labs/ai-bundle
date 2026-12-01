<?php

declare(strict_types=1);

namespace XDep\AiBundle\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use XDep\AiBundle\Command\ReconcileCommand;
use XDep\AiBundle\Gateway\AiTunnelAccount;
use XDep\AiBundle\Gateway\ChatRequest;
use XDep\AiBundle\Gateway\Usage;
use XDep\AiBundle\Journal\CostReconciler;
use XDep\AiBundle\Tests\Support\GatewayFactory;

final class JournalTest extends TestCase
{
    private GatewayFactory $f;

    protected function setUp(): void
    {
        $this->f = new GatewayFactory();
    }

    public function testTotalsCountOnlyCallsThatReachedProvider(): void
    {
        $this->call('consultant', 'model-a', 0.04);
        $this->call('consultant', 'model-a', 0.01);
        $this->call('secondary-example', 'model-b', 0.02);
        $this->f->journal->refused($this->request('consultant', 'model-a'), 1, 'ai_off');
        $since = $this->f->clock->now()->modify('-1 hour');

        self::assertSame(70_000, $this->f->journal->spentMicroRub($since));
        self::assertSame(50_000, $this->f->journal->spentMicroRub($since, 'consultant'));
        self::assertSame(3, $this->f->journal->totals($since)['calls'], 'Отказ вызовом не считается');
        $bySkill = $this->f->journal->totalsBy('skill', $since);
        self::assertSame(['consultant', 'secondary-example'], array_keys($bySkill));
        self::assertSame(20_000, $bySkill['secondary-example']['cost_micro_rub']);
        self::assertSame(['model-a', 'model-b'], array_keys($this->f->journal->totalsBy('model', $since)));
        self::assertSame(0, $this->f->journal->spentMicroRub($this->f->clock->now()->modify('+1 hour')));
    }

    public function testCostOfSeveralTurnsIsSplitByModel(): void
    {
        $this->call('consultant', 'model-a', 0.04, 'turn-1');
        $this->call('consultant', 'model-b', 0.002, 'turn-1');
        $this->call('consultant', 'model-a', 0.01, 'turn-2');
        $this->call('consultant', 'model-a', 0.5, 'other-chat');
        $this->f->journal->refused($this->request('consultant', 'model-a', turn: 'turn-2'), 1, 'ai_off');
        $open = $this->f->journal->open($this->request('consultant', 'model-b', turn: 'turn-2'), 1);

        $cost = $this->f->journal->costByModel(['turn-1', 'turn-2', 'turn-1', 'no-calls']);

        self::assertSame(['model-a', 'model-b'], array_keys($cost));
        self::assertSame(['calls' => 2, 'cost_micro_rub' => 50_000, 'cost_pending' => false], $cost['model-a'], 'Отказ вызовом не считается, чужой ход не входит');
        self::assertSame(['calls' => 2, 'cost_micro_rub' => 2_000, 'cost_pending' => true], $cost['model-b'], 'Незакрытый вызов помечает сумму как уточняемую');
        self::assertSame([], $this->f->journal->costByModel([]));
        self::assertGreaterThan(0, $open);
    }

    public function testMoneyAddsUpWithoutRounding(): void
    {
        for ($i = 0; $i < 30; ++$i) {
            $this->call('consultant', 'model-a', 0.01);
        }

        self::assertSame(300_000, $this->f->journal->spentMicroRub($this->f->clock->now()->modify('-1 hour')));
        self::assertSame(10_000, Usage::fromProvider(['cost_rub' => 0.01])->costMicroRub());
        self::assertSame(0, Usage::fromProvider(['cost_rub' => 'много'])->costMicroRub());
    }

    public function testCostOfStoppedCallIsTakenFromProviderLog(): void
    {
        $row = $this->f->journal->open($this->request('consultant', 'model-a'), 1);
        $this->f->journal->close($row, 'cancelled', 900, new Usage(), requestId: 'chat-abc', costPending: true);
        $asked = [];
        $http = new MockHttpClient(static function (string $method, string $url) use (&$asked): MockResponse {
            $asked[] = $method.' '.$url;

            return new MockResponse((string) json_encode([
                'id' => 'chat-abc', 'cost_rub' => 0.03, 'provider' => 'Wafer',
                'usage' => [
                    'prompt_tokens' => 500,
                    'completion_tokens' => 40,
                    'prompt_tokens_details' => ['cached_tokens' => 13],
                    'cached_tokens' => 15,
                    'completion_tokens_details' => ['reasoning_tokens' => 7],
                ],
            ]));
        });
        $reconciler = $this->reconciler($http);

        self::assertSame(['settled' => 1, 'left' => 0, 'unseen' => 0], $reconciler->run());

        self::assertSame(['GET https://provider.test/v1/aitunnel/requests/chat-abc'], $asked);
        $stored = $this->f->rows()[0];
        self::assertSame(30_000, (int) $stored['cost_micro_rub']);
        self::assertSame(0, (int) $stored['cost_pending']);
        self::assertSame('Wafer', $stored['provider']);
        self::assertSame(40, (int) $stored['completion_tokens']);
        self::assertSame(13, (int) $stored['cached_tokens']);
        self::assertSame(7, (int) $stored['reasoning_tokens']);
        self::assertSame(['settled' => 0, 'left' => 0, 'unseen' => 0], $reconciler->run(), 'Второй раз дописывать нечего');
    }

    public function testScheduledReconciliationMovesPastUnavailableCalls(): void
    {
        $reserve = 30_000;
        $ready = CostReconciler::BATCH_SIZE + 1;
        for ($i = 1; $i <= $ready; ++$i) {
            $id = $this->f->journal->open($this->request('consultant', 'model-a'), 1, $reserve);
            $this->f->journal->close($id, 'ok', 500, new Usage(), requestId: 'chat-'.$i, costPending: true);
        }
        $asked = [];
        $http = new MockHttpClient(static function (string $method, string $url) use (&$asked, $ready): MockResponse {
            $requestId = basename($url);
            $asked[] = $requestId;

            return 'chat-'.$ready === $requestId
                ? new MockResponse('{"cost_rub":0.01}')
                : new MockResponse('{}', ['http_code' => 404]);
        });
        $command = fn (): CommandTester => new CommandTester(new ReconcileCommand($this->reconciler($http), $this->f->journal, $this->f->clock));

        $first = $command();
        $first->execute([]);
        $first->assertCommandIsSuccessful();
        self::assertCount(CostReconciler::BATCH_SIZE, $asked);
        self::assertSame($ready, $this->f->journal->awaitingCostCount());

        $second = $command();
        $second->execute([]);
        $second->assertCommandIsSuccessful();
        self::assertCount(2 * CostReconciler::BATCH_SIZE, $asked);
        self::assertSame('chat-'.$ready, $asked[CostReconciler::BATCH_SIZE]);
        self::assertSame('chat-1', $asked[CostReconciler::BATCH_SIZE + 1]);
        self::assertSame(CostReconciler::BATCH_SIZE, $this->f->journal->awaitingCostCount());
        self::assertSame(10_000, $this->f->journal->spentMicroRub($this->f->clock->now()->modify('-1 hour')));
        self::assertSame(CostReconciler::BATCH_SIZE * $reserve, $this->f->journal->occupied($this->f->clock->now(), withReserve: true)['day']['reserved']);
    }

    public function testCallCutBeforeFirstWordIsFoundBySubjectAndTime(): void
    {
        // Вызов оборван до первого слова: номера запроса нет, но провайдер его принял и посчитал.
        $cut = $this->f->journal->open($this->request('consultant', 'model-a', 'client-1'), 1);
        $this->f->journal->close($cut, 'cancelled', 400, new Usage(70, 40, 12, 8), costPending: true);
        // Обычный вызов того же человека секундой позже: у него номер есть.
        $this->f->clock->sleep(1);
        $next = $this->f->journal->open($this->request('consultant', 'model-a', 'client-1'), 1);
        $this->f->journal->close($next, 'ok', 800, Usage::fromProvider(['cost_rub' => 0.02]), requestId: 'chat-known');

        $asked = [];
        $http = new MockHttpClient(static function (string $method, string $url) use (&$asked): MockResponse {
            $asked[] = $method.' '.$url;

            return new MockResponse((string) json_encode(['next_cursor' => null, 'data' => [
                ['id' => 'chat-known', 'user' => 'client-1', 'model' => 'model-a', 'created_at' => '2026-11-16T12:00:01.300Z', 'cost_rub' => 0.02, 'usage' => ['prompt_tokens' => 90]],
                ['id' => 'chat-alien', 'user' => 'client-10', 'model' => 'model-a', 'created_at' => '2026-11-16T12:00:00.200Z', 'cost_rub' => 0.5, 'usage' => []],
                ['id' => 'chat-cut', 'user' => 'client-1', 'model' => 'model-a', 'created_at' => '2026-11-16T12:00:00.150Z', 'cost_rub' => 0.01, 'provider' => null],
                ['id' => 'chat-old', 'user' => 'client-1', 'model' => 'model-a', 'created_at' => '2026-11-16T11:40:00.000Z', 'cost_rub' => 0.3, 'usage' => []],
            ]]));
        });

        $this->f->clock->sleep(19 * 60);
        self::assertSame(['settled' => 1, 'left' => 0, 'unseen' => 0], $this->reconciler($http)->run());

        self::assertSame(['GET https://provider.test/v1/aitunnel/requests?user=client-1&limit=100'], $asked);
        $stored = $this->f->rows()[0];
        self::assertSame(10_000, (int) $stored['cost_micro_rub'], 'Чужая запись с похожей меткой и уже учтённая запись не подошли');
        self::assertSame('chat-cut', $stored['request_id']);
        self::assertSame(0, (int) $stored['cost_pending']);
        self::assertSame(70, (int) $stored['prompt_tokens']);
        self::assertSame(40, (int) $stored['completion_tokens']);
        self::assertSame(12, (int) $stored['cached_tokens']);
        self::assertSame(8, (int) $stored['reasoning_tokens']);
        self::assertSame(20_000, (int) $this->f->rows()[1]['cost_micro_rub'], 'Соседний вызов не тронут');
    }

    public function testCallProviderNeverSawIsClosedOnlyAfterWaiting(): void
    {
        $row = $this->f->journal->open(
            $this->request('consultant', 'model-a', 'client-1'), 1, 55_000,
            AiTunnelAccount::contextFor('https://provider.test/v1', GatewayFactory::KEY),
        );
        $this->f->journal->close($row, 'failed', 30_000, new Usage(), reason: 'timeout', costPending: true);
        $http = new MockHttpClient(static fn (): MockResponse => new MockResponse((string) json_encode(['next_cursor' => null, 'data' => []])));

        $this->f->clock->sleep(1229);
        self::assertSame(['settled' => 0, 'left' => 1, 'unseen' => 0], $this->reconciler($http)->run(), 'До истечения 20 минут с конца вызова запись ещё может появиться');
        self::assertSame(1, $this->f->journal->awaitingCostCount(), 'Вызов без номера запроса виден как неуточнённый');
        self::assertSame(55_000, $this->f->journal->occupied($this->f->clock->now())['day']['all']);

        $this->f->clock->sleep(1);
        self::assertSame(['settled' => 0, 'left' => 0, 'unseen' => 1], $this->reconciler($http)->run());
        self::assertSame(0, $this->f->journal->awaitingCostCount());
        self::assertSame(0, (int) $this->f->rows()[0]['cost_micro_rub']);
        self::assertSame(0, $this->f->journal->occupied($this->f->clock->now())['day']['all']);
    }

    public static function deferredNumberlessCases(): iterable
    {
        yield 'Оборванный вызов с нулевой ценой' => [false, 0.0, 0];
        yield 'Незакрытый вызов с ненулевой ценой' => [true, 0.07, 70_000];
    }

    #[DataProvider('deferredNumberlessCases')]
    public function testUnpricedEntryRetainsReserveAndIsRecheckedById(bool $abandoned, float $price, int $costMicroRub): void
    {
        $row = $this->f->journal->open(
            $this->request('consultant', 'model-a', 'client-1'), 1, 90_000,
            AiTunnelAccount::contextFor('https://provider.test/v1', GatewayFactory::KEY),
        );
        if (!$abandoned) {
            $this->f->journal->close($row, 'cancelled', 500, new Usage(), costPending: true);
        }
        $this->f->clock->sleep(21 * 60);
        $lookups = [];
        $http = new MockHttpClient(static function (string $method, string $url) use (&$lookups, $price): MockResponse {
            $lookups[] = $url;
            if (str_ends_with($url, '/chat-deferred')) {
                return new MockResponse(json_encode(['cost_rub' => $price], \JSON_THROW_ON_ERROR));
            }

            return new MockResponse('{"data":[{"id":"chat-deferred","user":"client-1","model":"model-a","created_at":"2026-11-16T12:00:00Z","cost_rub":null}],"next_cursor":null}');
        });
        $reconciler = $this->reconciler($http);

        self::assertSame(['settled' => 0, 'left' => 1, 'unseen' => 0], $reconciler->run());
        self::assertSame('chat-deferred', $this->f->rows()[0]['request_id']);
        self::assertSame(90_000, $this->f->journal->occupied($this->f->clock->now())['day']['all']);

        self::assertSame(['settled' => 1, 'left' => 0, 'unseen' => 0], $reconciler->run());
        self::assertSame([
            'https://provider.test/v1/aitunnel/requests?user=client-1&limit=100',
            'https://provider.test/v1/aitunnel/requests/chat-deferred',
        ], $lookups);
        $stored = $this->f->rows()[0];
        self::assertSame($abandoned ? 'failed' : 'cancelled', $stored['outcome']);
        self::assertSame($abandoned ? 'abandoned' : null, $stored['reason']);
        self::assertSame($costMicroRub, (int) $stored['cost_micro_rub']);
        self::assertSame($costMicroRub, $this->f->journal->occupied($this->f->clock->now())['day']['all']);
        self::assertSame(0, $this->f->journal->awaitingCostCount());
    }

    public function testAbandonedCallWithKnownRequestIdKeepsReserveWhenStaleReconciliationClosesIt(): void
    {
        $id = $this->f->journal->open($this->request('consultant', 'model-a', 'client-1'), 1, 90_000);
        $this->f->clock->sleep(21 * 60);

        $this->f->journal->rememberRequestId($id, 'chat-found-without-price');
        $this->f->journal->settleAsUnseen($id);
        $this->f->journal->closeAbandoned($id);

        self::assertSame('chat-found-without-price', $this->f->journal->awaitingCost()[0]['request_id']);
        self::assertSame(90_000, $this->f->journal->occupied($this->f->clock->now())['day']['all']);
    }

    public function testNewProviderKeyCannotSettleCallsWithoutIdsFromOldOrUnknownContexts(): void
    {
        $oldContext = AiTunnelAccount::contextFor('https://provider.test/v1', GatewayFactory::KEY);
        foreach (['client-1' => $oldContext, 'client-2' => null] as $subject => $context) {
            $row = $this->f->journal->open($this->request('consultant', 'model-a', $subject), 1, 90_000, $context);
            $this->f->journal->close($row, 'cancelled', 500, new Usage(), costPending: true);
        }
        $this->f->clock->sleep(21 * 60);
        $newKey = $this->reconciler(new MockHttpClient(static function (string $method, string $url): MockResponse {
            $entry = str_contains($url, 'user=client-1')
                ? '{"id":"new-request","user":"client-1","model":"model-a","created_at":"2026-11-16T12:00:00Z","cost_rub":0.03}'
                : '';

            return new MockResponse('{"data":['.$entry.'],"next_cursor":null}');
        }), 'another-key');

        self::assertSame(['settled' => 0, 'left' => 2, 'unseen' => 0], $newKey->run());
        self::assertSame(180_000, $this->f->journal->occupied($this->f->clock->now())['day']['all']);

        $oldKey = $this->reconciler(new MockHttpClient(static fn (): MockResponse => new MockResponse(
            '{"data":[{"id":"old-request","user":"client-1","model":"model-a","created_at":"2026-11-16T12:00:00Z","cost_rub":0.07}],"next_cursor":null}',
        )));
        self::assertSame(['settled' => 1, 'left' => 1, 'unseen' => 0], $oldKey->run());
        self::assertSame(160_000, $this->f->journal->occupied($this->f->clock->now())['day']['all']);
    }

    public function testPriceLookupDoesNotOverwriteRequestIdReceivedInTheMeantime(): void
    {
        $row = $this->f->journal->open($this->request('consultant', 'model-a', 'client-1'), 1, 90_000);
        $this->f->clock->sleep(21 * 60);
        $http = new MockHttpClient(function () use ($row): MockResponse {
            $this->f->journal->close($row, 'cancelled', 200, new Usage(), requestId: 'foreground-id', costPending: true);

            return new MockResponse('{"data":[{"id":"different-id","user":"client-1","model":"model-a","created_at":"2026-11-16T12:00:00Z","cost_rub":null}],"next_cursor":null}');
        });

        self::assertSame(['settled' => 0, 'left' => 1, 'unseen' => 0], $this->reconciler($http)->run());
        self::assertSame('foreground-id', $this->f->rows()[0]['request_id']);
        self::assertSame(90_000, $this->f->journal->occupied($this->f->clock->now())['day']['all']);
    }

    public function testUnreachableProviderLogLeavesCallsWaiting(): void
    {
        $row = $this->f->journal->open($this->request('consultant', 'model-a', 'client-1'), 1);
        $this->f->journal->close($row, 'cancelled', 400, new Usage(), costPending: true);
        $this->f->clock->sleep(3600);
        $http = new MockHttpClient(static fn (): MockResponse => new MockResponse('нет', ['http_code' => 503]));

        self::assertSame(['settled' => 0, 'left' => 1, 'unseen' => 0], $this->reconciler($http)->run(), 'Без журнала провайдера вызов нулём не закрывается');
        self::assertNotNull($this->f->rows()[0]['reconcile_attempted_at']);
    }

    public function testCallWhoseProcessDiedIsStillAccountedFor(): void
    {
        // Процесс умер посреди вызова: строка открыта, закрыть её было некому, а провайдер запрос принял.
        $this->f->journal->open($this->request('consultant', 'model-a', 'client-1'), 1);
        $http = new MockHttpClient(static fn (): MockResponse => new MockResponse((string) json_encode(['next_cursor' => null, 'data' => [
            ['id' => 'chat-lost', 'user' => 'client-1', 'model' => 'model-a', 'created_at' => '2026-11-16T12:00:00.300Z', 'cost_rub' => 0.07, 'usage' => ['prompt_tokens' => 300, 'completion_tokens' => 500], 'provider' => 'Wafer'],
        ]])));

        $this->f->clock->sleep(60);
        self::assertSame(0, $this->f->journal->awaitingCostCount(), 'Минуту назад начатый вызов может ещё идти');
        self::assertSame(['settled' => 0, 'left' => 0, 'unseen' => 0], $this->reconciler($http)->run());

        $this->f->clock->sleep(600);
        self::assertSame(1, $this->f->journal->awaitingCostCount());
        self::assertSame(['settled' => 1, 'left' => 0, 'unseen' => 0], $this->reconciler($http)->run());

        $stored = $this->f->rows()[0];
        self::assertSame(['failed', 'abandoned', 'chat-lost'], [$stored['outcome'], $stored['reason'], $stored['request_id']]);
        self::assertSame(70_000, (int) $stored['cost_micro_rub']);
        self::assertSame(0, $this->f->journal->awaitingCostCount());
    }

    private function reconciler(MockHttpClient $http, string $key = GatewayFactory::KEY): CostReconciler
    {
        return new CostReconciler($this->f->journal, new AiTunnelAccount($http, $key, 'https://provider.test/v1', 5.0), $this->f->clock);
    }

    private function call(string $skill, string $model, float $costRub, string $turn = 'turn-1'): void
    {
        $row = $this->f->journal->open($this->request($skill, $model, turn: $turn), 1);
        $this->f->journal->close($row, 'ok', 500, Usage::fromProvider(['prompt_tokens' => 100, 'completion_tokens' => 20, 'cost_rub' => $costRub]));
    }

    private function request(string $skill, string $model, ?string $subject = null, string $turn = 'turn-1'): ChatRequest
    {
        return new ChatRequest($skill, $model, [['role' => 'user', 'content' => 'Привет']], 100, $turn, subject: $subject);
    }
}
