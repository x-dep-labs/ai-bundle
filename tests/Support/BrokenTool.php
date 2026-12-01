<?php

declare(strict_types=1);

namespace XDep\AiBundle\Tests\Support;

use XDep\AiBundle\Tool\AsAiTool;
use XDep\AiBundle\Tool\Widget;
use XDep\AiBundle\Tool\WidgetTool;
use XDep\AiBundle\Turn\Subject;

/**
 * Инструмент, который падает, и в тексте ошибки у него данные человека.
 */
#[AsAiTool(name: 'show_broken', title: 'Сломанный', description: 'Показать то, что не показывается.', stage: 'Пробую показать')]
final class BrokenTool implements WidgetTool
{
    public function show(Subject $subject): Widget
    {
        throw new \RuntimeException('Не найден клиент '.CardsTool::CANARY);
    }
}
