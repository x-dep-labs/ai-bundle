<?php

declare(strict_types=1);

namespace XDep\AiBundle\Image;

use XDep\AiBundle\Gateway\CallListener;
use XDep\AiBundle\Turn\TurnListener;

/**
 * Слушатель вызова осмотра: ответ модели (JSON) человеку не показывается, а «Стоп» по-прежнему работает.
 *
 * @internal
 */
final readonly class SilentCallListener implements CallListener
{
    public function __construct(private TurnListener $listener)
    {
    }

    public function text(string $chunk): void
    {
    }

    public function keepGoing(): bool
    {
        return $this->listener->keepGoing();
    }
}
