<?php

declare(strict_types=1);

namespace XDep\AiBundle\Gateway;

use XDep\AiBundle\Skill\EffectiveSettings;

/**
 * Может ли навык сейчас отвечать? Проверка без сетевого вызова, резервирования денег и записи в журнал.
 *
 * @internal шов между частями модуля; проекту не нужен
 */
interface LocalReplyPolicy
{
    public function allowsLocalReply(ChatRequest $request, EffectiveSettings $settings): bool;
}
