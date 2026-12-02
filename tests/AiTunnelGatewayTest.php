<?php

declare(strict_types=1);

namespace XDep\AiBundle\Tests;

use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\Exception\TransportException;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use XDep\AiBundle\Gateway\AiTunnelAccount;
use XDep\AiBundle\Gateway\CallListener;
use XDep\AiBundle\Gateway\CallRefused;
use XDep\AiBundle\Gateway\ChatRequest;
use XDep\AiBundle\Gateway\DecisionRequest;
use XDep\AiBundle\Gateway\GatewayFailed;
use XDep\AiBundle\Image\Image;
use XDep\AiBundle\Journal\CostReconciler;
use XDep\AiBundle\State\AiSwitch;
use XDep\AiBundle\Tests\Support\GatewayFactory;
use XDep\AiBundle\Tests\Support\RecordingListener;

final class AiTunnelGatewayTest extends TestCase
{
    private GatewayFactory $f;

    protected function setUp(): void
    {
        $this->f = new GatewayFactory();
    }

    public function testStreamedAnswerReachesListenerAndJournal(): void
    {
        $sent = [];
        $http = new MockHttpClient(static function (string $method, string $url, array $options) use (&$sent): MockResponse {
            $sent[] = [$method, $url, $options];

            return self::stream(GatewayFactory::fixture('stream_plain'));
        });
        $listener = new RecordingListener();

        $response = $this->f->gateway($http)->complete($this->request(), $listener);

        self::assertStringStartsWith('Гарантийный талон', (string) $response->text);
        self::assertSame($response->text, rtrim($listener->all()), 'Слушатель получил тот же текст, что вернул шлюз');
        self::assertGreaterThan(5, \count($listener->chunks), 'Текст пришёл частями, а не одним куском');
        self::assertSame('stop', $response->finishReason);
        self::assertSame(45, $response->usage->promptTokens);
        self::assertSame(110, $response->usage->completionTokens);
        self::assertSame(20_000, $response->usage->costMicroRub(), '0,02 ₽ из ответа провайдера');
        self::assertNotNull($response->firstTokenMs);
        self::assertFalse($response->costPending);

        self::assertSame('POST', $sent[0][0]);
        self::assertSame('https://provider.test/v1/chat/completions', $sent[0][1]);
        $body = json_decode((string) $sent[0][2]['body'], true);
        self::assertTrue($body['stream']);
        self::assertSame(300, $body['max_tokens'], 'Потолок ответа уходит в каждом запросе');
        self::assertSame(['effort' => 'none'], $body['reasoning'], 'Рассуждения выключены явно');
        self::assertSame(['zdr' => true, 'sort' => 'price', 'require_parameters' => true], $body['provider']);
        self::assertSame('subject-7', $body['user']);
        self::assertSame($body, $response->payload, 'Вызывающий код видит ровно то, что ушло провайдеру');

        $rows = $this->f->rows();
        self::assertCount(1, $rows);
        self::assertSame('ok', $rows[0]['outcome']);
        self::assertSame('consultant', $rows[0]['skill']);
        self::assertSame('chat-test-1', $rows[0]['request_id']);
        self::assertSame(20_000, (int) $rows[0]['cost_micro_rub']);
        self::assertSame(110, (int) $rows[0]['completion_tokens']);
        self::assertSame(3, (int) $rows[0]['settings_version']);
        self::assertNotNull($rows[0]['first_token_ms']);
        self::assertSame(0, (int) $rows[0]['cost_pending']);
        self::assertSame(AiTunnelAccount::contextFor('https://provider.test/v1', GatewayFactory::KEY), $rows[0]['provider_context']);
    }

    public function testToolCallIsAssembledFromPartsAndLeadingBlankIsNotShown(): void
    {
        $http = new MockHttpClient(self::stream(GatewayFactory::fixture('stream_tools'), 23));
        $listener = new RecordingListener();

        $response = $this->f->gateway($http)->complete($this->request(), $listener);

        self::assertSame('tool_calls', $response->finishReason);
        self::assertCount(1, $response->toolCalls);
        self::assertSame('find_pickup_points', $response->toolCalls[0]['name']);
        self::assertSame(['area' => 'Заречный'], json_decode($response->toolCalls[0]['arguments'], true));
        self::assertStringStartsWith('call_', $response->toolCalls[0]['id']);
        self::assertSame([], $listener->chunks, 'Перевод строки в начале ответа человеку не показывается');
        self::assertNull($response->text);
        self::assertNull($response->firstTokenMs);
    }

    public function testTokenUsageWithoutAReportedPriceKeepsItsReserveUntilReconciliation(): void
    {
        $fixture = GatewayFactory::fixture('stream_plain');
        $deferred = str_replace(
            [',"cost":0.02,"cost_rub":0.02,"balance":100', '"cached_tokens":0'],
            ['', '"cached_tokens":13'],
            $fixture,
        );
        $explicitZero = str_replace('"cost":0.02,"cost_rub":0.02', '"cost":0,"cost_rub":0', $fixture);
        $http = new MockHttpClient([
            self::stream($deferred, headers: ['x-aitunnel-cost-pending' => 'true']),
            self::stream($explicitZero, headers: ['x-request-id' => 'chat-test-2']),
        ]);
        $gateway = $this->f->gateway($http);

        $response = $gateway->complete($this->request());

        self::assertTrue($response->costPending);
        self::assertSame(110, $response->usage->completionTokens);
        $reserved = $this->f->journal->occupied($this->f->clock->now(), withReserve: true)['day']['reserved'];
        self::assertGreaterThan(0, $reserved);
        self::assertSame('chat-test-1', $this->f->journal->awaitingCost()[0]['request_id']);

        $response = $gateway->complete($this->request());

        self::assertFalse($response->costPending);
        self::assertSame(0, $response->usage->costMicroRub());
        self::assertSame($reserved, $this->f->journal->occupied($this->f->clock->now(), withReserve: true)['day']['reserved']);
        self::assertSame([1, 0], array_map('intval', array_column($this->f->rows(), 'cost_pending')));

        $lookups = 0;
        $lookup = new MockHttpClient(static function (string $method, string $url) use (&$lookups): MockResponse {
            self::assertSame('GET', $method);
            self::assertSame('https://provider.test/v1/aitunnel/requests/chat-test-1', $url);
            ++$lookups;

            return 1 === $lookups
                ? new MockResponse('{}', ['http_code' => 404])
                : new MockResponse('{"cost_rub":0.02,"usage":{"prompt_tokens":46,"cached_tokens":0,"reasoning_tokens":7}}');
        });
        $account = new AiTunnelAccount($lookup, GatewayFactory::KEY, 'https://provider.test/v1', 1);
        $reconciler = new CostReconciler($this->f->journal, $account, $this->f->clock);

        self::assertSame(['settled' => 0, 'left' => 1, 'unseen' => 0], $reconciler->run());
        self::assertSame($reserved, $this->f->journal->occupied($this->f->clock->now(), withReserve: true)['day']['reserved']);
        self::assertSame(['settled' => 1, 'left' => 0, 'unseen' => 0], $reconciler->run());
        self::assertSame([], $this->f->journal->awaitingCost());
        $rows = $this->f->rows();
        self::assertSame([20_000, 0], array_map('intval', array_column($rows, 'cost_micro_rub')));
        self::assertSame(46, (int) $rows[0]['prompt_tokens']);
        self::assertSame(110, (int) $rows[0]['completion_tokens']);
        self::assertSame(0, (int) $rows[0]['cached_tokens']);
        self::assertSame(7, (int) $rows[0]['reasoning_tokens']);
        self::assertSame(0, $this->f->journal->occupied($this->f->clock->now(), withReserve: true)['day']['reserved']);
    }

    public function testSeparateUsageAndPriceChunksPreserveEveryReportedCounter(): void
    {
        $body = <<<'SSE'
            data: {"choices":[{"delta":{"content":"Ответ."},"finish_reason":"stop"}]}

            data: {"choices":[],"usage":{"prompt_tokens":46,"completion_tokens":110,"prompt_tokens_details":{"cached_tokens":13},"completion_tokens_details":{"reasoning_tokens":7}}}

            data: {"choices":[],"usage":{"cost_rub":0.02}}

            SSE;
        $http = new MockHttpClient(self::stream($body."\n\ndata: [DONE]\n\n"));

        $response = $this->f->gateway($http)->complete($this->request());

        self::assertFalse($response->costPending);
        self::assertSame(20_000, $response->usage->costMicroRub());
        self::assertSame([46, 110, 13, 7], [
            $response->usage->promptTokens, $response->usage->completionTokens, $response->usage->cachedTokens, $response->usage->reasoningTokens,
        ]);
        $row = $this->f->rows()[0];
        self::assertSame([46, 110, 13, 7, 20_000, 0], array_map(
            static fn (string $column): int => (int) $row[$column],
            ['prompt_tokens', 'completion_tokens', 'cached_tokens', 'reasoning_tokens', 'cost_micro_rub', 'cost_pending'],
        ));
    }

    public function testInvalidDecisionStillRecordsKnownCostAndReservesMissingCost(): void
    {
        $http = new MockHttpClient([
            new MockResponse('{"usage":{"cost_rub":0.04,"input_tokens":22}}', ['response_headers' => ['x-request-id' => 'charged-decision']]),
            new MockResponse('{"usage":{"input_tokens":22}}', ['response_headers' => ['x-request-id' => 'unpriced-decision']]),
        ]);
        $gateway = $this->f->gateway($http);
        $request = new DecisionRequest('consultant', 'test-judge', ['text' => 'Вопрос'], [], 'qa-decision');
        foreach ([40_000, 0] as $cost) {
            $decision = $gateway->decide($request);
            self::assertTrue($decision->wait(1));
            self::assertNull($decision->answers());
            $rows = $this->f->rows();
            $row = $rows[array_key_last($rows)];
            self::assertSame('failed', $row['outcome']);
            self::assertSame(GatewayFailed::INVALID_RESPONSE, $row['reason']);
            self::assertSame(22, (int) $row['prompt_tokens']);
            self::assertSame($cost, (int) $row['cost_micro_rub']);
            self::assertSame(0 === $cost, (bool) $row['cost_pending']);
            self::assertSame(0 === $cost ? 'unpriced-decision' : 'charged-decision', $row['request_id']);
        }
    }

    public function testDecisionTransportFailureAfterHeadersKeepsRequestIdAndReserve(): void
    {
        $response = new MockResponse(
            ['{"answers":', new TransportException('connection lost')],
            ['response_headers' => ['x-request-id' => 'interrupted-decision']],
        );
        $decision = $this->f->gateway(new MockHttpClient($response))->decide(
            new DecisionRequest('consultant', 'test-judge', ['text' => 'Вопрос'], [], 'qa-decision'),
        );

        self::assertTrue($decision->wait(1));
        self::assertNull($decision->answers());
        $row = $this->f->rows()[0];
        self::assertSame(GatewayFailed::TRANSPORT, $row['reason']);
        self::assertSame('interrupted-decision', $row['request_id']);
        self::assertSame(1, (int) $row['cost_pending']);
    }

    /**
     * @return iterable<string, array{0: callable(GatewayFactory): void, 1: string, 2: string|null, 3: string, 4: string, 5?: string|null}>
     */
    public static function refusals(): iterable
    {
        yield 'ИИ выключен' => [static fn (GatewayFactory $f) => $f->switch->set(AiSwitch::AI, false, 'проверка', 'тест'), CallRefused::AI_OFF, GatewayFactory::KEY, 'test-model', 'consultant'];
        yield 'навык выключен' => [static fn (GatewayFactory $f) => $f->switch->set(AiSwitch::skillScope('consultant'), false, 'проверка', 'тест'), CallRefused::SKILL_OFF, GatewayFactory::KEY, 'test-model', 'consultant'];
        yield 'нет ключа' => [static fn () => null, CallRefused::NO_KEY, null, 'test-model', 'consultant'];
        yield 'нет адреса провайдера' => [static fn () => null, CallRefused::NO_KEY, GatewayFactory::KEY, 'test-model', 'consultant', null];
        yield 'модель не проверена' => [static fn () => null, CallRefused::MODEL_NOT_VERIFIED, GatewayFactory::KEY, 'some-other-model', 'consultant'];
        yield 'навык не зарегистрирован' => [static fn () => null, CallRefused::UNKNOWN_SKILL, GatewayFactory::KEY, 'test-model', 'stranger'];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('refusals')]
    public function testRefusalMakesNoRequestAndIsJournaled(callable $arrange, string $reason, ?string $key, string $model, string $skill, ?string $baseUrl = 'https://provider.test/v1'): void
    {
        $arrange($this->f);
        $http = new MockHttpClient(static function (): never {
            throw new \LogicException('К провайдеру обращаться нельзя.');
        });

        try {
            $this->f->gateway($http, $key, baseUrl: $baseUrl)->complete($this->request($model, $skill));
            self::fail('Ожидался отказ.');
        } catch (CallRefused $refused) {
            self::assertSame($reason, $refused->reason);
        }

        self::assertSame(0, $http->getRequestsCount());
        $rows = $this->f->rows();
        self::assertCount(1, $rows);
        self::assertSame('refused', $rows[0]['outcome']);
        self::assertSame($reason, $rows[0]['reason']);
    }

    public function testSwitchIsCheckedBeforeEveryAttempt(): void
    {
        $http = new MockHttpClient(function (): MockResponse {
            // Пока идёт первая попытка, ИИ выключают.
            $this->f->switch->set(AiSwitch::AI, false, 'перерасход', 'дежурный');

            return self::error(503, 'provider_unavailable');
        });

        try {
            $this->f->gateway($http)->complete($this->request());
            self::fail('Ожидался отказ.');
        } catch (CallRefused $refused) {
            self::assertSame(CallRefused::AI_OFF, $refused->reason);
        }

        self::assertSame(1, $http->getRequestsCount(), 'Вторая попытка не сделана');
        self::assertSame(['failed', 'refused'], array_column($this->f->rows(), 'outcome'));
    }

    public function testRetriesWhenProviderSaysNothingWasDone(): void
    {
        $http = new MockHttpClient([
            self::error(503, 'provider_unavailable', ['retry-after' => '2']),
            self::stream(GatewayFactory::fixture('stream_plain')),
        ]);
        $before = $this->f->clock->now();

        $response = $this->f->gateway($http)->complete($this->request());

        self::assertSame(2, $response->attempts);
        self::assertSame(2, $http->getRequestsCount());
        self::assertSame(2.0, (float) ($this->f->clock->now()->getTimestamp() - $before->getTimestamp()), 'Пауза взята из ответа провайдера');
        $rows = $this->f->rows();
        self::assertSame(['failed', 'ok'], array_column($rows, 'outcome'), 'У каждой попытки своя строка');
        self::assertSame('provider_unavailable', $rows[0]['reason']);
        self::assertSame(503, (int) $rows[0]['http_status']);
        self::assertSame(0, (int) $rows[0]['cost_pending'], 'Ответ с кодом ошибки не оплачивается');
        self::assertSame([1, 2], array_map('intval', array_column($rows, 'attempt')));
    }

    public function testSilenceIsATimeoutAndIsNotRetried(): void
    {
        $http = new MockHttpClient(static fn (): MockResponse => new MockResponse(array_fill(0, 8, ''), ['http_code' => 200]));

        try {
            $this->f->gateway($http, timeout: 1.0)->complete($this->request());
            self::fail('Ожидался сбой.');
        } catch (GatewayFailed $failed) {
            self::assertSame(GatewayFailed::TIMEOUT, $failed->kind);
        }

        self::assertSame(1, $http->getRequestsCount(), 'Повтор удвоил бы расход: провайдер мог начать работу');
        $rows = $this->f->rows();
        self::assertSame('timeout', $rows[0]['reason']);
        self::assertSame(1, (int) $rows[0]['cost_pending'], 'Стоимость неизвестна, её допишет сверка');
    }

    public function testFailureAfterFirstWordsKeepsThemAndIsNotRetried(): void
    {
        $head = implode("\n", \array_slice(explode("\n", GatewayFactory::fixture('stream_plain')), 0, 12));
        $body = $head."\n\ndata: {\"error\":{\"code\":502,\"type\":\"provider_unavailable\",\"message\":\"upstream\"}}\n\n";
        $http = new MockHttpClient(static fn (): MockResponse => self::stream($body));
        $listener = new RecordingListener();

        try {
            $this->f->gateway($http)->complete($this->request(), $listener);
            self::fail('Ожидался сбой.');
        } catch (GatewayFailed $failed) {
            self::assertSame(GatewayFailed::PROVIDER_UNAVAILABLE, $failed->kind);
            self::assertNotSame('', $failed->partialText);
            self::assertSame($failed->partialText, $listener->all());
        }

        self::assertSame(1, $http->getRequestsCount(), 'Человек уже видел начало ответа: заново его не начинают');
        self::assertSame(1, (int) $this->f->rows()[0]['cost_pending']);
    }

    public function testListenerCanStopTheCall(): void
    {
        $http = new MockHttpClient(self::stream(GatewayFactory::fixture('stream_plain'), 60));
        $listener = new RecordingListener(stopAfterChunks: 3);

        $response = $this->f->gateway($http)->complete($this->request(), $listener);

        self::assertTrue($response->cancelled());
        self::assertCount(3, $listener->chunks);
        self::assertSame(rtrim($listener->all()), $response->text);
        self::assertTrue($response->costPending);
        $rows = $this->f->rows();
        self::assertSame('cancelled', $rows[0]['outcome']);
        self::assertSame(1, (int) $rows[0]['cost_pending']);
        self::assertSame('chat-test-1', $rows[0]['request_id'], 'По этому номеру стоимость найдётся в журнале провайдера');
    }

    public function testNoMoneyIsNotRetried(): void
    {
        $http = new MockHttpClient(static fn (): MockResponse => self::error(402, 'budget_exceeded'));

        try {
            $this->f->gateway($http)->complete($this->request());
            self::fail('Ожидался сбой.');
        } catch (GatewayFailed $failed) {
            self::assertSame(GatewayFailed::INSUFFICIENT_FUNDS, $failed->kind);
            self::assertFalse($failed->worthAnotherTry());
        }

        self::assertSame(1, $http->getRequestsCount());
        self::assertSame('budget_exceeded', $this->f->rows()[0]['error_type']);
    }

    public function testKeyNeverLeavesTheGateway(): void
    {
        $http = new MockHttpClient(static function (string $method, string $url, array $options): never {
            throw new TransportException('Соединение сброшено: '.json_encode($options['normalized_headers']));
        });

        try {
            $this->f->gateway($http)->complete($this->request());
            self::fail('Ожидался сбой.');
        } catch (GatewayFailed $failed) {
            self::assertSame(GatewayFailed::TRANSPORT, $failed->kind);
            self::assertNull($failed->getPrevious(), 'Исходное исключение с параметрами запроса наружу не идёт');
            $dump = $failed->getMessage().$failed->getTraceAsString().print_r($failed->getTrace(), true);
            self::assertStringNotContainsString(GatewayFactory::KEY, $dump);
        }

        self::assertStringNotContainsString(GatewayFactory::KEY, (string) json_encode($this->f->rows()));
        self::assertSame(0, (int) $this->f->rows()[0]['cost_pending'], 'Запрос не был отправлен: уточнять нечего');
    }

    public function testFailureBeforeAnyAnswerLeavesCostToReconcile(): void
    {
        // Запрос ушёл, ответа нет совсем: ни кода, ни номера запроса. Провайдер за такой вызов деньги берёт.
        $http = new MockHttpClient(static fn (): MockResponse => new MockResponse('', ['error' => 'Connection reset by peer', 'size_upload' => 1905.0]));

        try {
            $this->f->gateway($http, maxRetries: 0)->complete($this->request());
            self::fail('Ожидался сбой.');
        } catch (GatewayFailed $failed) {
            self::assertSame(GatewayFailed::TRANSPORT, $failed->kind);
        }

        $row = $this->f->rows()[0];
        self::assertNull($row['request_id']);
        self::assertSame(1, (int) $row['cost_pending'], 'Стоимость неизвестна: сверка найдёт вызов по метке собеседника и времени');
    }

    public function testRequestThatNeverLeftCostsNothing(): void
    {
        $http = new MockHttpClient(static fn (): MockResponse => new MockResponse('', ['error' => 'Failed to connect', 'size_upload' => 0.0]));

        try {
            $this->f->gateway($http, maxRetries: 0)->complete($this->request());
            self::fail('Ожидался сбой.');
        } catch (GatewayFailed $failed) {
            self::assertSame(GatewayFailed::TRANSPORT, $failed->kind);
        }

        self::assertSame(0, (int) $this->f->rows()[0]['cost_pending'], 'Соединение не установилось: списывать было нечего');
    }

    public function testUnknownDeliveryIsTreatedAsPossiblyPaid(): void
    {
        // Клиент не сообщает, ушёл ли запрос. Тогда считаем, что мог уйти.
        $http = new MockHttpClient(static fn (): MockResponse => new MockResponse('', ['error' => 'Сбой']));

        try {
            $this->f->gateway($http, maxRetries: 0)->complete($this->request());
            self::fail('Ожидался сбой.');
        } catch (GatewayFailed) {
        }

        self::assertSame(1, (int) $this->f->rows()[0]['cost_pending']);
    }

    public function testListenerErrorDoesNotLeaveJournalRowOpen(): void
    {
        $http = new MockHttpClient(self::stream(GatewayFactory::fixture('stream_plain')));
        $listener = new class implements CallListener {
            public function text(string $chunk): void
            {
                throw new \RuntimeException('Ошибка в интерфейсе чата.');
            }

            public function keepGoing(): bool
            {
                return true;
            }
        };

        try {
            $this->f->gateway($http)->complete($this->request(), $listener);
            self::fail('Ожидалась ошибка слушателя.');
        } catch (\RuntimeException $error) {
            self::assertSame('Ошибка в интерфейсе чата.', $error->getMessage());
        }

        $rows = $this->f->rows();
        self::assertSame('failed', $rows[0]['outcome']);
        self::assertSame('listener_error', $rows[0]['reason']);
    }

    public function testResponseSchemaIsSentOnlyWhenGiven(): void
    {
        $bodies = [];
        $http = new MockHttpClient(static function (string $method, string $url, array $options) use (&$bodies): MockResponse {
            $bodies[] = json_decode((string) $options['body'], true);

            return self::stream(GatewayFactory::fixture('stream_plain'));
        });
        $gateway = $this->f->gateway($http);
        $schema = ['type' => 'object', 'additionalProperties' => false, 'required' => ['kind'], 'properties' => ['kind' => ['type' => 'string']]];

        $gateway->complete($this->request());
        $gateway->complete($this->request(responseFormat: $schema));

        self::assertArrayNotHasKey('response_format', $bodies[0]);
        self::assertSame(
            ['type' => 'json_schema', 'json_schema' => ['name' => 'observation', 'strict' => true, 'schema' => $schema]],
            $bodies[1]['response_format'],
        );
    }

    public function testPictureIsReservedByItsTokensNotByBase64LengthAndNeverLeavesTheGateway(): void
    {
        $picture = new Image('ring', 'image/jpeg', "\xFF\xD8\xFF".str_repeat('x', 1024 * 1024));
        $withPicture = [['type' => 'text', 'text' => 'Фото 1.'], ['type' => 'image_url', 'image_url' => ['url' => $picture->dataUrl()]]];
        $placeholder = [['type' => 'text', 'text' => 'Фото 1.'], ['type' => 'image_url', 'image_url' => ['url' => '[image]']]];
        $sent = [];
        $http = new MockHttpClient(static function (string $method, string $url, array $options) use (&$sent): MockResponse {
            $sent[] = (string) $options['body'];

            return self::stream(GatewayFactory::fixture('stream_plain'));
        });
        $gateway = $this->f->gateway($http);

        $response = $gateway->complete($this->request(content: $withPicture));
        $gateway->complete($this->request(content: $placeholder));

        $reserves = array_map('intval', array_column($this->f->rows(), 'reserved_micro_rub'));
        self::assertSame($reserves[1], $reserves[0], 'Base64 в резерв не входит: картинка мегабайт стоит как заглушка');
        $chars = mb_strlen((string) json_encode(
            [$this->request(content: $placeholder)->messages, [], null],
            \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES,
        ));
        self::assertSame((int) ceil($chars * 10 + 300 * 100) + 1000 * 10, $reserves[0], 'Картинка — image_tokens по входной цене');
        self::assertSame($picture->dataUrl(), json_decode($sent[0], true)['messages'][1]['content'][1]['image_url']['url'], 'Провайдер получил саму картинку');
        self::assertStringNotContainsString('data:image', (string) json_encode($response->payload, \JSON_UNESCAPED_SLASHES), 'Байты картинки не выходят из шлюза');
        self::assertSame('[image]', $response->payload['messages'][1]['content'][1]['image_url']['url']);
    }

    public function testTooManyPicturesAreRefusedBeforeTheProvider(): void
    {
        $picture = new Image('p', 'image/png', "\x89PNG\r\n\x1A\n".'data');
        $content = array_fill(0, Image::MAX_PER_CALL + 1, ['type' => 'image_url', 'image_url' => ['url' => $picture->dataUrl()]]);
        $http = new MockHttpClient(static function (): never {
            throw new \LogicException('К провайдеру обращаться нельзя.');
        });

        try {
            $this->f->gateway($http)->complete($this->request(content: $content));
            self::fail('Ожидался отказ.');
        } catch (CallRefused $refused) {
            self::assertSame(CallRefused::IMAGES_PER_CALL, $refused->reason);
        }

        self::assertSame(0, $http->getRequestsCount());
        $rows = $this->f->rows();
        self::assertCount(1, $rows);
        self::assertSame('refused', $rows[0]['outcome']);
        self::assertSame(CallRefused::IMAGES_PER_CALL, $rows[0]['reason']);
    }

    /**
     * @param string|list<array<string, mixed>> $content        реплика человека: текст или части с картинками
     * @param array<string, mixed>|null         $responseFormat
     */
    private function request(string $model = 'test-model', string $skill = 'consultant', string|array $content = 'Что такое гарантийный талон?', ?array $responseFormat = null): ChatRequest
    {
        return new ChatRequest(
            skill: $skill,
            model: $model,
            messages: [['role' => 'system', 'content' => 'Ты консультант.'], ['role' => 'user', 'content' => $content]],
            maxTokens: 300,
            turnId: '0193-turn',
            settingsVersion: 3,
            subject: 'subject-7',
            responseFormat: $responseFormat,
        );
    }

    /** @param array<string, string> $headers */
    private static function stream(string $body, int $pieceSize = 37, array $headers = []): MockResponse
    {
        return new MockResponse(GatewayFactory::inPieces($body, $pieceSize), [
            'http_code' => 200,
            'response_headers' => $headers + ['content-type' => 'text/event-stream; charset=utf-8', 'x-request-id' => 'chat-test-1'],
        ]);
    }

    /**
     * @param array<string, string> $headers
     */
    private static function error(int $status, string $type, array $headers = []): MockResponse
    {
        return new MockResponse(
            (string) json_encode(['error' => ['code' => $status, 'type' => $type, 'message' => 'x', 'request_id' => 'chat-err-1']]),
            ['http_code' => $status, 'response_headers' => $headers + ['content-type' => 'application/json']],
        );
    }
}
