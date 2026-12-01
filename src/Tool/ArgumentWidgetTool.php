<?php

declare(strict_types=1);

namespace XDep\AiBundle\Tool;

use XDep\AiBundle\Turn\Subject;

/** Публичный инструмент, которому модель может передать параметры из объявленной схемы. */
interface ArgumentWidgetTool extends WidgetTool
{
    /** @param array<string, mixed> $arguments проверенные параметры модельного вызова */
    public function call(Subject $subject, array $arguments): Widget;
}
