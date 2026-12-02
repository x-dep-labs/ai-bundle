<?php

declare(strict_types=1);

namespace XDep\AiBundle\Gateway;

use Symfony\Component\Clock\ClockInterface;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface as HttpClientException;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;
use XDep\AiBundle\Entity\CallRecord;
use XDep\AiBundle\Guard\Admission;
use XDep\AiBundle\Image\Image;
use XDep\AiBundle\Journal\CallJournal;
use XDep\AiBundle\Skill\EffectiveSettings;
use XDep\AiBundle\Skill\SkillRegistry;
use XDep\AiBundle\Skill\SkillSettingsStore;
use XDep\AiBundle\State\AiSwitch;

/**
 * Шлюз к провайдеру AITunnel (OpenAI-совместимый API и решения /decisions). Адрес задаёт проект.
 *
 * Перед каждой попыткой заново проверяет рубильник, каждую попытку пишет в журнал отдельной строкой.
 * Ответ всегда идёт потоком: так человек видит первые слова через долю секунды, а остановленный
 * вызов провайдер перестаёт выполнять и оплачивать.
 * Ключ живёт только в этом объекте: в исключения, журнал и возвращаемые данные он не попадает.
 */
final class AiTunnelGateway implements ModelGatewayInterface, LocalReplyPolicy
{
    /** Дольше этого шлюз перед повтором не ждёт, что бы ни просил провайдер. */
    private const int MAX_PAUSE_SECONDS = 5;
    /** Как часто шлюз спрашивает слушателя, продолжать ли, пока провайдер молчит. */
    private const float TICK_SECONDS = 0.5;

    /** Дольше этого решение не ждут ни при каких настройках. */
    private const float DECISION_SECONDS = 10.0;

    /**
     * @param array<string, mixed> $provider    правила выбора провайдера, уходят в запрос как есть
     * @param float                $timeout     сколько секунд провайдер может молчать
     * @param float                $maxDuration сколько секунд может длиться весь вызов
     */
    public function __construct(
        private readonly HttpClientInterface $http,
        private readonly AiSwitch $switch,
        private readonly CallJournal $journal,
        private readonly ModelCatalog $models,
        private readonly SkillRegistry $skills,
        private readonly SkillSettingsStore $settings,
        private readonly Admission $admission,
        private readonly ClockInterface $clock,
        #[\SensitiveParameter] private readonly ?string $apiKey,
        private readonly ?string $baseUrl,
        private readonly array $provider,
        private readonly float $timeout,
        private readonly float $maxDuration,
        private readonly int $maxRetries,
    ) {
    }

    public function complete(ChatRequest $request, ?CallListener $listener = null): ChatResponse
    {
        if (self::images($request->messages) > Image::MAX_PER_CALL) {
            // Прямой вызов шлюза в обход хода: ход столько картинок не собирает.
            $this->journal->refused($request, 1, CallRefused::IMAGES_PER_CALL);

            throw new CallRefused(CallRefused::IMAGES_PER_CALL);
        }
        $payload = $this->payload($request);
        $reserve = $this->chatReserve($request);

        for ($attempt = 1;; ++$attempt) {
            $refusal = $this->refusal($request);
            if (null !== $refusal) {
                $this->journal->refused($request, $attempt, $refusal);

                throw new CallRefused($refusal);
            }

            // Повтор — отдельный вызов со своим резервом: первая попытка могла успеть что-то потратить.
            $effective = $this->settings->current($this->skills->get($request->skill));
            $row = $this->admission->admit(
                $request, $attempt, $reserve, $effective->limits, $effective->protection,
                AiTunnelAccount::contextFor($this->baseUrl, $this->apiKey),
            );
            $state = new StreamState(hrtime(true));

            try {
                $this->stream($payload, $listener, $state);
            } catch (GatewayFailed $failure) {
                $this->journal->close(
                    $row, CallRecord::FAILED, $state->elapsedMs(), $state->usage ?? new Usage(),
                    reason: $failure->kind, httpStatus: $failure->httpStatus ?? $state->httpStatus, errorType: $failure->errorType,
                    requestId: $failure->requestId ?? $state->requestId, firstTokenMs: $state->firstTokenMs, costPending: $state->costUnknown(),
                );
                // Повтор возможен, только пока человек ничего не увидел: иначе ответ начнётся заново у него на глазах.
                if ($request->textOnly || '' !== $state->text || !$failure->isRetryable() || $attempt > $this->maxRetries) {
                    throw $failure->withPartialText($state->text);
                }
                $this->clock->sleep(min(max($failure->retryAfter, 1), self::MAX_PAUSE_SECONDS));

                continue;
            } catch (\Throwable $error) {
                // Ошибка в коде слушателя. Строка журнала не должна остаться открытой.
                $this->journal->close(
                    $row, CallRecord::FAILED, $state->elapsedMs(), $state->usage ?? new Usage(),
                    reason: 'listener_error', httpStatus: $state->httpStatus, requestId: $state->requestId,
                    firstTokenMs: $state->firstTokenMs, costPending: $state->costUnknown(),
                );

                throw $error;
            }

            $finishReason = $state->cancelled ? ChatResponse::CANCELLED : ($state->finishReason ?? 'unknown');
            $this->journal->close(
                $row, $state->cancelled ? CallRecord::CANCELLED : CallRecord::OK, $state->elapsedMs(), $state->usage ?? new Usage(),
                httpStatus: $state->httpStatus, requestId: $state->requestId, finishReason: $finishReason, modelUsed: $state->model,
                firstTokenMs: $state->firstTokenMs, costPending: $state->costUnknown(),
            );

            return new ChatResponse(
                text: '' === $state->text ? null : rtrim($state->text),
                finishReason: $finishReason,
                toolCalls: $state->toolCalls(),
                usage: $state->usage ?? new Usage(),
                model: $state->model ?? $request->model,
                requestId: $state->requestId,
                durationMs: $state->elapsedMs(),
                firstTokenMs: $state->firstTokenMs,
                attempts: $attempt,
                payload: self::withoutImageData($payload),
                costPending: $state->costUnknown(),
            );
        }
    }

    /**
     * Отправляет вопросы модели решений и сразу возвращает управление: ответ забирают позже.
     *
     * Через те же проверки, что и чат: рубильник, ключ, список моделей, лимиты человека и бюджет. Повторов нет:
     * решение нужно за доли секунды, и опоздавшее никому не поможет.
     *
     * @throws CallRefused   вызов не допущен; отказ записан в журнал
     * @throws GatewayFailed запрос не удалось отправить
     */
    public function decide(DecisionRequest $request): PendingDecision
    {
        $refusal = $this->refusal($request);
        if (null !== $refusal) {
            $this->journal->refused($request, 1, $refusal);

            throw new CallRefused($refusal);
        }
        $body = ['model' => $request->model, 'state' => $request->state, 'questions' => $request->questions];
        if (null !== $request->subject && '' !== $request->subject) {
            $body['user'] = mb_substr($request->subject, 0, 128);
        }
        $reserve = $this->models->reserveMicroRub($request->model, mb_strlen((string) json_encode($body, \JSON_UNESCAPED_UNICODE)), 64);
        $effective = $this->settings->current($this->skills->get($request->skill));
        $row = $this->admission->admit(
            $request, 1, $reserve, $effective->limits, $effective->protection,
            AiTunnelAccount::contextFor($this->baseUrl, $this->apiKey),
        );
        $started = hrtime(true);

        try {
            $response = $this->http->request('POST', rtrim((string) $this->baseUrl, '/').'/decisions', [
                'auth_bearer' => $this->apiKey,
                'json' => $body,
                'timeout' => $this->timeout,
                'max_redirects' => 0,
                'max_duration' => self::DECISION_SECONDS,
            ]);
        } catch (\Throwable) {
            $this->journal->close($row, CallRecord::FAILED, 0, new Usage(), reason: GatewayFailed::TRANSPORT);

            throw new GatewayFailed(GatewayFailed::TRANSPORT);
        }

        return new PendingDecision($this->http, $response, $this->journal, $row, $started);
    }

    public function allowsLocalReply(ChatRequest $request, EffectiveSettings $settings): bool
    {
        return null === $this->refusal($request)
            && $this->admission->canAnswerLocally($request, $this->chatReserve($request), $settings->limits, $settings->protection);
    }

    private function chatReserve(ChatRequest $request): int
    {
        // Картинку провайдер считает по пикселям, а не по длине base64: её цена — image_tokens модели.
        return $this->models->reserveMicroRub(
            $request->model,
            mb_strlen((string) json_encode(
                [self::withoutImageData($request->messages), $request->tools, $request->responseFormat],
                \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES,
            )),
            $request->maxTokens,
            self::images($request->messages),
        );
    }

    /**
     * Сколько картинок в сообщениях запроса.
     *
     * @param list<array<string, mixed>> $messages
     */
    private static function images(array $messages): int
    {
        $count = 0;
        foreach ($messages as $message) {
            foreach (\is_array($message['content'] ?? null) ? $message['content'] : [] as $part) {
                if (\is_array($part) && 'image_url' === ($part['type'] ?? null)) {
                    ++$count;
                }
            }
        }

        return $count;
    }

    /**
     * Копия сообщений (или всего запроса), где вместо байтов картинок стоит «[image]»: base64 не уходит в журнал,
     * в ответ шлюза и в оценку длины запроса.
     *
     * @template T of array
     *
     * @param T $data
     *
     * @return T
     */
    private static function withoutImageData(array $data): array
    {
        array_walk_recursive($data, static function (mixed &$value, int|string $key): void {
            if ('url' === $key && \is_string($value) && str_starts_with($value, 'data:image/')) {
                $value = '[image]';
            }
        });

        return $data;
    }

    private function refusal(Call $request): ?string
    {
        if (!$this->skills->has($request->skill)) {
            return CallRefused::UNKNOWN_SKILL;
        }
        $off = $this->switch->refusalFor($request->skill);
        if (null !== $off) {
            return $off;
        }
        if (null === $this->apiKey || '' === $this->apiKey || null === $this->baseUrl || '' === $this->baseUrl) {
            return CallRefused::NO_KEY;
        }
        if (!$this->models->allows($request->model, $request->role)) {
            return CallRefused::MODEL_NOT_VERIFIED;
        }

        return null;
    }

    /**
     * @return array<string, mixed>
     */
    private function payload(ChatRequest $request): array
    {
        $payload = [
            'model' => $request->model,
            'messages' => $request->messages,
            'max_tokens' => $request->maxTokens,
            'stream' => true,
        ];
        $reasoning = $this->models->reasoning($request->model);
        if (null !== $reasoning) {
            $payload['reasoning'] = ['effort' => $reasoning];
        }
        if (null !== $request->temperature) {
            $payload['temperature'] = $request->temperature;
        }
        if (null !== $request->responseFormat) {
            $payload['response_format'] = [
                'type' => 'json_schema',
                'json_schema' => ['name' => 'observation', 'strict' => true, 'schema' => $request->responseFormat],
            ];
        }
        if ([] !== $request->tools) {
            $payload['tools'] = $request->tools;
            if ($request->textOnly) {
                $payload['tool_choice'] = 'none';
            }
        }
        $provider = array_filter($this->provider, static fn (mixed $value): bool => null !== $value && false !== $value && [] !== $value);
        if ([] !== $provider) {
            $payload['provider'] = $provider;
        }
        if (null !== $request->subject && '' !== $request->subject) {
            $payload['user'] = mb_substr($request->subject, 0, 128);
        }

        return $payload;
    }

    /**
     * Отправляет запрос и разбирает поток ответа. Итог складывается в $state.
     *
     * @param array<string, mixed> $payload
     */
    private function stream(array $payload, ?CallListener $listener, StreamState $state): void
    {
        try {
            $response = $this->http->request('POST', rtrim((string) $this->baseUrl, '/').'/chat/completions', [
                'auth_bearer' => $this->apiKey,
                'json' => $payload,
                'headers' => ['Accept' => 'text/event-stream'],
                'timeout' => $this->timeout,
                'max_redirects' => 0,
                'max_duration' => $this->maxDuration,
                'buffer' => false,
            ]);
        } catch (\Throwable) {
            // Исходное исключение дальше не передаётся: в его трассировке лежат параметры запроса вместе с ключом.
            throw new GatewayFailed(GatewayFailed::TRANSPORT);
        }

        $state->sent = true;
        $silence = 0.0;
        $buffer = '';

        try {
            // После каждого «тика» тишины клиент заканчивает обход, поэтому чтение возобновляется в цикле.
            do {
                $ticked = false;
                $ended = false;
                foreach ($this->http->stream($response, self::TICK_SECONDS) as $chunk) {
                    if ($chunk->isTimeout()) {
                        $ticked = true;
                        $silence += self::TICK_SECONDS;
                        if ($state->done) {
                            // Провайдер всё сказал, но соединение не закрыл: ждать нечего.
                            $response->cancel();

                            break 2;
                        }
                        if ($silence >= $this->timeout) {
                            $this->noteDelivery($response, $state);
                            $response->cancel();

                            throw new GatewayFailed(GatewayFailed::TIMEOUT, $state->httpStatus, null, $state->requestId);
                        }
                        if (null !== $listener && !$listener->keepGoing()) {
                            $state->cancelled = true;
                        }
                    } elseif ($chunk->isFirst()) {
                        $state->delivered = true;
                        $headers = $response->getHeaders(false);
                        $state->httpStatus = $response->getStatusCode();
                        $state->requestId = $headers['x-request-id'][0] ?? null;
                        if (200 !== $state->httpStatus) {
                            $error = json_decode($response->getContent(false), true);

                            throw $this->failure($state->httpStatus, \is_array($error) ? $error : [], $state->requestId, (int) ($headers['retry-after'][0] ?? 0));
                        }
                    } else {
                        $silence = 0.0;
                        $buffer .= $chunk->getContent();
                        while (false !== ($end = strpos($buffer, "\n"))) {
                            $line = rtrim(substr($buffer, 0, $end), "\r");
                            $buffer = substr($buffer, $end + 1);
                            $this->line($line, $state, $listener);
                        }
                        $ended = $chunk->isLast();
                    }

                    if ($state->cancelled) {
                        $this->noteDelivery($response, $state);
                        $response->cancel();

                        return;
                    }
                }
            } while ($ticked && !$ended);
        } catch (HttpClientException $e) {
            $this->noteDelivery($response, $state);
            $timedOut = 1 === preg_match('/tim(e|ed) ?out|max duration/i', $e->getMessage());

            throw new GatewayFailed($timedOut ? GatewayFailed::TIMEOUT : GatewayFailed::TRANSPORT, $state->httpStatus, null, $state->requestId);
        }

        if ('' !== trim($buffer)) {
            $this->line(rtrim($buffer, "\r"), $state, $listener);
        }
        if (!$state->done && null === $state->finishReason) {
            // Поток закрылся, а провайдер так и не сказал, чем закончился ответ.
            throw new GatewayFailed(GatewayFailed::TRANSPORT, $state->httpStatus, null, $state->requestId);
        }
        if ('error' === $state->finishReason) {
            throw new GatewayFailed(GatewayFailed::PROVIDER_ERROR, $state->httpStatus, null, $state->requestId);
        }
    }

    /**
     * Запоминает, ушёл ли запрос с машины, пока ответа ещё нет. От этого зависит, мог ли провайдер что-то списать.
     * Узнать это можно у клиента на curl: он считает отправленные байты. Другие клиенты оставляют ответ «неизвестно».
     */
    private function noteDelivery(ResponseInterface $response, StreamState $state): void
    {
        if (null !== $state->delivered) {
            return;
        }
        try {
            $uploaded = $response->getInfo('size_upload');
        } catch (\Throwable) {
            return;
        }
        if (is_numeric($uploaded)) {
            $state->delivered = $uploaded > 0;
        }
    }

    /**
     * Одна строка потока. Всё, что не начинается с «data:», — служебные строки провайдера, они пропускаются.
     */
    private function line(string $line, StreamState $state, ?CallListener $listener): void
    {
        if ($state->cancelled || !str_starts_with($line, 'data:')) {
            return;
        }
        $json = ltrim(substr($line, 5));
        if ('[DONE]' === $json) {
            $state->done = true;

            return;
        }
        $data = json_decode($json, true);
        if (!\is_array($data)) {
            return;
        }
        if (isset($data['error'])) {
            // Сбой после начала ответа: HTTP при этом остаётся 200, ошибка приходит событием потока.
            $code = \is_array($data['error']) && is_numeric($data['error']['code'] ?? null) ? (int) $data['error']['code'] : 502;

            throw $this->failure($code, $data, $state->requestId, 0);
        }

        if (\is_array($data['usage'] ?? null)) {
            $state->recordUsage($data['usage']);
        }
        if (\is_string($data['model'] ?? null)) {
            $state->model = $data['model'];
        }
        $choice = $data['choices'][0] ?? null;
        if (!\is_array($choice)) {
            return;
        }
        if (\is_string($choice['finish_reason'] ?? null)) {
            $state->finishReason = $choice['finish_reason'];
        }
        $delta = \is_array($choice['delta'] ?? null) ? $choice['delta'] : [];
        foreach (\is_array($delta['tool_calls'] ?? null) ? $delta['tool_calls'] : [] as $part) {
            if (\is_array($part)) {
                $state->toolCallPart($part);
            }
        }

        $chunk = \is_string($delta['content'] ?? null) ? $state->accept($delta['content']) : '';
        if ('' !== $chunk && null !== $listener) {
            $listener->text($chunk);
            if (!$listener->keepGoing()) {
                $state->cancelled = true;
            }
        }
    }

    /**
     * @param array<string, mixed> $data
     */
    private function failure(int $status, array $data, ?string $requestId, int $retryAfter): GatewayFailed
    {
        $error = \is_array($data['error'] ?? null) ? $data['error'] : [];
        $type = \is_string($error['type'] ?? null) ? $error['type'] : null;
        $requestId ??= \is_string($error['request_id'] ?? null) ? $error['request_id'] : null;

        $kind = match (true) {
            'rate_limited' === $type, 429 === $status => GatewayFailed::RATE_LIMITED,
            'authentication_failed' === $type, 'permission_denied' === $type, 401 === $status => GatewayFailed::AUTH,
            'insufficient_balance' === $type, 'budget_exceeded' === $type, 402 === $status => GatewayFailed::INSUFFICIENT_FUNDS,
            'upstream_invalid_response' === $type => GatewayFailed::INVALID_RESPONSE,
            'provider_unavailable' === $type, 'service_unavailable' === $type, 'internal' === $type => GatewayFailed::PROVIDER_UNAVAILABLE,
            'provider_error' === $type => GatewayFailed::PROVIDER_ERROR,
            null === $type && $status >= 500 => GatewayFailed::PROVIDER_UNAVAILABLE,
            default => GatewayFailed::INVALID_REQUEST,
        };

        return new GatewayFailed($kind, $status, $type, $requestId, $retryAfter);
    }
}
