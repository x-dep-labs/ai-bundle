<?php

declare(strict_types=1);

namespace XDep\AiBundle\Image;

use XDep\AiBundle\Gateway\CallRefused;
use XDep\AiBundle\Gateway\ChatResponse;

/**
 * Итог осмотра фото одной реплики.
 *
 * @internal
 */
final readonly class InspectionResult
{
    public const string OK = 'ok';
    public const string REFUSED = 'refused';
    public const string FAILED = 'failed';
    public const string BLOCKED = 'blocked';
    public const string CANCELLED = 'cancelled';

    /**
     * @param string          $text текст отказа для человека; пустой у failed, blocked и cancelled
     * @param list<SeenImage> $seen
     */
    public function __construct(
        public string $outcome,
        public ?string $reason,
        public string $text,
        public array $seen,
        public ?CallRefused $refused = null,
        public ?ChatResponse $response = null,
    ) {
    }
}
