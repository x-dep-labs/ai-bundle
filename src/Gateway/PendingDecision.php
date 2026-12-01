<?php

declare(strict_types=1);

namespace XDep\AiBundle\Gateway;

use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;
use XDep\AiBundle\Entity\CallRecord;
use XDep\AiBundle\Journal\CallJournal;

/**
 * Запрос к модели решений, который уже ушёл, но ответа ещё нет.
 *
 * Запрос идёт сам, пока код читает поток чат-модели: оба висят на одном клиенте. Спросить «готово?» можно в любой
 * момент и без ожидания. Чем бы ни кончилось, строка журнала закрывается ровно один раз.
 */
final class PendingDecision
{
    /** @var array<string, array<string, mixed>>|null */
    private ?array $answers = null;
    private bool $closed = false;

    public function __construct(
        private readonly HttpClientInterface $http,
        private readonly ResponseInterface $response,
        private readonly CallJournal $journal,
        private readonly int $row,
        private readonly int|float $startedNs,
    ) {
    }

    /**
     * Ждёт ответа не дольше указанного. Ноль — только посмотреть.
     *
     * @return bool пришёл ли исход: ответ или сбой
     */
    public function wait(float $seconds = 0.0): bool
    {
        if ($this->closed) {
            return true;
        }
        $finished = false;
        try {
            foreach ($this->http->stream($this->response, max(0.0, $seconds)) as $chunk) {
                if ($chunk->isTimeout()) {
                    return false;
                }
                if ($chunk->isFirst()) {
                    // Код ответа прочитан здесь, поэтому клиент не бросит исключение на ответе с ошибкой: его разберёт finish().
                    $this->response->getStatusCode();
                }
                if ($chunk->isLast()) {
                    $finished = true;
                    break;
                }
            }
        } catch (\Throwable) {
            $this->closeUnfinished(GatewayFailed::TRANSPORT);

            return true;
        }
        if ($finished) {
            $this->finish();
        }

        return $this->closed;
    }

    /**
     * Ответы модели по ключам вопросов; null — ответа нет (ещё не пришёл, сбой или от него отказались).
     *
     * @return array<string, array<string, mixed>>|null
     */
    public function answers(): ?array
    {
        return $this->answers;
    }

    /**
     * Больше не ждём: запрос обрывается. Провайдер мог успеть его исполнить, поэтому резерв остаётся до сверки.
     */
    public function abandon(): void
    {
        if (!$this->closed) {
            $this->closeUnfinished(GatewayFailed::TIMEOUT);
        }
    }

    /**
     * Записывает в журнал, что решили по ответу модели.
     *
     * @param array<string, float|string> $scores
     */
    public function record(string $verdict, bool $enforced, array $scores): void
    {
        $this->journal->verdict($this->row, $verdict, $enforced, $scores);
    }

    private function finish(): void
    {
        $status = $this->response->getStatusCode();
        $requestId = $this->response->getHeaders(false)['x-request-id'][0] ?? null;
        try {
            $data = $this->response->toArray(false);
        } catch (\Throwable) {
            $data = [];
        }
        $usage = \is_array($data['usage'] ?? null) ? $data['usage'] : [];
        if (isset($usage['input_tokens'])) {
            $usage['prompt_tokens'] = $usage['input_tokens'];
        }
        $reason = match (true) {
            200 !== $status => GatewayFailed::PROVIDER_ERROR,
            !\is_array($data['answers'] ?? null) => GatewayFailed::INVALID_RESPONSE,
            default => null,
        };
        $this->closed = true;
        $this->answers = null === $reason ? $data['answers'] : null;
        $this->journal->close(
            $this->row, null === $reason ? CallRecord::OK : CallRecord::FAILED, $this->elapsedMs(), Usage::fromProvider($usage),
            reason: $reason, httpStatus: $status, errorType: \is_string($data['error']['type'] ?? null) ? $data['error']['type'] : null,
            requestId: $requestId, modelUsed: \is_string($data['model'] ?? null) ? $data['model'] : null,
            costPending: 200 === $status && null === Usage::reportedCost($usage['cost_rub'] ?? null),
        );
    }

    private function closeUnfinished(string $kind): void
    {
        // getInfo() читает уже известные заголовки, не дожидаясь ответа и не возобновляя оборванный поток.
        $code = $this->response->getInfo('http_code');
        $status = \is_int($code) && $code > 0 ? $code : null;
        $requestId = null;
        foreach ((array) $this->response->getInfo('response_headers') as $header) {
            if (str_starts_with($header, 'HTTP/')) {
                $requestId = null;
            } elseif (0 === strncasecmp($header, 'x-request-id:', 13)) {
                $requestId = trim(substr($header, 13)) ?: null;
            }
        }
        $upload = $this->response->getInfo('size_upload');
        $mayHaveSent = GatewayFailed::TIMEOUT === $kind || null !== $requestId || !is_numeric($upload) || $upload > 0;
        $this->closed = true;
        $this->response->cancel();
        $this->journal->close(
            $this->row, CallRecord::FAILED, $this->elapsedMs(), new Usage(),
            reason: $kind, httpStatus: $status, requestId: $requestId,
            costPending: 200 === $status || (null === $status && $mayHaveSent),
        );
    }

    private function elapsedMs(): int
    {
        // Ответ мог прийти раньше, чем код о нём спросил. Время запроса знает сам клиент; если не знает — время до вопроса.
        $total = $this->response->getInfo('total_time');
        if (\is_float($total) && $total > 0) {
            return (int) round($total * 1000);
        }

        return (int) ((hrtime(true) - $this->startedNs) / 1_000_000);
    }
}
