<?php

declare(strict_types=1);

namespace XDep\AiBundle\Grounding;

/**
 * Одно сведение, по которому модели разрешено отвечать: фрагмент базы знаний, факт от инструмента.
 */
final readonly class Evidence
{
    /**
     * @param string               $ref   постоянный адрес сведения у поставщика, например «articles:12#0»
     * @param string               $title короткое название для человека: в подписи «Источники» и в разборе хода
     * @param string               $text  текст, который уйдёт модели. Персональных данных здесь быть не должно
     * @param array<string, mixed> $meta  подробности поставщика для разбора хода: вес, совпавшие слова
     */
    public function __construct(
        public string $ref,
        public string $title,
        public string $text,
        public ?string $url = null,
        public array $meta = [],
    ) {
    }
}
