<?php

declare(strict_types=1);

namespace XDep\AiBundle\Grounding;

/**
 * Что ищет ход: сообщение человека и то, о чём он спрашивал раньше.
 */
final readonly class GroundingQuery
{
    /**
     * @param list<string> $previous прежние сообщения человека, от последнего к более ранним. По ним понятно,
     *                               о чём уточняющий вопрос вроде «а если я его потеряю?»
     * @param string|null  $subject  внутренний номер субъекта диалога, без персональных данных
     */
    public function __construct(
        public string $skill,
        public string $text,
        public array $previous = [],
        public ?string $subject = null,
        /** @var list<string> источники, данные которых в этом ходе выдаёт предложенный модели инструмент */
        public array $toolSources = [],
    ) {
    }
}
