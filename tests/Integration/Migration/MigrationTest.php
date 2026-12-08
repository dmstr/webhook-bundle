<?php

// file generated with AI assistance: Claude Code - 2026-11-30 21:46:11 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\Tests\Integration\Migration;

use Dmstr\Webhook\Tests\Kernel\TestDatabase;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Types\Types;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Uid\Uuid;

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
 *
 * `Version20261203182500` runs on a table with an endpoint: the endpoint
 * gets the mode `process`, the column is NOT NULL without a default, and
 * down() removes the column and `webhook_route` again.
 * `Version20261205225504` runs on a table with an event: the event keeps
 * its row with the new columns null, and down() removes the columns again.
 * `Version20261207120000` runs on a table with an event: the event gets no
 * answer claim and the attempt counter 0, and down() removes both columns.
 * `Version20261208093500` runs on tables with an endpoint and an event: the
 * event gets no route origin, no attributes and no classification claim,
 * the endpoint gets the classifier rate limit 20, and down() removes the
 * four columns.
 * Each migration run boots a new kernel: Doctrine Migrations freezes a
 * migration instance after it ran once.
 */
#[Group('database')]
final class MigrationTest extends KernelTestCase
{
    private const string MODE_MIGRATION = 'Dmstr\\Webhook\\Migrations\\Version20261203182500';
    /** The migration before {@see self::MODE_MIGRATION}. */
    private const string PREVIOUS_MIGRATION = 'Dmstr\\Webhook\\Migrations\\Version20261201180000';
    private const string SLUG_PREFIX = 'migration-test-';
    private const string EVENT_COLUMNS_MIGRATION = 'Dmstr\\Webhook\\Migrations\\Version20261205225504';
    /** The columns {@see self::EVENT_COLUMNS_MIGRATION} adds to `webhook_event`. */
    private const array EVENT_COLUMNS = [
        'start_claimed_at',
        'project_kind',
        'project_id',
        'target_kind',
        'target_id',
        'note_kind',
        'note_id',
        'discussion_kind',
        'discussion_id',
    ];
    private const string ANSWER_COLUMNS_MIGRATION = 'Dmstr\\Webhook\\Migrations\\Version20261207120000';
    private const string CLASSIFIER_COLUMNS_MIGRATION = 'Dmstr\\Webhook\\Migrations\\Version20261208093500';
    /** The nullable columns {@see self::CLASSIFIER_COLUMNS_MIGRATION} adds to `webhook_event`. */
    private const array CLASSIFIER_EVENT_COLUMNS = ['route_origin', 'attributes', 'classify_claimed_at'];

    private const array MIGRATIONS = [
        'Dmstr\\Webhook\\Migrations\\Version20261127220000',
        'Dmstr\\Webhook\\Migrations\\Version20261201180000',
        'Dmstr\\Webhook\\Migrations\\Version20261203182500',
        'Dmstr\\Webhook\\Migrations\\Version20261205225504',
        'Dmstr\\Webhook\\Migrations\\Version20261207120000',
        'Dmstr\\Webhook\\Migrations\\Version20261208093500',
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
        self::assertTrue($connection->createSchemaManager()->tablesExist(['dmstr_api_configuration', 'webhook_endpoint', 'webhook_event', 'webhook_route']));

        self::assertSame([
            ['flowable_connection_id', 'dmstr_api_configuration', 'SET NULL'],
            ['reply_connection_id', 'dmstr_api_configuration', 'SET NULL'],
        ], self::foreignKeys($connection, 'webhook_endpoint'));
        self::assertSame([
            ['endpoint_id', 'webhook_endpoint', 'CASCADE'],
        ], self::foreignKeys($connection, 'webhook_event'));
        self::assertSame([
            ['endpoint_id', 'webhook_endpoint', 'CASCADE'],
        ], self::foreignKeys($connection, 'webhook_route'));
    }

    public function testExistingEndpointsGetTheModeProcessAndDownRemovesModeAndRoutes(): void
    {
        $connection = TestDatabase::connection(self::bootKernel());
        TestDatabase::recreateSchema($connection);
        TestDatabase::run(self::bootKernel(), self::PREVIOUS_MIGRATION);

        $connection = TestDatabase::connection(self::bootKernel());
        self::assertFalse($connection->createSchemaManager()->introspectTable('webhook_endpoint')->hasColumn('mode'));
        self::assertFalse($connection->createSchemaManager()->tablesExist(['webhook_route']));
        $id = self::insertEndpoint($connection, self::SLUG_PREFIX.'existing');

        try {
            TestDatabase::run(self::bootKernel());

            $connection = TestDatabase::connection(self::bootKernel());
            self::assertContains(self::MODE_MIGRATION, $connection->fetchFirstColumn('SELECT version FROM doctrine_migration_versions'));
            self::assertSame('process', $connection->fetchOne('SELECT mode FROM webhook_endpoint WHERE id = ?', [$id], ['uuid']));
            $mode = $connection->createSchemaManager()->introspectTable('webhook_endpoint')->getColumn('mode');
            self::assertTrue($mode->getNotnull());
            self::assertNull($mode->getDefault(), 'The migration leaves no default for mode.');
            self::assertTrue($connection->createSchemaManager()->tablesExist(['webhook_route']));

            TestDatabase::run(self::bootKernel(), self::PREVIOUS_MIGRATION);

            $connection = TestDatabase::connection(self::bootKernel());
            self::assertNotContains(self::MODE_MIGRATION, $connection->fetchFirstColumn('SELECT version FROM doctrine_migration_versions'));
            self::assertFalse($connection->createSchemaManager()->introspectTable('webhook_endpoint')->hasColumn('mode'));
            self::assertFalse($connection->createSchemaManager()->tablesExist(['webhook_route']));
            self::assertSame(1, (int) $connection->fetchOne('SELECT count(*) FROM webhook_endpoint WHERE id = ?', [$id], ['uuid']));
        } finally {
            // Leave the database fully migrated and without the endpoint.
            TestDatabase::migrate(self::bootKernel());
            TestDatabase::removeEndpoints(TestDatabase::connection(self::bootKernel()), self::SLUG_PREFIX);
        }
    }

    public function testExistingEventsGetNullColumnsAndDownRemovesThem(): void
    {
        TestDatabase::run(self::bootKernel(), self::MODE_MIGRATION);

        $connection = TestDatabase::connection(self::bootKernel());
        $table = $connection->createSchemaManager()->introspectTable('webhook_event');
        foreach (self::EVENT_COLUMNS as $column) {
            self::assertFalse($table->hasColumn($column), $column);
        }
        $endpointId = self::insertEndpoint($connection, self::SLUG_PREFIX.'events', 'process');
        $eventId = TestDatabase::insertEvent($connection, $endpointId, 'existing-event');

        try {
            TestDatabase::run(self::bootKernel());

            $connection = TestDatabase::connection(self::bootKernel());
            self::assertContains(self::EVENT_COLUMNS_MIGRATION, $connection->fetchFirstColumn('SELECT version FROM doctrine_migration_versions'));
            $table = $connection->createSchemaManager()->introspectTable('webhook_event');
            foreach (self::EVENT_COLUMNS as $column) {
                self::assertTrue($table->hasColumn($column), $column);
                self::assertFalse($table->getColumn($column)->getNotnull(), $column);
                self::assertNull($table->getColumn($column)->getDefault(), $column);
            }
            self::assertSame(
                array_fill_keys(self::EVENT_COLUMNS, null),
                $connection->fetchAssociative('SELECT '.implode(', ', self::EVENT_COLUMNS).' FROM webhook_event WHERE id = ?', [$eventId], ['uuid']),
            );

            TestDatabase::run(self::bootKernel(), self::MODE_MIGRATION);

            $connection = TestDatabase::connection(self::bootKernel());
            self::assertNotContains(self::EVENT_COLUMNS_MIGRATION, $connection->fetchFirstColumn('SELECT version FROM doctrine_migration_versions'));
            $table = $connection->createSchemaManager()->introspectTable('webhook_event');
            foreach (self::EVENT_COLUMNS as $column) {
                self::assertFalse($table->hasColumn($column), $column);
            }
            self::assertSame(1, (int) $connection->fetchOne('SELECT count(*) FROM webhook_event WHERE id = ?', [$eventId], ['uuid']));
        } finally {
            // Leave the database fully migrated and without the endpoint.
            TestDatabase::run(self::bootKernel());
            TestDatabase::removeEndpoints(TestDatabase::connection(self::bootKernel()), self::SLUG_PREFIX);
        }
    }

    public function testExistingEventsGetNoAnswerClaimAndZeroAttemptsAndDownRemovesThem(): void
    {
        TestDatabase::run(self::bootKernel(), self::EVENT_COLUMNS_MIGRATION);

        $connection = TestDatabase::connection(self::bootKernel());
        $table = $connection->createSchemaManager()->introspectTable('webhook_event');
        self::assertFalse($table->hasColumn('answer_claimed_at'));
        self::assertFalse($table->hasColumn('answer_attempts'));
        $endpointId = self::insertEndpoint($connection, self::SLUG_PREFIX.'answers', 'process');
        $eventId = TestDatabase::insertEvent($connection, $endpointId, 'existing-answer-event');

        try {
            TestDatabase::run(self::bootKernel());

            $connection = TestDatabase::connection(self::bootKernel());
            self::assertContains(self::ANSWER_COLUMNS_MIGRATION, $connection->fetchFirstColumn('SELECT version FROM doctrine_migration_versions'));
            $table = $connection->createSchemaManager()->introspectTable('webhook_event');
            self::assertFalse($table->getColumn('answer_claimed_at')->getNotnull());
            self::assertNull($table->getColumn('answer_claimed_at')->getDefault());
            self::assertTrue($table->getColumn('answer_attempts')->getNotnull());
            self::assertSame('0', (string) $table->getColumn('answer_attempts')->getDefault());
            $row = $connection->fetchAssociative('SELECT answer_claimed_at, answer_attempts FROM webhook_event WHERE id = ?', [$eventId], ['uuid']);
            self::assertIsArray($row);
            self::assertNull($row['answer_claimed_at']);
            self::assertSame(0, (int) $row['answer_attempts']);

            TestDatabase::run(self::bootKernel(), self::EVENT_COLUMNS_MIGRATION);

            $connection = TestDatabase::connection(self::bootKernel());
            self::assertNotContains(self::ANSWER_COLUMNS_MIGRATION, $connection->fetchFirstColumn('SELECT version FROM doctrine_migration_versions'));
            $table = $connection->createSchemaManager()->introspectTable('webhook_event');
            self::assertFalse($table->hasColumn('answer_claimed_at'));
            self::assertFalse($table->hasColumn('answer_attempts'));
            self::assertSame(1, (int) $connection->fetchOne('SELECT count(*) FROM webhook_event WHERE id = ?', [$eventId], ['uuid']));
        } finally {
            // Leave the database fully migrated and without the endpoint.
            TestDatabase::run(self::bootKernel());
            TestDatabase::removeEndpoints(TestDatabase::connection(self::bootKernel()), self::SLUG_PREFIX);
        }
    }

    public function testExistingRowsGetNullClassifierColumnsAndTheDefaultRateLimitAndDownRemovesThem(): void
    {
        TestDatabase::run(self::bootKernel(), self::ANSWER_COLUMNS_MIGRATION);

        $connection = TestDatabase::connection(self::bootKernel());
        $event = $connection->createSchemaManager()->introspectTable('webhook_event');
        foreach (self::CLASSIFIER_EVENT_COLUMNS as $column) {
            self::assertFalse($event->hasColumn($column), $column);
        }
        self::assertFalse($connection->createSchemaManager()->introspectTable('webhook_endpoint')->hasColumn('classifier_rate_limit'));
        $endpointId = self::insertEndpoint($connection, self::SLUG_PREFIX.'classifier', 'process');
        $eventId = TestDatabase::insertEvent($connection, $endpointId, 'existing-classifier-event');
        $connection->update('webhook_event', ['status' => 'routed', 'route' => 'route-id'], ['id' => $eventId], ['id' => 'uuid']);

        try {
            TestDatabase::run(self::bootKernel());

            $connection = TestDatabase::connection(self::bootKernel());
            self::assertContains(self::CLASSIFIER_COLUMNS_MIGRATION, $connection->fetchFirstColumn('SELECT version FROM doctrine_migration_versions'));
            $event = $connection->createSchemaManager()->introspectTable('webhook_event');
            foreach (self::CLASSIFIER_EVENT_COLUMNS as $column) {
                self::assertFalse($event->getColumn($column)->getNotnull(), $column);
                self::assertNull($event->getColumn($column)->getDefault(), $column);
            }
            self::assertSame(20, $event->getColumn('route_origin')->getLength());
            $limit = $connection->createSchemaManager()->introspectTable('webhook_endpoint')->getColumn('classifier_rate_limit');
            self::assertTrue($limit->getNotnull());
            self::assertSame('20', (string) $limit->getDefault());

            // No backfill: a routed event of before keeps no origin.
            self::assertSame(
                array_fill_keys(self::CLASSIFIER_EVENT_COLUMNS, null),
                $connection->fetchAssociative('SELECT '.implode(', ', self::CLASSIFIER_EVENT_COLUMNS).' FROM webhook_event WHERE id = ?', [$eventId], ['uuid']),
            );
            self::assertSame(20, (int) $connection->fetchOne('SELECT classifier_rate_limit FROM webhook_endpoint WHERE id = ?', [$endpointId], ['uuid']));

            TestDatabase::run(self::bootKernel(), self::ANSWER_COLUMNS_MIGRATION);

            $connection = TestDatabase::connection(self::bootKernel());
            self::assertNotContains(self::CLASSIFIER_COLUMNS_MIGRATION, $connection->fetchFirstColumn('SELECT version FROM doctrine_migration_versions'));
            $event = $connection->createSchemaManager()->introspectTable('webhook_event');
            foreach (self::CLASSIFIER_EVENT_COLUMNS as $column) {
                self::assertFalse($event->hasColumn($column), $column);
            }
            self::assertFalse($connection->createSchemaManager()->introspectTable('webhook_endpoint')->hasColumn('classifier_rate_limit'));
            self::assertSame(1, (int) $connection->fetchOne('SELECT count(*) FROM webhook_event WHERE id = ?', [$eventId], ['uuid']));
            self::assertSame(1, (int) $connection->fetchOne('SELECT count(*) FROM webhook_endpoint WHERE id = ?', [$endpointId], ['uuid']));
        } finally {
            // Leave the database fully migrated and without the endpoint.
            TestDatabase::run(self::bootKernel());
            TestDatabase::removeEndpoints(TestDatabase::connection(self::bootKernel()), self::SLUG_PREFIX);
        }
    }

    /**
     * An endpoint row through DBAL: the columns of `Version20261127220000`
     * (as 0.1.x stored it), plus `mode` when given. Returns its id
     * (RFC 4122).
     */
    private static function insertEndpoint(Connection $connection, string $slug, ?string $mode = null): string
    {
        $id = Uuid::v4();
        $now = new \DateTimeImmutable();
        $mode = null === $mode ? [] : ['mode' => $mode];
        $connection->insert('webhook_endpoint', [
            'id' => $id,
            'slug' => $slug,
            'source_type' => 'passthrough',
            'active' => true,
            'allowed_actor_ids' => [],
            'actor_rate_limit' => 20,
            'ip_allowlist' => [],
            'created_at' => $now,
            'updated_at' => $now,
        ] + $mode, [
            'id' => 'uuid',
            'active' => Types::BOOLEAN,
            'allowed_actor_ids' => Types::JSON,
            'actor_rate_limit' => Types::INTEGER,
            'ip_allowlist' => Types::JSON,
            'created_at' => Types::DATETIMETZ_IMMUTABLE,
            'updated_at' => Types::DATETIMETZ_IMMUTABLE,
        ]);

        return $id->toRfc4122();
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

// - revised 2026-12-03 (endpoint mode migration on existing rows, up and down; webhook_route)
// - revised 2026-12-05 (start claim and reference columns on an existing event, up and down)
// - revised 2026-12-07 (answer claim and attempt counter on an existing event, up and down)
// - revised 2026-12-08 (classifier columns on an existing event and endpoint, up and down)
