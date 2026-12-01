<?php

declare(strict_types=1);

namespace XDep\AiBundle\Skill;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\DBAL\Types\Types;
use Symfony\Component\Clock\ClockInterface;
use XDep\AiBundle\Entity\ChangeRecord;
use XDep\AiBundle\Gateway\ModelCatalog;
use XDep\AiBundle\Guard\Limits;
use XDep\AiBundle\Guard\Protection;
use XDep\AiBundle\State\AiSwitch;
use XDep\AiBundle\State\ChangeLog;

/**
 * Настройки навыков: чтение действующей версии и сохранение новой.
 *
 * Сохранение ничего не переписывает, а добавляет версию. Номер версии попадает в каждую строку журнала вызовов.
 */
final class SkillSettingsStore
{
    /**
     * Верхняя граница потолка ответа, которую можно задать в настройках.
     *
     * @internal служебный член модуля, проекту не нужен
     */
    public const int MAX_TOKENS_LIMIT = 4000;
    /** @internal служебный член модуля, проекту не нужен */
    public const int PROMPT_LIMIT = 20000;

    /** @internal служебный член модуля, проекту не нужен */
    public function __construct(
        private readonly Connection $db,
        private readonly ModelCatalog $models,
        private readonly ChangeLog $changes,
        private readonly ClockInterface $clock,
    ) {
    }

    public function current(Skill $skill): EffectiveSettings
    {
        $row = $this->db->fetchAssociative($this->latestSettings('version, prompt, model, max_tokens, limits, protection'), [$skill->key]);
        if (false === $row) {
            return new EffectiveSettings($skill->key, 0, $skill->prompt, $skill->model, $skill->maxTokens, $skill->limits, $skill->protection);
        }
        $limits = \is_string($row['limits']) ? json_decode($row['limits'], true) : null;
        $protection = \is_string($row['protection'] ?? null) ? json_decode($row['protection'], true) : null;

        return new EffectiveSettings(
            $skill->key, (int) $row['version'], (string) $row['prompt'], (string) $row['model'], (int) $row['max_tokens'],
            \is_array($limits) ? Limits::fromArray($limits, $skill->limits) : $skill->limits,
            \is_array($protection) ? Protection::fromArray($protection, $skill->protection) : $skill->protection,
        );
    }

    /**
     * @param array<array-key, Skill> $skills
     *
     * @return array<array-key, string> ключ навыка и чат-модель его действующей версии
     *
     * @internal служебный член модуля, проекту не нужен
     */
    public function currentModels(array $skills): array
    {
        if ([] === $skills) {
            return [];
        }
        $keys = array_keys($skills);
        // Используем то же сравнение ключей, что и current(), даже при регистронезависимой сортировке БД.
        $subqueries = array_fill(0, \count($keys), '('.$this->latestSettings('model').')');
        $models = $this->db->fetchNumeric(
            $this->db->getDatabasePlatform()->getDummySelectSQL(implode(', ', $subqueries)),
            array_map('strval', $keys),
        );
        $result = [];
        foreach ($keys as $index => $key) {
            $result[$key] = $models[$index] ?? $skills[$key]->model;
        }

        return $result;
    }

    private function latestSettings(string $columns): string
    {
        return $this->db->getDatabasePlatform()->modifyLimitQuery(
            'SELECT '.$columns.' FROM xdep_ai_skill_settings WHERE skill = ? ORDER BY version DESC',
            1,
        );
    }

    /** @internal */
    public static function revision(EffectiveSettings $settings): string
    {
        return hash('sha256', json_encode([
            $settings->skill, $settings->version, $settings->prompt, $settings->model, $settings->maxTokens,
            $settings->limits->toArray(), $settings->protection->toArray(),
        ], \JSON_THROW_ON_ERROR));
    }

    /**
     * @param array<string, mixed>|null $limits     лимиты навыка, ключи как в {@see Limits::TITLES}; null — оставить прежние
     * @param array<string, mixed>|null $protection защита навыка, ключи как в {@see Protection::TITLES}; null — оставить прежнюю
     *
     * @throws \InvalidArgumentException значения не прошли проверку; текст исключения можно показать человеку
     * @throws SkillSettingsConflict     форма была открыта на другой версии настроек
     *
     * @internal служебный член модуля, проекту не нужен
     */
    public function save(Skill $skill, string $prompt, string $model, int $maxTokens, string $reason, string $author, ?array $limits = null, ?array $protection = null, ?string $revision = null): EffectiveSettings
    {
        $prompt = trim($prompt);
        $reason = trim($reason);
        if ('' === $prompt || 1 === preg_match('/^\s*$/u', $prompt)) {
            throw new InvalidSkillSetting('prompt', 'Промпт не может быть пустым.');
        }
        if (mb_strlen($prompt) > self::PROMPT_LIMIT) {
            throw new InvalidSkillSetting('prompt', \sprintf('Промпт длиннее %d символов.', self::PROMPT_LIMIT));
        }
        if (!$this->models->allows($model, 'chat')) {
            throw new InvalidSkillSetting('model', 'Этой модели нет в списке проверенных чат-моделей.');
        }
        if ($maxTokens < 1 || $maxTokens > self::MAX_TOKENS_LIMIT) {
            throw new InvalidSkillSetting('max_tokens', \sprintf('Потолок ответа — от 1 до %d токенов.', self::MAX_TOKENS_LIMIT));
        }
        if ('' === $reason || 1 === preg_match('/^\s*$/u', $reason)) {
            throw new InvalidSkillSetting('reason', 'Укажите, зачем меняются настройки.');
        }

        $persist = function () use ($skill, $prompt, $model, $maxTokens, $reason, $author, $limits, $protection, $revision): EffectiveSettings {
            $current = $this->current($skill);
            if (null !== $revision && !hash_equals(self::revision($current), $revision)) {
                throw new SkillSettingsConflict('Настройки изменились, пока форма была открыта. В форме показана действующая версия.');
            }
            // Версии только добавляются. Одновременные записи после одной версии претендуют на один уникальный номер.
            $adminForm = null !== $revision;
            $next = new EffectiveSettings($skill->key, $current->version + 1, $prompt, $model, $maxTokens,
                Limits::fromArray($limits ?? [], $current->limits, rejectRounding: $adminForm),
                Protection::fromArray($protection ?? [], $current->protection, rejectRounding: $adminForm));

            return $this->db->transactional(function () use ($next, $reason, $author): EffectiveSettings {
                $this->db->insert('xdep_ai_skill_settings', [
                    'skill' => $next->skill,
                    'version' => $next->version,
                    'prompt' => $next->prompt,
                    'model' => $next->model,
                    'max_tokens' => $next->maxTokens,
                    'limits' => json_encode($next->limits->toArray(), \JSON_THROW_ON_ERROR),
                    'protection' => json_encode($next->protection->toArray(), \JSON_THROW_ON_ERROR),
                    'created_at' => $this->clock->now(),
                    'author' => mb_substr($author, 0, 128),
                ], ['created_at' => Types::DATETIME_IMMUTABLE]);
                $this->changes->add(AiSwitch::skillScope($next->skill), ChangeRecord::SETTINGS, \sprintf('Версия %d: %s', $next->version, $reason), $author);

                return $next;
            });
        };
        try {
            return $persist();
        } catch (UniqueConstraintViolationException $e) {
            if ($this->db->isTransactionActive()) {
                throw $e;
            }

            // После отката перечитываем настройки. Для формы исходная ревизия остаётся прежней.
            return $persist();
        }
    }
}
