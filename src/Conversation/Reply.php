<?php

declare(strict_types=1);

namespace XDep\AiBundle\Conversation;

use XDep\AiBundle\Turn\TurnResult;

/** Итог хода через {@see Conversation}: ответ и сообщения, которые модуль записал (или пытался записать) в хранилище. */
final readonly class Reply
{
    /**
     * @param list<Message> $messages  сообщения хода в порядке записи
     * @param bool          $persisted false — хранилище не приняло запись; сообщения здесь, повторить запись может проект
     */
    public function __construct(
        public TurnResult $result,
        public array $messages,
        public bool $persisted,
    ) {
    }
}
