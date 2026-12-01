<?php

declare(strict_types=1);

namespace XDep\AiBundle\Tests\Support;

use XDep\AiBundle\Tool\ArgumentWidgetTool;
use XDep\AiBundle\Tool\AsAiTool;
use XDep\AiBundle\Tool\Widget;
use XDep\AiBundle\Turn\Subject;

#[AsAiTool(name: 'find_pickup_point', title: 'Пункты выдачи', description: 'Пункты выдачи на карте.', stage: 'Открываю карту', guests: true, parameters: [
    'type' => 'object', 'properties' => [
        'mode' => ['type' => 'string', 'enum' => ['city', 'nearest']],
        'city' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 64],
    ], 'required' => ['mode'], 'additionalProperties' => false,
])]
final class PublicPickupPointsTool implements ArgumentWidgetTool
{
    public array $userMessages = [];

    public function call(Subject $subject, array $arguments): Widget
    {
        $this->userMessages = $subject->userMessages();
        if ('city' === $arguments['mode'] && 'Северный' !== ($arguments['city'] ?? null)) {
            return Widget::needsInput('city');
        }

        return new Widget('pickup_points', $arguments);
    }

    public function show(Subject $subject): Widget
    {
        return new Widget('public_menu');
    }
}
