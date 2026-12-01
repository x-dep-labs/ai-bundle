<?php

declare(strict_types=1);

namespace XDep\AiBundle\Tests\Support;

use XDep\AiBundle\Tool\AsAiTool;
use XDep\AiBundle\Tool\Widget;
use XDep\AiBundle\Tool\WidgetTool;
use XDep\AiBundle\Turn\Subject;

/**
 * Инструмент с данными человека. Значение-«канарейка» не должно появиться нигде, кроме виджета.
 */
#[AsAiTool(name: 'show_cards', title: 'Мои карты', description: 'Показать человеку его карты.', stage: 'Смотрю ваши карты')]
final class CardsTool implements WidgetTool
{
    public const string CANARY = 'КАНАРЕЙКА-7731-ЗАКАЗ';

    /** @var list<Subject> */
    public array $askedBy = [];

    public function show(Subject $subject): Widget
    {
        $this->askedBy[] = $subject;

        return new Widget('cards', ['owner' => $subject->id, 'number' => self::CANARY], 'Ваши карты — в личном кабинете.');
    }
}
