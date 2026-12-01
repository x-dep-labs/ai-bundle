<?php

declare(strict_types=1);

namespace XDep\AiBundle\Tool;

/**
 * Публичный виджет, внутри которого человек может изменить выбор.
 * В истории хранится только data['selection'] — разрешённый инструментом результат выбора.
 */
interface SelectableWidgetTool extends WidgetTool
{
    /** Стабильный ключ для выбора в метаданных ответа. */
    public function selectionKey(): string;

    /**
     * @param array<string, mixed> $input поля формы виджета
     *
     * @return array<string, mixed> выбор: уходит инструменту контекстом и хранится в data['selection']
     *
     * @throws \DomainException некорректные поля формы
     */
    public function select(array $input): array;

    /**
     * Выбор хранится на сервере. Только эта публичная подсказка может уйти модели.
     *
     * @param array<string, mixed> $selection
     */
    public function publicHint(array $selection): string;
}
