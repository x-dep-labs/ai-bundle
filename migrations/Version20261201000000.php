<?php

declare(strict_types=1);

namespace XDep\AiBundle\Migrations;

use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\DBAL\Types\Types;
use Doctrine\Migrations\AbstractMigration;

/**
 * Таблицы ИИ-ядра версии 2.0: журнал вызовов, рубильник, настройки навыков и их история, бюджет, дневные итоги,
 * сбросы нарушений, переписка (для conversation_store: doctrine). Поддерживаются MySQL 8 (рабочая база) и SQLite (тесты).
 */
final class Version20261201000000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'x-dep/ai-bundle 2.0: таблицы ядра';
    }

    public function up(Schema $schema): void
    {
        $platform = $this->connection->getDatabasePlatform();
        $this->abortIf(
            !$platform instanceof AbstractMySQLPlatform && !$platform instanceof SQLitePlatform,
            'x-dep/ai-bundle поддерживает MySQL 8 (и SQLite для тестов). Платформа '.$platform::class.' не поддерживается.',
        );

        // журнал вызовов, рубильник, настройки навыков
        $call = $schema->createTable('xdep_ai_call');
        $call->addColumn('id', Types::BIGINT, ['autoincrement' => true]);
        $call->addColumn('created_at', Types::DATETIME_IMMUTABLE);
        $call->addColumn('turn_id', Types::STRING, ['length' => 36]);
        $call->addColumn('skill', Types::STRING, ['length' => 64]);
        $call->addColumn('role', Types::STRING, ['length' => 32]);
        $call->addColumn('model', Types::STRING, ['length' => 128]);
        $call->addColumn('model_used', Types::STRING, ['length' => 128, 'notnull' => false]);
        $call->addColumn('attempt', Types::SMALLINT);
        $call->addColumn('outcome', Types::STRING, ['length' => 16]);
        $call->addColumn('reason', Types::STRING, ['length' => 64, 'notnull' => false]);
        $call->addColumn('http_status', Types::SMALLINT, ['notnull' => false]);
        $call->addColumn('error_type', Types::STRING, ['length' => 64, 'notnull' => false]);
        $call->addColumn('request_id', Types::STRING, ['length' => 64, 'notnull' => false]);
        $call->addColumn('finish_reason', Types::STRING, ['length' => 32, 'notnull' => false]);
        $call->addColumn('prompt_tokens', Types::INTEGER);
        $call->addColumn('completion_tokens', Types::INTEGER);
        $call->addColumn('cached_tokens', Types::INTEGER);
        $call->addColumn('reasoning_tokens', Types::INTEGER);
        $call->addColumn('cost_micro_rub', Types::BIGINT);
        $call->addColumn('cost_pending', Types::BOOLEAN);
        $call->addColumn('duration_ms', Types::INTEGER);
        $call->addColumn('first_token_ms', Types::INTEGER, ['notnull' => false]);
        $call->addColumn('provider', Types::STRING, ['length' => 64, 'notnull' => false]);
        $call->addColumn('max_tokens', Types::INTEGER);
        $call->addColumn('tools_count', Types::SMALLINT);
        $call->addColumn('settings_version', Types::INTEGER);
        $call->addColumn('subject', Types::STRING, ['length' => 64, 'notnull' => false]);
        $call->setPrimaryKey(['id']);
        $call->addIndex(['skill', 'created_at'], 'xdep_ai_call_skill_time');
        $call->addIndex(['turn_id'], 'xdep_ai_call_turn');
        $call->addIndex(['created_at'], 'xdep_ai_call_time');

        $switch = $schema->createTable('xdep_ai_switch');
        $switch->addColumn('scope', Types::STRING, ['length' => 80]);
        $switch->addColumn('enabled', Types::BOOLEAN);
        $switch->addColumn('reason', Types::STRING, ['length' => 500]);
        $switch->addColumn('changed_by', Types::STRING, ['length' => 128]);
        $switch->addColumn('changed_at', Types::DATETIME_IMMUTABLE);
        $switch->setPrimaryKey(['scope']);

        $settings = $schema->createTable('xdep_ai_skill_settings');
        $settings->addColumn('id', Types::INTEGER, ['autoincrement' => true]);
        $settings->addColumn('skill', Types::STRING, ['length' => 64]);
        $settings->addColumn('version', Types::INTEGER);
        $settings->addColumn('prompt', Types::TEXT);
        $settings->addColumn('model', Types::STRING, ['length' => 128]);
        $settings->addColumn('max_tokens', Types::INTEGER);
        $settings->addColumn('created_at', Types::DATETIME_IMMUTABLE);
        $settings->addColumn('author', Types::STRING, ['length' => 128]);
        $settings->setPrimaryKey(['id']);
        $settings->addUniqueIndex(['skill', 'version'], 'xdep_ai_skill_settings_version');

        $change = $schema->createTable('xdep_ai_change');
        $change->addColumn('id', Types::INTEGER, ['autoincrement' => true]);
        $change->addColumn('created_at', Types::DATETIME_IMMUTABLE);
        $change->addColumn('author', Types::STRING, ['length' => 128]);
        $change->addColumn('scope', Types::STRING, ['length' => 80]);
        $change->addColumn('action', Types::STRING, ['length' => 16]);
        $change->addColumn('reason', Types::STRING, ['length' => 500]);
        $change->setPrimaryKey(['id']);
        $change->addIndex(['created_at'], 'xdep_ai_change_time');

        // резерв бюджета, лимиты, решения классификатора
        $call = $schema->getTable('xdep_ai_call');
        $call->addColumn('reserved_micro_rub', Types::BIGINT, ['default' => 0]);
        $call->addColumn('caller', Types::STRING, ['length' => 8, 'default' => 'person']);
        $call->addColumn('verdict', Types::STRING, ['length' => 16, 'notnull' => false]);
        $call->addColumn('enforced', Types::BOOLEAN, ['default' => false]);
        $call->addColumn('scores', Types::STRING, ['length' => 160, 'notnull' => false]);
        $call->addIndex(['subject', 'created_at'], 'xdep_ai_call_subject_time');

        $schema->getTable('xdep_ai_skill_settings')->addColumn('limits', Types::TEXT, ['notnull' => false]);

        $budget = $schema->createTable('xdep_ai_budget');
        $budget->addColumn('id', Types::SMALLINT);
        $budget->addColumn('day_micro_rub', Types::BIGINT, ['notnull' => false]);
        $budget->addColumn('week_micro_rub', Types::BIGINT, ['notnull' => false]);
        $budget->addColumn('month_micro_rub', Types::BIGINT, ['notnull' => false]);
        $budget->addColumn('guests_day_micro_rub', Types::BIGINT, ['notnull' => false]);
        $budget->addColumn('warn_percent', Types::SMALLINT);
        $budget->addColumn('shares', Types::TEXT);
        $budget->addColumn('marks', Types::TEXT);
        $budget->addColumn('updated_at', Types::DATETIME_IMMUTABLE);
        $budget->addColumn('updated_by', Types::STRING, ['length' => 128]);
        $budget->setPrimaryKey(['id']);

        $day = $schema->createTable('xdep_ai_day');
        $day->addColumn('day', Types::STRING, ['length' => 10]);
        $day->addColumn('skill', Types::STRING, ['length' => 64]);
        $day->addColumn('caller', Types::STRING, ['length' => 8]);
        $day->addColumn('micro_rub', Types::BIGINT);
        $day->setPrimaryKey(['day', 'skill', 'caller']);

        // настройка защиты навыка, снятие блокировки
        $schema->getTable('xdep_ai_skill_settings')->addColumn('protection', Types::TEXT, ['notnull' => false]);

        $pardon = $schema->createTable('xdep_ai_pardon');
        $pardon->addColumn('id', Types::INTEGER, ['autoincrement' => true]);
        $pardon->addColumn('subject', Types::STRING, ['length' => 64]);
        $pardon->addColumn('created_at', Types::DATETIME_IMMUTABLE);
        $pardon->addColumn('author', Types::STRING, ['length' => 128]);
        $pardon->addColumn('reason', Types::STRING, ['length' => 500]);
        $pardon->setPrimaryKey(['id']);
        $pardon->addIndex(['subject', 'created_at'], 'xdep_ai_pardon_subject');

        // отсечка по порядку вызовов при сбросе нарушений
        $schema->getTable('xdep_ai_pardon')->addColumn('last_call_id', Types::BIGINT, ['notnull' => false]);

        // время последней фоновой сверки цены вызова
        $schema->getTable('xdep_ai_call')->addColumn('reconcile_attempted_at', Types::DATETIME_IMMUTABLE, ['notnull' => false]);

        // область видимости журнала провайдера на момент вызова
        $schema->getTable('xdep_ai_call')->addColumn('provider_context', Types::STRING, ['length' => 64, 'notnull' => false]);

        // Переписка для conversation_store: doctrine. Таблица создаётся всегда, пустая ничего не стоит.
        $message = $schema->createTable('xdep_ai_message');
        $message->addColumn('position', Types::BIGINT, ['autoincrement' => true]);
        $message->addColumn('id', Types::STRING, ['length' => 64]);
        $message->addColumn('conversation_id', Types::STRING, ['length' => 191]);
        $message->addColumn('role', Types::STRING, ['length' => 16]);
        $message->addColumn('body', Types::TEXT, ['length' => 16777215]);
        $message->addColumn('meta', Types::TEXT, ['notnull' => false, 'length' => 16777215]);
        $message->addColumn('created_at', Types::DATETIME_IMMUTABLE);
        $message->setPrimaryKey(['position']);
        $message->addUniqueIndex(['conversation_id', 'id'], 'xdep_ai_message_id');
        $message->addIndex(['conversation_id', 'position'], 'xdep_ai_message_conversation');
        $message->addIndex(['created_at'], 'xdep_ai_message_created');
    }

    public function down(Schema $schema): void
    {
        $schema->dropTable('xdep_ai_message');
        $schema->dropTable('xdep_ai_pardon');
        $schema->dropTable('xdep_ai_day');
        $schema->dropTable('xdep_ai_budget');
        $schema->dropTable('xdep_ai_change');
        $schema->dropTable('xdep_ai_skill_settings');
        $schema->dropTable('xdep_ai_switch');
        $schema->dropTable('xdep_ai_call');
    }
}
