<?php

declare(strict_types=1);

namespace XDep\AiBundle\Tests\Support;

/** Быстрые действия выдуманного сервиса: в модуле своих нет, их задаёт проект. */
final class QuickActions
{
    public const array SAMPLE = [
        'balance' => ['tool' => 'show_my_balance', 'arguments' => [], 'when' => 'Достаточно показать личный баланс клиента. Ничего больше объяснять или выяснять не требуется.', 'hint_as' => null],
        'nearest' => ['tool' => 'open_pickup_points', 'arguments' => ['mode' => 'nearest'], 'when' => 'Клиент хочет найти ближайший к нему пункт выдачи. Достаточно предложить выбор геопозиции.', 'hint_as' => 'last_map'],
    ];
}
