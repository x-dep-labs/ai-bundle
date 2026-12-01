<?php

declare(strict_types=1);

namespace XDep\AiBundle\State;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Types\Types;
use Symfony\Component\Clock\ClockInterface;

/**
 * Журнал переключений и смены настроек: кто, когда, что и по какой причине.
 */
final class ChangeLog
{
    public function __construct(
        private readonly Connection $db,
        private readonly ClockInterface $clock,
    ) {
    }

    public function add(string $scope, string $action, string $reason, string $author): void
    {
        $this->db->insert('xdep_ai_change', [
            'created_at' => $this->clock->now(),
            'author' => mb_substr($author, 0, 128),
            'scope' => mb_substr($scope, 0, 80),
            'action' => $action,
            'reason' => mb_substr($reason, 0, 500),
        ], ['created_at' => Types::DATETIME_IMMUTABLE]);
    }
}
