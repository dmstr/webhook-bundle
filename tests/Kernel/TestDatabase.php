<?php

// file generated with AI assistance: Claude Code - 2026-11-30 21:46:11 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\Tests\Kernel;

use Dmstr\Webhook\Entity\WebhookEndpoint;
use Dmstr\Webhook\Entity\WebhookEvent;
use Dmstr\Webhook\Entity\WebhookRoute;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Types\Types;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\HttpKernel\KernelInterface;
use Symfony\Component\Uid\Uuid;

/**
 * Schema, isolation and rows of the test database (tests of the group
 * `database`), on PostgreSQL and MySQL alike.
 *
 * {@see self::migrate()} creates the schema once per PHPUnit process by
 * running all registered migrations (`doctrine:migrations:migrate`): those
 * of dmstr/api-configuration-bundle, dmstr/doctrine-audit-log-bundle and
 * this bundle's `Dmstr\Webhook\Migrations\*`, so the bundle migrations are
 * exercised by every database test. Already executed migrations are
 * skipped, so a database reused between runs stays valid.
 * {@see self::recreateSchema()} empties the database completely, for the
 * test that runs the migrations on an empty database.
 *
 * Isolation: all database tests share one database and clean up their own
 * rows (slug prefixes, {@see self::removeEndpoints()}); {@see self::purge()}
 * empties every table the tests write.
 *
 * Portability: the `uuid` columns are native UUIDs on PostgreSQL and
 * BINARY(16) on MySQL. Bind a UUID with the type `uuid`
 * (`[$id], ['uuid']`) and convert a fetched one with {@see self::uuid()};
 * never cast or compare ids as text in SQL.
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
     * Tables the tests write, children before parents ({@see self::purge()}
     * deletes in this order). The schema and the migrations metadata stay.
     */
    public const array TABLES = [
        'webhook_event',
        'webhook_route',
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
     * output; throws when the command fails. With $version (a migration
     * class name) it migrates up or down to that version, as the command's
     * argument does; it does not mark the schema as migrated.
     */
    public static function run(KernelInterface $kernel, ?string $version = null): string
    {
        $application = new Application($kernel);
        $application->setAutoExit(false);
        $output = new BufferedOutput();

        $arguments = [
            'command' => 'doctrine:migrations:migrate',
            '--no-interaction' => true,
            '--allow-no-migration' => true,
        ];
        if (null !== $version) {
            $arguments['version'] = $version;
        }
        $exitCode = $application->run(new ArrayInput($arguments), $output);

        $display = $output->fetch();
        if (0 !== $exitCode) {
            throw new \RuntimeException('Running the migrations failed: '.$display);
        }

        return $display;
    }

    /**
     * Drops every table, sequence and the migrations metadata. Refuses to
     * run unless the database name ends with `_test`, so a misconfigured
     * `DATABASE_URL` never empties a real database. The next
     * {@see self::migrate()} runs the migrations again.
     *
     * PostgreSQL: drops and recreates the schema `public`. Other platforms
     * (MySQL has no schema below the database): drops every foreign key,
     * then every table, through the schema manager. DDL commits implicitly
     * on MySQL, so nothing here relies on a transaction.
     */
    public static function recreateSchema(Connection $connection): void
    {
        $database = (string) $connection->getDatabase();
        if (!str_ends_with($database, '_test')) {
            throw new \LogicException(\sprintf('Refusing to drop the schema of the database "%s": its name does not end with "_test".', $database));
        }

        if ($connection->getDatabasePlatform() instanceof PostgreSQLPlatform) {
            $connection->executeStatement('DROP SCHEMA public CASCADE');
            $connection->executeStatement('CREATE SCHEMA public');
        } else {
            $platform = $connection->getDatabasePlatform();
            $schemaManager = $connection->createSchemaManager();
            $tables = $schemaManager->listTableNames();
            foreach ($tables as $table) {
                foreach ($schemaManager->listTableForeignKeys($table) as $foreignKey) {
                    $schemaManager->dropForeignKey($foreignKey->getQuotedName($platform), $platform->quoteIdentifier($table));
                }
            }
            foreach ($tables as $table) {
                $schemaManager->dropTable($platform->quoteIdentifier($table));
            }
        }
        self::$migrated = false;
    }

    /**
     * Deletes every row of {@see self::TABLES}, children first. DELETE
     * instead of TRUNCATE: MySQL refuses to truncate a table that a foreign
     * key references, even an empty one. Tables that do not exist are
     * skipped.
     */
    public static function purge(Connection $connection): void
    {
        $schemaManager = $connection->createSchemaManager();
        foreach (self::TABLES as $table) {
            if ($schemaManager->tablesExist([$table])) {
                $connection->createQueryBuilder()->delete($table)->executeStatement();
            }
        }
    }

    /**
     * Deletes the endpoints whose slug starts with $slugPrefix, their events
     * and routes (ON DELETE CASCADE) and the audit entries of every endpoint
     * and route that no longer exists (also those a test deleted through the
     * API or a command). The remaining ids are compared in PHP in their
     * RFC 4122 form, the form Gedmo stores in `object_id`.
     */
    public static function removeEndpoints(Connection $connection, string $slugPrefix): void
    {
        $connection->executeStatement('DELETE FROM webhook_endpoint WHERE slug LIKE ?', [$slugPrefix.'%']);

        foreach ([WebhookEndpoint::class => WebhookEndpoint::TABLE, WebhookRoute::class => WebhookRoute::TABLE] as $class => $table) {
            $remaining = array_map(
                static fn (mixed $id): string => self::uuid($connection, $id),
                $connection->fetchFirstColumn('SELECT id FROM '.$table),
            );
            $delete = $connection->createQueryBuilder()
                ->delete('dmstr_log_entries')
                ->where('object_class = :class')
                ->setParameter('class', $class);
            if ([] !== $remaining) {
                $delete->andWhere('object_id NOT IN (:ids)')->setParameter('ids', $remaining, ArrayParameterType::STRING);
            }
            $delete->executeStatement();
        }
    }

    /** The id (RFC 4122) of the endpoint with this slug; throws when there is none. */
    public static function endpointId(Connection $connection, string $slug): string
    {
        $id = $connection->fetchOne('SELECT id FROM webhook_endpoint WHERE slug = ?', [$slug]);
        if (false === $id) {
            throw new \LogicException(\sprintf('No webhook endpoint with the slug "%s".', $slug));
        }

        return self::uuid($connection, $id);
    }

    /**
     * One event row inserted through DBAL, as
     * {@see \Dmstr\Webhook\Intake\EventStore} inserts it; its id (RFC 4122).
     */
    public static function insertEvent(Connection $connection, string $endpointId, string $dedupeKey, string $payload = '{}'): string
    {
        $id = Uuid::v7();
        $connection->insert(WebhookEvent::TABLE, [
            'id' => $id,
            'endpoint_id' => Uuid::fromString($endpointId),
            'source' => '/webhook/'.$endpointId,
            'type' => 'webhook.passthrough',
            'event_time' => null,
            'status' => WebhookEvent::STATUS_RECEIVED,
            'dedupe_key' => $dedupeKey,
            'payload' => $payload,
            'received_at' => new \DateTimeImmutable(),
        ], [
            'id' => 'uuid',
            'endpoint_id' => 'uuid',
            'event_time' => Types::DATETIMETZ_IMMUTABLE,
            'received_at' => Types::DATETIMETZ_IMMUTABLE,
        ]);

        return $id->toRfc4122();
    }

    /** The number of event rows of the endpoint with this id (RFC 4122). */
    public static function eventCount(Connection $connection, string $endpointId): int
    {
        return (int) $connection->fetchOne('SELECT count(*) FROM webhook_event WHERE endpoint_id = ?', [$endpointId], ['uuid']);
    }

    /**
     * The RFC 4122 form of a `uuid` column value as DBAL fetched it: a
     * string on PostgreSQL, 16 raw bytes on MySQL.
     */
    public static function uuid(Connection $connection, mixed $value): string
    {
        $uuid = $connection->convertToPHPValue($value, 'uuid');
        if (!$uuid instanceof Uuid) {
            throw new \UnexpectedValueException('The value is not a UUID column value.');
        }

        return $uuid->toRfc4122();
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

// - revised 2026-12-01 (PostgreSQL and MySQL: schema reset, purge, UUID helpers, shared endpoint cleanup and event rows)
// - revised 2026-12-03 (webhook_route: purge order, audit cleanup; migrate to a given version)
