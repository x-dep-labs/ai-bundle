<?php

declare(strict_types=1);

namespace XDep\AiBundle\Guard;

use XDep\AiBundle\Gateway\CallListener;

/**
 * Придерживает текст чат-модели, пока классификатор не сказал «всё в порядке».
 *
 * Стоит между шлюзом и слушателем хода. При отказе останавливает чат-модель, и накопленного человек не увидит.
 */
final class HeldListener implements CallListener
{
    private string $held = '';

    public function __construct(private readonly Screening $screening, private readonly CallListener $inner)
    {
    }

    public function text(string $chunk): void
    {
        $this->held .= $chunk;
        $this->release();
    }

    public function keepGoing(): bool
    {
        $this->release();

        return !$this->screening->refused() && $this->inner->keepGoing();
    }

    /**
     * Отдаёт накопленное дальше, если решение уже есть и оно «всё в порядке».
     */
    public function release(): void
    {
        if ('' !== $this->held && Classifier::OK === $this->screening->verdict()) {
            [$text, $this->held] = [$this->held, ''];
            $this->inner->text($text);
        }
    }
}
