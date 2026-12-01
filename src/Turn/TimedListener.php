<?php

declare(strict_types=1);

namespace XDep\AiBundle\Turn;

use XDep\AiBundle\Tool\Widget;

/**
 * Обёртка над слушателем хода: замечает, когда человек увидел первое слово или виджет, и заменяет отсутствующего слушателя.
 *
 * @internal
 */
final class TimedListener implements TurnListener
{
    private readonly float $startedAt;
    private ?float $firstTextAt = null;

    public function __construct(private readonly ?TurnListener $inner)
    {
        $this->startedAt = microtime(true);
    }

    public function stage(string $code, string $label): void
    {
        $this->inner?->stage($code, $label);
    }

    public function text(string $chunk): void
    {
        $this->firstTextAt ??= microtime(true);
        $this->inner?->text($chunk);
    }

    public function widget(string $tool, Widget $widget): void
    {
        $this->firstTextAt ??= microtime(true);
        $this->inner?->widget($tool, $widget);
    }

    public function keepGoing(): bool
    {
        return $this->inner?->keepGoing() ?? true;
    }

    public function firstTextMs(): ?int
    {
        return null === $this->firstTextAt ? null : (int) round(($this->firstTextAt - $this->startedAt) * 1000);
    }
}
