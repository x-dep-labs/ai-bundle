<?php

declare(strict_types=1);

namespace XDep\AiBundle\Gateway;

/**
 * Ответ модели на один вызов.
 */
final readonly class ChatResponse
{
    /** Вызов остановлен слушателем; в тексте то, что успело прийти. */
    public const string CANCELLED = 'cancelled';

    /**
     * @param list<array{id: string, name: string, arguments: string}> $toolCalls
     * @param array<string, mixed>                                     $payload   тело запроса, которое ушло провайдеру.
     *                                                                            Модуль его не хранит: оно отдаётся вызывающему коду для разбора хода
     */
    public function __construct(
        public ?string $text,
        public string $finishReason,
        public array $toolCalls,
        public Usage $usage,
        public string $model,
        public ?string $requestId,
        public int $durationMs,
        /** Время до первого слова ответа; null, если текста не было. */
        public ?int $firstTokenMs,
        public int $attempts,
        public array $payload,
        /** Провайдер не сообщил расход (остановка): стоимость допишет сверка. */
        public bool $costPending = false,
    ) {
    }

    /** Тот же ответ без тела запроса: в таком виде он уходит подписчикам, тело им не нужно. */
    public function withoutPayload(): self
    {
        return new self(
            $this->text, $this->finishReason, $this->toolCalls, $this->usage, $this->model, $this->requestId,
            $this->durationMs, $this->firstTokenMs, $this->attempts, [], $this->costPending,
        );
    }

    public function cancelled(): bool
    {
        return self::CANCELLED === $this->finishReason;
    }
}
