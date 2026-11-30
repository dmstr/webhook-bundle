<?php

// file generated with AI assistance: Claude Code - 2026-11-30 21:46:11 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\Tests\Kernel;

use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\HttpKernel\KernelInterface;

/**
 * Schema and isolation of the test database (tests of the group
 * `database`).
 *
 * {@see self::migrate()} creates the schema once per PHPUnit process by
 * running all registered migrations (`doctrine:migrations:migrate`): those
 * of dmstr/api-configuration-bundle, dmstr/doctrine-audit-log-bundle and
 * this bundle's `Dmstr\Webhook\Migrations\*`, so the bundle migration is
 * exercised by every database test. Already executed migrations are
 * skipped, so a database reused between runs stays valid.
 * {@see self::recreateSchema()} empties the database completely, for the
 * test that runs the migrations on an empty database.
 *
 * Isolation: all database tests share one database and clean up their own
 * rows (slug prefixes); {@see self::purge()} empties every table the tests
 * write.
 *
 *     protected function setUp(): void
 *     {
 *         TestDatabase::migrate(static::bootKernel());
 *         static::ensureKernelShutdown();
 *     }
 */
final class TestDatabase
{
    /**
     * Tables the tests write. The schema and the migrations metadata stay;
     * TRUNCATE ... CASCADE takes care of the order.
     */
    public const array TABLES = [
        'webhook_event',
        'webhook_endpoint',
        'dmstr_log_entries',
        'dmstr_api_configuration',
    ];

    private static bool $migrated = false;

    public static function migrate(KernelInterface $kernel): void
    {
        if (self::$migrated) {
            return;
        }

        self::run($kernel);
        self::$migrated = true;
    }

    /**
     * Runs `doctrine:migrations:migrate` unconditionally and returns its
     * output; throws when the command fails.
     */
    public static function run(KernelInterface $kernel): string
    {
        $application = new Application($kernel);
        $application->setAutoExit(false);
        $output = new BufferedOutput();

        $exitCode = $application->run(new ArrayInput([
            'command' => 'doctrine:migrations:migrate',
            '--no-interaction' => true,
            '--allow-no-migration' => true,
        ]), $output);

        $display = $output->fetch();
        if (0 !== $exitCode) {
            throw new \RuntimeException('Running the migrations failed: '.$display);
        }

        return $display;
    }

    /**
     * Drops and recreates the schema `public` (every table, sequence and
     * the migrations metadata). Refuses to run unless the database name
     * ends with `_test`, so a misconfigured `DATABASE_URL` never empties a
     * real database. The next {@see self::migrate()} runs the migrations
     * again.
     */
    public static function recreateSchema(Connection $connection): void
    {
        $database = (string) $connection->fetchOne('SELECT current_database()');
        if (!str_ends_with($database, '_test')) {
            throw new \LogicException(\sprintf('Refusing to drop the schema of the database "%s": its name does not end with "_test".', $database));
        }

        $connection->executeStatement('DROP SCHEMA public CASCADE');
        $connection->executeStatement('CREATE SCHEMA public');
        self::$migrated = false;
    }

    /**
     * Deletes every row of {@see self::TABLES} in one statement. Tables that
     * do not exist are skipped.
     */
    public static function purge(Connection $connection): void
    {
        $existing = array_values(array_filter(
            self::TABLES,
            static fn (string $table): bool => null !== $connection->fetchOne('SELECT to_regclass(:table)::text', ['table' => $table]),
        ));
        if ([] === $existing) {
            return;
        }

        $connection->executeStatement('TRUNCATE TABLE '.implode(', ', array_map($connection->quoteIdentifier(...), $existing)).' CASCADE');
    }

    public static function connection(KernelInterface $kernel): Connection
    {
        $connection = $kernel->getContainer()->get('test.service_container')->get('doctrine.dbal.default_connection');
        if (!$connection instanceof Connection) {
            throw new \LogicException('The container holds no DBAL connection.');
        }

        return $connection;
    }
}
