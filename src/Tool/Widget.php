<?php

declare(strict_types=1);

namespace XDep\AiBundle\Tool;

/**
 * Виджет — то, что инструмент показывает человеку: тип и данные для него.
 *
 * Виджет идёт только человеку. Модель не получает из него ничего: ни данных, ни их количества.
 */
final readonly class Widget
{
    /** Человек себя не назвал: вместо данных интерфейс показывает форму «представьтесь». */
    public const string SIGN_IN = 'sign_in';
    /** Данные сейчас показать нельзя: инструмент выключен или не сработал. */
    public const string UNAVAILABLE = 'unavailable';
    /** Внутренний исход публичного инструмента. В интерфейс не отправляется. */
    public const string NEEDS_INPUT = 'needs_input';

    public static function needsInput(string $field): self
    {
        return new self(self::NEEDS_INPUT, ['field' => $field]);
    }

    /**
     * @param string               $type     по типу интерфейс решает, как рисовать виджет
     * @param array<string, mixed> $data     данные для показа
     * @param string               $fallback что показать, если интерфейс такого типа не знает; без данных
     */
    public function __construct(
        public string $type,
        public array $data = [],
        public string $fallback = '',
        /** Инструмент уже предложил доступные альтернативы для этого запроса. */
        public bool $suggestHandoff = false,
        /**
         * Фраза над карточкой с конкретным значением из личных данных («К оплате 12 345 ₽»). Её готовит проект,
         * она идёт только человеку: в текст ответа, историю и события хода она не попадает.
         */
        public ?string $caption = null,
        /**
         * Выбор над карточкой, если из реплики неясно, о каком заказе речь: вопрос, варианты и выбранный.
         * Клик — прямой запрос к серверу без модели. Только для человека.
         *
         * @var array{fact: string, prompt: string, items: list<array{id: string, label: string}>, chosen: string|null}|null
         */
        public ?array $choices = null,
    ) {
        if ('' === $type) {
            throw new \InvalidArgumentException('У виджета должен быть тип.');
        }
    }
}
