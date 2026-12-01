<?php

declare(strict_types=1);

namespace XDep\AiBundle\Gateway;

use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Проверка связи с провайдером: действует ли ключ, сколько осталось в его бюджете и на счёте.
 *
 * Запросы бесплатные и модель не вызывают. Сам ключ наружу не отдаётся.
 */
final class AiTunnelAccount
{
    public function __construct(
        private readonly HttpClientInterface $http,
        #[\SensitiveParameter] private readonly ?string $apiKey,
        private readonly ?string $baseUrl,
        private readonly float $timeout,
    ) {
    }

    public function hasKey(): bool
    {
        return null !== $this->apiKey && '' !== $this->apiKey && null !== $this->baseUrl && '' !== $this->baseUrl;
    }

    public function checkContext(): ?string
    {
        return self::contextFor($this->baseUrl, $this->apiKey);
    }

    /** @internal */
    public static function contextFor(?string $baseUrl, #[\SensitiveParameter] ?string $apiKey): ?string
    {
        return null === $apiKey || '' === $apiKey || null === $baseUrl || '' === $baseUrl ? null : hash('sha256', rtrim($baseUrl, '/')."\0".$apiKey);
    }

    /**
     * @return array{ok: bool, error: string|null, status: int|null, key_name: string|null, budget_limited: bool,
     *               budget_initial: float|null, budget_remaining: float|null, budget_period: string|null,
     *               budget_resets_at: string|null, expires_at: string|null, balance: float|null}
     */
    public function check(): array
    {
        $result = ['ok' => false, 'error' => null, 'status' => null, 'key_name' => null, 'budget_limited' => false,
            'budget_initial' => null, 'budget_remaining' => null, 'budget_period' => null, 'budget_resets_at' => null,
            'expires_at' => null, 'balance' => null];
        if (!$this->hasKey()) {
            $result['error'] = 'Не заданы ключ или адрес провайдера (base_url).';

            return $result;
        }

        [$status, $key] = $this->get('/aitunnel/key');
        $result['status'] = $status;
        if (200 !== $status) {
            $result['error'] = match (true) {
                0 === $status => 'Провайдер не отвечает.',
                401 === $status, 403 === $status => 'Провайдер не принял ключ.',
                default => 'Провайдер ответил ошибкой '.$status.'.',
            };

            return $result;
        }
        if (!\is_string($key['name'] ?? null)) {
            $result['error'] = 'AITunnel вернул неполные данные о ключе.';

            return $result;
        }

        $result['ok'] = true;
        $result['key_name'] = mb_substr(str_replace((string) $this->apiKey, '•••', $key['name']), 0, 200);
        $result['expires_at'] = self::timestamp($key['expires_at'] ?? null);
        $result['budget_limited'] = null !== ($key['budget'] ?? null);
        if (\is_array($key['budget'] ?? null)) {
            $result['budget_initial'] = self::number($key['budget']['initial'] ?? null);
            $result['budget_remaining'] = self::number($key['budget']['remaining'] ?? null);
            $result['budget_period'] = \is_string($key['budget']['reset_interval'] ?? null) ? $key['budget']['reset_interval'] : null;
            $result['budget_resets_at'] = self::timestamp($key['budget']['reset_at'] ?? null);
        }

        [$status, $balance] = $this->get('/aitunnel/balance');
        if (200 === $status) {
            $result['balance'] = self::number($balance['balance'] ?? null);
        }

        return $result;
    }

    /**
     * Запись о запросе из журнала провайдера: стоимость, токены, кто обслужил. null — записи нет или она недоступна.
     *
     * @return array<string, mixed>|null
     */
    public function request(string $requestId): ?array
    {
        if (!$this->hasKey() || !self::canReadRequestId($requestId)) {
            return null;
        }
        [$status, $data] = $this->get('/aitunnel/requests/'.$requestId);
        if (200 !== $status) {
            return null;
        }

        return \is_array($data['data'] ?? null) ? $data['data'] : $data;
    }

    /** @internal */
    public static function canReadRequestId(mixed $requestId): bool
    {
        return \is_string($requestId) && 1 === preg_match('/^[A-Za-z0-9_-]{1,64}$/D', $requestId);
    }

    /**
     * Страница журнала провайдера, новые записи первыми. null — журнал недоступен.
     *
     * Фильтр по метке у провайдера ищет подстроку без учёта регистра, поэтому точное совпадение проверяет вызывающий.
     *
     * @return array{data: list<array<string, mixed>>, next_cursor: string|null}|null
     */
    public function requests(?string $user = null, ?string $cursor = null, int $limit = 100): ?array
    {
        if (!$this->hasKey()) {
            return null;
        }
        $query = array_filter(['user' => $user, 'cursor' => $cursor, 'limit' => max(1, min(100, $limit))], static fn (mixed $v): bool => null !== $v && '' !== $v);
        [$status, $data] = $this->get('/aitunnel/requests?'.http_build_query($query));
        if (200 !== $status || !\is_array($data['data'] ?? null)) {
            return null;
        }

        return [
            'data' => array_values(array_filter($data['data'], '\is_array')),
            'next_cursor' => \is_string($data['next_cursor'] ?? null) && '' !== $data['next_cursor'] ? $data['next_cursor'] : null,
        ];
    }

    /**
     * @return array{int, array<string, mixed>}
     */
    private function get(string $path): array
    {
        try {
            $response = $this->http->request('GET', rtrim((string) $this->baseUrl, '/').$path, [
                'auth_bearer' => $this->apiKey,
                'timeout' => $this->timeout,
                'max_redirects' => 0,
                'max_duration' => $this->timeout,
            ]);
            $status = $response->getStatusCode();
            $data = json_decode($response->getContent(false), true);
        } catch (\Throwable) {
            // Исходное исключение не передаётся дальше: в его трассировке лежат параметры запроса вместе с ключом.
            return [0, []];
        }

        return [$status, \is_array($data) ? $data : []];
    }

    private static function number(mixed $value): ?float
    {
        return is_numeric($value) && is_finite((float) $value) ? (float) $value : null;
    }

    private static function timestamp(mixed $value): ?string
    {
        if (!\is_string($value) || 1 !== preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d+)?(?:Z|[+-]\d{2}:\d{2})$/D', $value)) {
            return null;
        }

        try {
            $date = new \DateTimeImmutable($value);
        } catch (\Exception) {
            return null;
        }

        return false === \DateTimeImmutable::getLastErrors() ? $date->format(\DATE_ATOM) : null;
    }
}
