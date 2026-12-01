<?php

declare(strict_types=1);

namespace XDep\AiBundle\Tests\Support;

use XDep\AiBundle\Gateway\CallListener;
use XDep\AiBundle\Tool\Widget;
use XDep\AiBundle\Turn\TurnListener;

/**
 * Слушатель для тестов: запоминает всё, что ему пришло, и умеет остановить вызов после заданного числа кусков.
 */
final class RecordingListener implements CallListener, TurnListener
{
    /** @var list<string> */
    public array $chunks = [];
    /** @var list<array{string, string}> */
    public array $stages = [];
    public int $asked = 0;
    /** @var list<array{string, Widget}> */
    public array $widgets = [];

    public function __construct(private readonly ?int $stopAfterChunks = null)
    {
    }

    public function stage(string $code, string $label): void
    {
        $this->stages[] = [$code, $label];
    }

    public function text(string $chunk): void
    {
        $this->chunks[] = $chunk;
    }

    public function widget(string $tool, Widget $widget): void
    {
        $this->widgets[] = [$tool, $widget];
    }

    public function keepGoing(): bool
    {
        ++$this->asked;

        return null === $this->stopAfterChunks || \count($this->chunks) < $this->stopAfterChunks;
    }

    public function all(): string
    {
        return implode('', $this->chunks);
    }
}
