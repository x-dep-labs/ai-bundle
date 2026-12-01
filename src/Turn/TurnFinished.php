<?php

declare(strict_types=1);

namespace XDep\AiBundle\Turn;

/**
 * Ход закончен: модель ответила, ход ушёл специалисту или сорвался.
 *
 * Событие уходит после того, как человек получил ответ. Ошибка в подписчике на ход не влияет.
 */
final readonly class TurnFinished
{
    /**
     * @param TurnResult  $result   итог без данных виджетов и без тела запроса к провайдеру (`response->payload` пуст): только имена инструментов и исходы
     * @param string      $userText сообщение человека; форматные данные в нём уже заменены метками ({@see \XDep\AiBundle\Guard\Masker}), имена и адреса остаются. Подписчик, который его сохраняет, отвечает за срок хранения
     * @param string|null $subject  обезличенная метка собеседника
     */
    public function __construct(
        public TurnResult $result,
        public string $userText,
        public ?string $subject = null,
    ) {
    }
}
