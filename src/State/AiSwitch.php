<?php

declare(strict_types=1);

namespace XDep\AiBundle\State;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\RetryableException;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\DBAL\Types\Types;
use Symfony\Component\Clock\ClockInterface;
use XDep\AiBundle\Entity\ChangeRecord;
use XDep\AiBundle\Gateway\CallRefused;

/**
 * Рубильник: общий и по навыкам.
 *
 * Положение каждый раз читается из базы и нигде не запоминается: шлюз спрашивает его
 * перед каждым обращением к провайдеру, и выключение действует на следующий же вызов.
 */
final class AiSwitch
{
    public const string AI = 'ai';

    public function __construct(
        private readonly Connection $db,
        private readonly ChangeLog $changes,
        private readonly ClockInterface $clock,
    ) {
    }

    public static function skillScope(string $skill): string
    {
        return 'skill:'.$skill;
    }

    /**
     * Причина отказа для вызова от имени навыка; null — вызов разрешён.
     */
    public function refusalFor(string $skill): ?string
    {
        $state = $this->db->fetchAllKeyValue(
            'SELECT scope, enabled FROM xdep_ai_switch WHERE scope IN (?, ?)',
            [self::AI, self::skillScope($skill)],
        );

        if (\array_key_exists(self::AI, $state) && !$this->isOn($state[self::AI])) {
            return CallRefused::AI_OFF;
        }
        if (\array_key_exists(self::skillScope($skill), $state) && !$this->isOn($state[self::skillScope($skill)])) {
            return CallRefused::SKILL_OFF;
        }

        return null;
    }

    public function isEnabled(string $scope): bool
    {
        $row = $this->db->fetchAssociative('SELECT enabled FROM xdep_ai_switch WHERE scope = ?', [$scope]);

        return false === $row || $this->isOn($row['enabled']);
    }

    /**
     * @param string $reason причина обязательна: без неё переключение не выполняется
     */
    public function set(string $scope, bool $enabled, string $reason, string $author): void
    {
        $reason = self::validatedReason($reason);

        $this->db->transactional(function () use ($scope, $enabled, $reason, $author): void {
            $this->db->delete('xdep_ai_switch', ['scope' => $scope]);
            $this->db->insert('xdep_ai_switch', [
                'scope' => $scope,
                'enabled' => $enabled,
                'reason' => mb_substr($reason, 0, 500),
                'changed_by' => mb_substr($author, 0, 128),
                'changed_at' => $this->clock->now(),
            ], ['enabled' => Types::BOOLEAN, 'changed_at' => Types::DATETIME_IMMUTABLE]);
            $this->changes->add($scope, $enabled ? ChangeRecord::SWITCHED_ON : ChangeRecord::SWITCHED_OFF, $reason, $author);
        });
    }

    /**
     * Возвращает false, если желаемое состояние уже действует.
     *
     * @internal служебный член модуля, проекту не нужен
     */
    public function setIfChanged(string $scope, bool $enabled, string $reason, string $author): bool
    {
        $reason = self::validatedReason($reason);
        $values = [
            'enabled' => $enabled,
            'reason' => mb_substr($reason, 0, 500),
            'changed_by' => mb_substr($author, 0, 128),
            'changed_at' => $this->clock->now(),
        ];
        $types = ['enabled' => Types::BOOLEAN, 'changed_at' => Types::DATETIME_IMMUTABLE];
        $apply = function () use ($scope, $enabled, $reason, $author, $values, $types): bool {
            $updated = $this->db->update(
                'xdep_ai_switch', $values, ['scope' => $scope, 'enabled' => !$enabled], $types,
            );

            if (0 === (int) $updated) {
                if ($enabled || !$this->isEnabled($scope)) {
                    return false;
                }
                // Отсутствующая строка означает, что ручной паузы нет.
                $this->db->insert('xdep_ai_switch', ['scope' => $scope] + $values, $types);
            }

            $this->changes->add($scope, $enabled ? ChangeRecord::SWITCHED_ON : ChangeRecord::SWITCHED_OFF, $reason, $author);

            return true;
        };

        try {
            return $this->db->transactional($apply);
        } catch (UniqueConstraintViolationException|RetryableException) {
            // Другой запрос мог создать строку первой паузы. Повторяем с её актуальным состоянием.
            return $this->db->transactional($apply);
        }
    }

    private static function validatedReason(string $reason): string
    {
        $reason = trim($reason);
        $reason = preg_replace('/^[\s\p{Z}]+|[\s\p{Z}]+$/u', '', $reason) ?? $reason;
        if ('' === $reason) {
            throw new \InvalidArgumentException('Укажите причину переключения.');
        }

        return $reason;
    }

    private function isOn(mixed $stored): bool
    {
        return (bool) $this->db->convertToPHPValue($stored, Types::BOOLEAN);
    }
}
