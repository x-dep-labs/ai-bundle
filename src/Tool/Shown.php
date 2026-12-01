<?php

declare(strict_types=1);

namespace XDep\AiBundle\Tool;

/**
 * Что получилось из вызова инструмента в ходе: какой инструмент и какой виджет ушёл человеку.
 */
final readonly class Shown
{
    /** Человек увидел данные. */
    public const string SHOWN = 'shown';
    /** Человеку предложено представиться. */
    public const string SIGN_IN = 'sign_in';
    /** Показать не удалось. */
    public const string UNAVAILABLE = 'unavailable';

    public function __construct(
        public string $tool,
        public Widget $widget,
        /** @var array<string, mixed> Проверенные аргументы модельного вызова публичного инструмента. */
        public array $arguments = [],
    ) {
    }

    /**
     * Исход без данных. Его вместе с именем инструмента хранит тот, кто ведёт историю диалога:
     * по этой паре модуль напоминает модели, что было показано, а интерфейс собирает виджет заново.
     */
    public function outcome(): string
    {
        return match ($this->widget->type) {
            Widget::SIGN_IN => self::SIGN_IN,
            Widget::UNAVAILABLE => self::UNAVAILABLE,
            default => self::SHOWN,
        };
    }

    /**
     * То же без данных виджета — для подписчиков и записей, которым данные человека не нужны.
     *
     * @internal служебный член модуля, проекту не нужен
     */
    public function withoutData(): self
    {
        return new self($this->tool, new Widget($this->widget->type));
    }
}
