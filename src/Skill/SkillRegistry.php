<?php

declare(strict_types=1);

namespace XDep\AiBundle\Skill;

use XDep\AiBundle\Guard\Limits;
use XDep\AiBundle\Guard\Protection;

/**
 * Список навыков, зарегистрированных в конфигурации проекта и модулей.
 */
final class SkillRegistry
{
    /** @var array<array-key, Skill> */
    private array $skills = [];

    /**
     * @param array<array-key, array{title: string, description: string, prompt: string, model: string, max_tokens: int, fallback: string, grounding?: array<array-key, string>, handoff?: string, tools?: array<array-key, string>, limits?: array<string, mixed>, texts?: array<string, string>, scope?: string, protection?: array<string, mixed>, small_talk_cache?: bool, quick_routing?: string, images?: array{inspector: string, model: string, max_per_message: int}|null}> $config
     * @param array<string, mixed>                                                                                                                                                                                                                                                                                                                                                                                                                                                   $limits     лимиты для всех навыков; навык может задать свои поверх
     * @param array<string, mixed>                                                                                                                                                                                                                                                                                                                                                                                                                                                   $protection защита для всех навыков; навык может задать свою поверх
     */
    public function __construct(array $config, array $limits = [], array $protection = [])
    {
        $defaults = Limits::fromArray($limits);
        $protectionDefaults = Protection::fromArray($protection);
        foreach ($config as $key => $skill) {
            $this->skills[$key] = new Skill(
                (string) $key, $skill['title'], $skill['description'], $skill['prompt'], $skill['model'], $skill['max_tokens'], $skill['fallback'],
                array_values($skill['grounding'] ?? []), $skill['handoff'] ?? Skill::HANDOFF_TEXT, array_values($skill['tools'] ?? []),
                Limits::fromArray($skill['limits'] ?? [], $defaults),
                array_intersect_key($skill['texts'] ?? [], Skill::TEXTS),
                trim((string) ($skill['scope'] ?? '')),
                Protection::fromArray($skill['protection'] ?? [], $protectionDefaults),
                $skill['small_talk_cache'] ?? false,
                $skill['quick_routing'] ?? 'off',
                $skill['images'] ?? null,
            );
        }
    }

    public function has(string $key): bool
    {
        return isset($this->skills[$key]);
    }

    public function get(string $key): Skill
    {
        return $this->skills[$key] ?? throw new \InvalidArgumentException(\sprintf('Навык «%s» не зарегистрирован.', $key));
    }

    /**
     * @return array<array-key, Skill>
     */
    public function all(): array
    {
        return $this->skills;
    }
}
