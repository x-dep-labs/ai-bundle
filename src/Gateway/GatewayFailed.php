<?php

declare(strict_types=1);

namespace XDep\AiBundle\Gateway;

/**
 * Провайдер не дал ответа. В сообщении никогда нет ни ключа, ни тела запроса.
 */
final class GatewayFailed extends \RuntimeException
{
    public const string TIMEOUT = 'timeout';
    public const string TRANSPORT = 'transport';
    public const string RATE_LIMITED = 'rate_limited';
    public const string PROVIDER_UNAVAILABLE = 'provider_unavailable';
    public const string PROVIDER_ERROR = 'provider_error';
    public const string INSUFFICIENT_FUNDS = 'insufficient_funds';
    public const string AUTH = 'auth';
    public const string INVALID_REQUEST = 'invalid_request';
    /** Провайдер сам сообщил, что получил от модели негодный ответ. */
    public const string INVALID_RESPONSE = 'invalid_response';
    /** Пришёл успешный ответ, но разобрать его не удалось. Деньги за него, скорее всего, списаны. */
    public const string UNREADABLE_REPLY = 'unreadable_reply';

    /** Ошибки, при которых провайдер сам говорит, что запрос не выполнен и денег не взял. */
    private const array RETRYABLE = [self::RATE_LIMITED, self::PROVIDER_UNAVAILABLE, self::INVALID_RESPONSE];

    public function __construct(
        public readonly string $kind,
        public readonly ?int $httpStatus = null,
        public readonly ?string $errorType = null,
        public readonly ?string $requestId = null,
        public readonly int $retryAfter = 0,
        /** Часть ответа, которая уже ушла слушателю до сбоя. */
        public readonly string $partialText = '',
    ) {
        parent::__construct(\sprintf('Провайдер моделей не ответил: %s%s', $kind, null === $httpStatus ? '' : ' (HTTP '.$httpStatus.')'));
    }

    /**
     * Таймаут и обрыв связи не повторяются намеренно: запрос без потоковой передачи провайдер
     * может выполнить и выставить счёт, а повтор удвоил бы расход.
     */
    public function isRetryable(): bool
    {
        return \in_array($this->kind, self::RETRYABLE, true);
    }

    /**
     * Стоит ли человеку пробовать ещё раз. Нет — когда дело в ключе, деньгах или самом запросе:
     * повтор ничего не изменит, пока это не исправят.
     */
    public function worthAnotherTry(): bool
    {
        return !\in_array($this->kind, [self::AUTH, self::INSUFFICIENT_FUNDS, self::INVALID_REQUEST], true);
    }

    public function withPartialText(string $text): self
    {
        return new self($this->kind, $this->httpStatus, $this->errorType, $this->requestId, $this->retryAfter, $text);
    }
}
