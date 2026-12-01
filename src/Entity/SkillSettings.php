<?php

declare(strict_types=1);

namespace XDep\AiBundle\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * Версия настроек навыка. Строки только добавляются: действует версия с наибольшим номером,
 * прежние остаются, чтобы по журналу было видно, с какими настройками сделан вызов.
 */
#[ORM\Entity(readOnly: true)]
#[ORM\Table(name: 'xdep_ai_skill_settings')]
#[ORM\UniqueConstraint(name: 'xdep_ai_skill_settings_version', columns: ['skill', 'version'])]
class SkillSettings
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(type: Types::INTEGER)]
    public ?int $id = null;

    #[ORM\Column(length: 64)]
    public string $skill;

    #[ORM\Column(type: Types::INTEGER)]
    public int $version;

    #[ORM\Column(type: Types::TEXT)]
    public string $prompt;

    #[ORM\Column(length: 128)]
    public string $model;

    #[ORM\Column(name: 'max_tokens', type: Types::INTEGER)]
    public int $maxTokens;

    /** Лимиты навыка, JSON. Пусто — действуют лимиты из конфигурации. */
    #[ORM\Column(type: Types::TEXT, nullable: true)]
    public ?string $limits = null;

    /** Защита навыка (что делать при отказе классификатора), JSON. Пусто — действует конфигурация. */
    #[ORM\Column(type: Types::TEXT, nullable: true)]
    public ?string $protection = null;

    #[ORM\Column(name: 'created_at', type: Types::DATETIME_IMMUTABLE)]
    public \DateTimeImmutable $createdAt;

    #[ORM\Column(length: 128)]
    public string $author;
}
