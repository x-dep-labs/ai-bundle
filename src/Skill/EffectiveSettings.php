<?php

declare(strict_types=1);

namespace XDep\AiBundle\Skill;

use XDep\AiBundle\Guard\Limits;
use XDep\AiBundle\Guard\Protection;

/**
 * Настройки навыка, действующие сейчас. Проекту доступны номер версии, модель и лимит длины сообщения; остальное — служебное.
 */
final readonly class EffectiveSettings
{
    /** @internal служебный член модуля, проекту не нужен */
    public function __construct(
        /** @internal служебный член модуля, проекту не нужен */
        public string $skill,
        /** Номер версии; ноль — в настройках ничего не сохраняли, действуют значения из конфигурации. */
        public int $version,
        /** @internal служебный член модуля, проекту не нужен */
        public string $prompt,
        /** Модель, заданная в настройках этой версии. */
        public string $model,
        /** @internal служебный член модуля, проекту не нужен */
        public int $maxTokens,
        /** Лимиты навыка; проекту доступна длина сообщения. */
        public Limits $limits = new Limits(),
        /** @internal служебный член модуля, проекту не нужен */
        public Protection $protection = new Protection(),
    ) {
    }
}
