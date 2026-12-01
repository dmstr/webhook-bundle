<?php

// file generated with AI assistance: Claude Code - 2026-11-30 21:46:11 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\Tests\Integration\Migration;

use Dmstr\Webhook\Tests\Kernel\TestDatabase;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * All registered migrations on an empty database, in the order Doctrine
 * Migrations sorts them (see {@see MigrationOrderTest}): the run succeeds
 * only when `dmstr_api_configuration` exists before the foreign keys of
 * `webhook_endpoint` are created, so a wrong order fails here.
 *
 * Empties the test database (PostgreSQL: drops and recreates the schema
 * `public`; MySQL: drops every table; {@see TestDatabase::recreateSchema()},
 * only for a database whose name ends with `_test`) and leaves it migrated
 * and empty.
 *
 * Every migration of the bundle is recorded as executed on every platform,
 * including `Version20261201180000`, which changes nothing outside MySQL:
 * a skipped migration would stay pending.
 */
#[Group('database')]
final class MigrationTest extends KernelTestCase
{
    private const array MIGRATIONS = [
        'Dmstr\\Webhook\\Migrations\\Version20261127220000',
        'Dmstr\\Webhook\\Migrations\\Version20261201180000',
    ];

    public function testMigrationsRunOnAnEmptyDatabaseInBundleOrder(): void
    {
        $kernel = self::bootKernel();
        $connection = TestDatabase::connection($kernel);
        TestDatabase::recreateSchema($connection);
        self::assertSame([], $connection->createSchemaManager()->listTableNames());

        TestDatabase::migrate($kernel);

        $executed = $connection->fetchFirstColumn('SELECT version FROM doctrine_migration_versions ORDER BY version');
        foreach (self::MIGRATIONS as $migration) {
            self::assertContains($migration, $executed);
        }
        self::assertNotSame([], array_filter($executed, static fn (string $version): bool => str_starts_with($version, 'Dmstr\\ApiConfiguration\\Migrations\\')));
        self::assertTrue($connection->createSchemaManager()->tablesExist(['dmstr_api_configuration', 'webhook_endpoint', 'webhook_event']));

        self::assertSame([
            ['flowable_connection_id', 'dmstr_api_configuration', 'SET NULL'],
            ['reply_connection_id', 'dmstr_api_configuration', 'SET NULL'],
        ], self::foreignKeys($connection, 'webhook_endpoint'));
        self::assertSame([
            ['endpoint_id', 'webhook_endpoint', 'CASCADE'],
        ], self::foreignKeys($connection, 'webhook_event'));
    }

    /**
     * @return list<array{string, string, string}> local column, foreign table, ON DELETE action
     */
    private static function foreignKeys(Connection $connection, string $table): array
    {
        $keys = [];
        foreach ($connection->createSchemaManager()->listTableForeignKeys($table) as $key) {
            $keys[] = [implode(',', $key->getLocalColumns()), $key->getForeignTableName(), (string) $key->onDelete()];
        }
        sort($keys);

        return $keys;
    }
}
