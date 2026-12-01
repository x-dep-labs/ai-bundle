<?php

declare(strict_types=1);

namespace XDep\AiBundle\Tests\Support;

use XDep\AiBundle\Grounding\Evidence;
use XDep\AiBundle\Grounding\GroundingProvider;
use XDep\AiBundle\Grounding\GroundingQuery;

/**
 * Поставщик сведений для тестов: отдаёт заданный список и запоминает, о чём его спросили.
 */
final class FixedGrounding implements GroundingProvider
{
    /** @var list<GroundingQuery> */
    public array $queries = [];

    /**
     * @param list<Evidence> $evidence
     */
    public function __construct(private readonly array $evidence, private readonly ?\Throwable $failure = null)
    {
    }

    public function key(): string
    {
        return 'knowledge';
    }

    public function stage(): string
    {
        return 'Ищу в базе знаний';
    }

    public function find(GroundingQuery $query): array
    {
        $this->queries[] = $query;
        if (null !== $this->failure) {
            throw $this->failure;
        }

        return $this->evidence;
    }
}
