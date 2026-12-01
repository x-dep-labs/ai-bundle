<?php

declare(strict_types=1);

namespace XDep\AiBundle\Tests\Support;

use XDep\AiBundle\Tool\AsAiTool;
use XDep\AiBundle\Tool\Widget;
use XDep\AiBundle\Tool\WidgetTool;
use XDep\AiBundle\Turn\Subject;

/**
 * Инструмент без данных о человеке: его виджет можно показать и тому, кто себя не назвал.
 */
#[AsAiTool(name: 'show_news', title: 'Новости', description: 'Показать новости.', stage: 'Смотрю новости', guests: true)]
final class NewsTool implements WidgetTool
{
    public function show(Subject $subject): Widget
    {
        return new Widget('news', ['items' => ['Открылся пункт выдачи']]);
    }
}
