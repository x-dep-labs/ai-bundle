<?php

declare(strict_types=1);

namespace XDep\AiBundle\Skill;

/** @internal */
final class InvalidSkillSetting extends \InvalidArgumentException
{
    public function __construct(public readonly string $field, string $message)
    {
        parent::__construct($message);
    }
}
