<?php

declare(strict_types=1);

namespace XDep\AiBundle\Gateway;

/**
 * Расход одного вызова, как его сообщил провайдер.
 */
final readonly class Usage
{
    /**
     * @param numeric-string $costRub списано за вызов, рубли, десятичной строкой
     */
    public function __construct(
        public int $promptTokens = 0,
        public int $completionTokens = 0,
        public int $cachedTokens = 0,
        public int $reasoningTokens = 0,
        public string $costRub = '0',
    ) {
    }

    /**
     * @param mixed $usage блок usage из ответа модели или журнала провайдера
     */
    public static function fromProvider(mixed $usage, ?self $previous = null): self
    {
        if (!\is_array($usage)) {
            return $previous ?? new self();
        }

        $cost = self::reportedCost($usage['cost_rub'] ?? null);
        $tokens = self::reportedTokens($usage);

        return new self(
            promptTokens: $tokens['prompt_tokens'] ?? $previous->promptTokens ?? 0,
            completionTokens: $tokens['completion_tokens'] ?? $previous->completionTokens ?? 0,
            cachedTokens: $tokens['cached_tokens'] ?? $previous->cachedTokens ?? 0,
            reasoningTokens: $tokens['reasoning_tokens'] ?? $previous->reasoningTokens ?? 0,
            costRub: null === $cost ? ($previous->costRub ?? '0') : (0.0 === $cost ? '0' : number_format($cost, 6, '.', '')),
        );
    }

    /** @internal */
    public static function reportedCost(mixed $value): ?float
    {
        return is_numeric($value) && is_finite((float) $value) && $value >= 0 ? (float) $value : null;
    }

    /**
     * @param array<string, mixed> $usage
     *
     * @return array{prompt_tokens?: int, completion_tokens?: int, cached_tokens?: int, reasoning_tokens?: int}
     *
     * @internal
     */
    public static function reportedTokens(array $usage): array
    {
        return array_filter([
            'prompt_tokens' => self::tokenCount($usage['prompt_tokens'] ?? null),
            'completion_tokens' => self::tokenCount($usage['completion_tokens'] ?? null),
            'cached_tokens' => self::tokenCount($usage['prompt_tokens_details']['cached_tokens'] ?? null, $usage['cached_tokens'] ?? null),
            'reasoning_tokens' => self::tokenCount($usage['completion_tokens_details']['reasoning_tokens'] ?? null, $usage['reasoning_tokens'] ?? null),
        ], static fn (?int $count): bool => null !== $count);
    }

    private static function tokenCount(mixed ...$counts): ?int
    {
        foreach ($counts as $count) {
            if (is_numeric($count) && is_finite((float) $count) && $count >= 0) {
                return (int) $count;
            }
        }

        return null;
    }

    /**
     * Стоимость в миллионных долях рубля: целое число, которое складывается без потерь.
     */
    public function costMicroRub(): int
    {
        return (int) round((float) $this->costRub * 1_000_000);
    }
}
