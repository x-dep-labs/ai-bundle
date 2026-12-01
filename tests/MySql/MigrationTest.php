<?php

declare(strict_types=1);

namespace XDep\AiBundle\Tests\MySql;

use Doctrine\DBAL\Schema\Schema;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use XDep\AiBundle\Tests\Support\TestDatabase;

/** Миграция на настоящей MySQL: схема без расхождений, откат убирает всё, повторная установка проходит. */
#[Group('mysql')]
final class MigrationTest extends TestCase
{
    public function testUpDownUpLeavesExactlyTheMigrationSchema(): void
    {
        $db = TestDatabase::mysql();
        $expected = TestDatabase::schema($db);
        self::assertSame([], self::differences($db, $expected), 'После установки MySQL хранит ровно то, что описала миграция');

        $down = clone $expected;
        foreach (glob(\dirname(__DIR__, 2).'/migrations/Version*.php') ?: [] as $file) {
            $class = 'XDep\\AiBundle\\Migrations\\'.basename($file, '.php');
            (new $class($db, new NullLogger()))->down($down);
        }
        foreach ($db->getDatabasePlatform()->getAlterSchemaSQL($db->createSchemaManager()->createComparator()->compareSchemas($expected, $down)) as $sql) {
            $db->executeStatement($sql);
        }
        self::assertSame([], array_values(array_filter($db->createSchemaManager()->listTableNames(), static fn (string $t): bool => str_starts_with($t, 'xdep_ai_'))));

        $again = TestDatabase::mysql();
        self::assertSame([], self::differences($again, TestDatabase::schema($again)));
    }

    /** @return list<string> */
    private static function differences(\Doctrine\DBAL\Connection $db, Schema $expected): array
    {
        $actual = $db->createSchemaManager()->introspectSchema();
        foreach ($actual->getTables() as $table) {
            if (!str_starts_with($table->getName(), 'xdep_ai_')) {
                $actual->dropTable($table->getName());
            }
        }

        return $db->getDatabasePlatform()->getAlterSchemaSQL($db->createSchemaManager()->createComparator()->compareSchemas($actual, $expected));
    }
}
