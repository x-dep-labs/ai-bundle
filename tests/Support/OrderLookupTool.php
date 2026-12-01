<?php

declare(strict_types=1);

namespace XDep\AiBundle\Tests\Support;

use XDep\AiBundle\Tool\ArgumentWidgetTool;
use XDep\AiBundle\Tool\AsAiTool;
use XDep\AiBundle\Tool\Widget;
use XDep\AiBundle\Turn\Subject;

/**
 * Приём «инструмент с параметрами для узнанного клиента»: инструмент объявлен для гостей (иначе модуль не принимает
 * параметры), поэтому сам проверяет, кто спрашивает. Гостю — форма «представьтесь», узнанному — карточка.
 */
#[AsAiTool(name: 'find_order', title: 'Заказ по номеру', description: 'Показать клиенту его заказ по номеру.', stage: 'Ищу заказ', guests: true, parameters: [
    'type' => 'object', 'properties' => [
        'order' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 32],
    ], 'required' => ['order'], 'additionalProperties' => false,
])]
final class OrderLookupTool implements ArgumentWidgetTool
{
    public const string CANARY = 'ЗАКАЗ-КАНАРЕЙКА-4417';

    /** @var list<Subject> */
    public array $askedBy = [];

    public function call(Subject $subject, array $arguments): Widget
    {
        $this->askedBy[] = $subject;
        if (!$subject->known()) {
            return new Widget(Widget::SIGN_IN, ['tool' => 'find_order', 'title' => 'Заказ по номеру'], 'Чтобы увидеть заказ, представьтесь.');
        }

        return new Widget('order', ['owner' => $subject->id, 'order' => $arguments['order'], 'total' => self::CANARY]);
    }

    public function show(Subject $subject): Widget
    {
        return new Widget('order_menu');
    }
}
