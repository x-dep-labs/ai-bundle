<?php

declare(strict_types=1);

namespace XDep\AiBundle\Gateway;

/**
 * Что уже известно об одной попытке вызова, пока идёт поток ответа.
 *
 * @internal
 */
final class StreamState
{
    public bool $sent = false;
    /** Ушёл ли запрос с машины: true — ушёл, false — точно нет (соединение не установилось), null — клиент этого не сообщает. */
    public ?bool $delivered = null;
    public ?int $httpStatus = null;
    public ?string $requestId = null;
    public ?string $model = null;
    public ?string $finishReason = null;
    public ?Usage $usage = null;
    public ?int $firstTokenMs = null;
    public string $text = '';
    public bool $done = false;
    public bool $cancelled = false;

    private bool $costReported = false;
    /** Пробелы и переводы строк, которыми модель иногда начинает ответ. */
    private string $held = '';
    /** @var array<int, array{id: string, name: string, arguments: string}> */
    private array $toolCalls = [];

    public function __construct(private readonly int|float $startedAt)
    {
    }

    public function elapsedMs(): int
    {
        return (int) round((hrtime(true) - $this->startedAt) / 1_000_000);
    }

    /**
     * Принимает кусок текста и возвращает то, что пора показать человеку.
     * Пока в ответе одни пробелы, показывать нечего: «первое слово» — это первый видимый символ.
     */
    public function accept(string $chunk): string
    {
        if ('' === $this->text) {
            $this->held .= $chunk;
            $chunk = ltrim($this->held);
            if ('' === $chunk) {
                return '';
            }
            $this->held = '';
            $this->firstTokenMs = $this->elapsedMs();
        }
        $this->text .= $chunk;

        return $chunk;
    }

    /**
     * Вызов инструмента приходит частями: имя в первой, аргументы по кускам. Части одного вызова связывает index.
     *
     * @param array<string, mixed> $part
     */
    public function toolCallPart(array $part): void
    {
        $index = is_numeric($part['index'] ?? null) ? (int) $part['index'] : 0;
        $call = $this->toolCalls[$index] ?? ['id' => '', 'name' => '', 'arguments' => ''];
        if (\is_string($part['id'] ?? null) && '' !== $part['id']) {
            $call['id'] = $part['id'];
        }
        if (\is_string($part['function']['name'] ?? null)) {
            $call['name'] .= $part['function']['name'];
        }
        if (\is_string($part['function']['arguments'] ?? null)) {
            $call['arguments'] .= $part['function']['arguments'];
        }
        $this->toolCalls[$index] = $call;
    }

    /**
     * @return list<array{id: string, name: string, arguments: string}>
     */
    public function toolCalls(): array
    {
        ksort($this->toolCalls);

        return array_values(array_filter($this->toolCalls, static fn (array $call): bool => '' !== $call['name']));
    }

    /** @param array<string, mixed> $usage */
    public function recordUsage(array $usage): void
    {
        $this->costReported = $this->costReported || null !== Usage::reportedCost($usage['cost_rub'] ?? null);
        $this->usage = Usage::fromProvider($usage, $this->usage);
    }

    /**
     * Провайдер мог начать работу, но расход ещё не сообщил, даже если уже вернул число токенов.
     *
     * Сюда входит и вызов, оборванный до первого слова, когда нет ещё ни кода ответа, ни номера запроса:
     * заголовки провайдер присылает вместе с первым словом, а за принятый запрос берёт деньги
     * (замер 16.11.2026: 0,01 ₽ за вызов, закрытый через четверть секунды после отправки).
     *
     * Сверка не нужна, если стоимость уже известна, провайдер ответил кодом ошибки или запрос не ушёл с машины.
     */
    public function costUnknown(): bool
    {
        return $this->sent && !$this->costReported && false !== $this->delivered
            && (null === $this->httpStatus || 200 === $this->httpStatus);
    }
}
