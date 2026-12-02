<?php

declare(strict_types=1);

namespace XDep\AiBundle\Image;

/**
 * Что стало с фото в ходе: вердикт и наблюдение. Байтов фото здесь нет: запись идёт в историю диалога.
 */
final readonly class SeenImage
{
    /** Проект принял фото, реплика дошла до чат-модели. */
    public const string ACCEPTED = 'accepted';
    /** Проект отклонил фото. */
    public const string REJECTED = 'rejected';
    /** В кадре документ или банковская карта. */
    public const string SENSITIVE = 'sensitive';
    /** Фото годное, но реплика отклонена из-за другого фото. */
    public const string SKIPPED = 'skipped';
    /** Ход закончился раньше осмотра, или осмотр не дал наблюдений. */
    public const string UNCHECKED = 'unchecked';

    private const array VERDICTS = [self::ACCEPTED, self::REJECTED, self::SENSITIVE, self::SKIPPED, self::UNCHECKED];

    /**
     * @param array<string, bool|int|string> $observation значения схемы проекта; пусто у unchecked
     * @param string|null                    $note        пометка для модели; только у accepted
     */
    public function __construct(
        public string $id,
        public string $verdict,
        public array $observation = [],
        public ?string $note = null,
    ) {
        if (!\in_array($verdict, self::VERDICTS, true)) {
            throw new \InvalidArgumentException(\sprintf('Неизвестный вердикт фото «%s».', $verdict));
        }
        if ((self::ACCEPTED === $verdict) !== (null !== $note)) {
            throw new \InvalidArgumentException('Пометка есть только у принятого фото.');
        }
    }

    /**
     * @param list<Image> $images
     *
     * @return list<self>
     */
    public static function unchecked(array $images): array
    {
        return array_map(static fn (Image $image): self => new self($image->id, self::UNCHECKED), $images);
    }

    public function accepted(): bool
    {
        return self::ACCEPTED === $this->verdict;
    }

    /** @return array{id: string, verdict: string, observation?: array<string, bool|int|string>, note?: string} */
    public function toArray(): array
    {
        return ['id' => $this->id, 'verdict' => $this->verdict]
            + ([] === $this->observation ? [] : ['observation' => $this->observation])
            + (null === $this->note ? [] : ['note' => $this->note]);
    }

    /** Запись из истории; null — запись повреждена. */
    public static function fromArray(mixed $data): ?self
    {
        if (!\is_array($data) || !\is_string($data['id'] ?? null) || !\is_string($data['verdict'] ?? null)) {
            return null;
        }
        $observation = $data['observation'] ?? [];
        $note = $data['note'] ?? null;
        if (!\is_array($observation) || (null !== $note && !\is_string($note))
            || array_filter($observation, static fn (mixed $v, int|string $k): bool => !\is_string($k) || !\is_scalar($v) || \is_float($v), \ARRAY_FILTER_USE_BOTH)) {
            return null;
        }

        try {
            /** @var array<string, bool|int|string> $observation */
            return new self($data['id'], $data['verdict'], $observation, $note);
        } catch (\InvalidArgumentException) {
            return null;
        }
    }
}
