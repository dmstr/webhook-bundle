<?php

// file generated with AI assistance: Claude Code - 2026-11-30 21:46:11 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\Tests\Integration\Migration;

use Dmstr\Webhook\Doctrine\DedupeKeyCollationListener;
use Dmstr\Webhook\Tests\Kernel\TestDatabase;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Types\IntegerType;
use Doctrine\DBAL\Types\JsonType;
use Doctrine\DBAL\Types\StringType;
use Doctrine\DBAL\Types\TextType;
use Doctrine\Migrations\DependencyFactory;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The schema the bundle migrations produced on the test database (group
 * `database`, schema created by {@see TestDatabase::migrate()}), on
 * PostgreSQL and MySQL: the migrations ran, both tables exist with the
 * unique index on (endpoint_id, dedupe_key), the payload column holds
 * 1 MiB (TEXT on PostgreSQL, LONGTEXT on MySQL), `dedupe_key` has a binary
 * collation on MySQL only, and the ORM mapping (with
 * {@see DedupeKeyCollationListener}) reports no difference for both tables,
 * so the Schema API migrations and the entities agree on either platform.
 * `webhook_endpoint.mode` is NOT NULL without a default, `webhook_route`
 * has its unique name per endpoint, and the start claim and reference
 * columns of `webhook_event` are nullable without a default, the answer
 * claim is nullable without a default and the answer attempt counter is an
 * integer NOT NULL with the default 0; the route origin (string 20), the
 * filter attributes (JSON) and the classification claim of `webhook_event`
 * are nullable without a default, and the classifier rate limit of
 * `webhook_endpoint` is an integer NOT NULL with the default 20.
 *
 * Everything is read through DBAL's schema manager, not through
 * `information_schema`, whose layout differs between the platforms.
 */
#[Group('database')]
final class WebhookSchemaTest extends KernelTestCase
{
    private const array MIGRATIONS = [
        'Dmstr\\Webhook\\Migrations\\Version20261127220000',
        'Dmstr\\Webhook\\Migrations\\Version20261201180000',
        'Dmstr\\Webhook\\Migrations\\Version20261203182500',
        'Dmstr\\Webhook\\Migrations\\Version20261205225504',
        'Dmstr\\Webhook\\Migrations\\Version20261207120000',
        'Dmstr\\Webhook\\Migrations\\Version20261208093500',
    ];

    /** The reference columns of `webhook_event` and their lengths. */
    private const array REFERENCE_COLUMNS = [
        'project_kind' => 50,
        'project_id' => 255,
        'target_kind' => 50,
        'target_id' => 255,
        'note_kind' => 50,
        'note_id' => 255,
        'discussion_kind' => 50,
        'discussion_id' => 255,
    ];

    protected function setUp(): void
    {
        TestDatabase::migrate(self::bootKernel());
        self::ensureKernelShutdown();
    }

    public function testTheMigrationsRan(): void
    {
        self::bootKernel();
        /** @var DependencyFactory $factory */
        $factory = self::getContainer()->get('doctrine.migrations.dependency_factory');
        $available = array_map(static fn ($migration): string => (string) $migration->getVersion(), $factory->getMigrationPlanCalculator()->getMigrations()->getItems());
        $executed = $this->connection()->fetchFirstColumn('SELECT version FROM doctrine_migration_versions');

        foreach (self::MIGRATIONS as $migration) {
            self::assertContains($migration, $available);
            self::assertContains($migration, $executed);
        }
    }

    public function testTablesAndDedupeIndexExist(): void
    {
        $schemaManager = $this->connection()->createSchemaManager();

        self::assertTrue($schemaManager->tablesExist(['webhook_endpoint', 'webhook_event', 'webhook_route']));
        $indexes = $schemaManager->listTableIndexes('webhook_event');
        self::assertArrayHasKey('uniq_webhook_event_endpoint_dedupe', $indexes);
        self::assertTrue($indexes['uniq_webhook_event_endpoint_dedupe']->isUnique());
        self::assertSame(['endpoint_id', 'dedupe_key'], $indexes['uniq_webhook_event_endpoint_dedupe']->getColumns());
    }

    public function testTheModeColumnHasNoDefault(): void
    {
        $mode = $this->connection()->createSchemaManager()->introspectTable('webhook_endpoint')->getColumn('mode');

        self::assertTrue($mode->getNotnull());
        self::assertNull($mode->getDefault());
        self::assertSame(20, $mode->getLength());
    }

    public function testTheRouteNameIsUniquePerEndpoint(): void
    {
        $indexes = $this->connection()->createSchemaManager()->listTableIndexes('webhook_route');

        self::assertArrayHasKey('uniq_webhook_route_endpoint_name', $indexes);
        self::assertTrue($indexes['uniq_webhook_route_endpoint_name']->isUnique());
        self::assertSame(['endpoint_id', 'name'], $indexes['uniq_webhook_route_endpoint_name']->getColumns());
    }

    public function testTheStartClaimAndReferenceColumnsAreNullable(): void
    {
        $table = $this->connection()->createSchemaManager()->introspectTable('webhook_event');

        $claim = $table->getColumn('start_claimed_at');
        self::assertFalse($claim->getNotnull());
        self::assertNull($claim->getDefault());

        foreach (self::REFERENCE_COLUMNS as $name => $length) {
            $column = $table->getColumn($name);
            self::assertInstanceOf(StringType::class, $column->getType(), $name);
            self::assertSame($length, $column->getLength(), $name);
            self::assertFalse($column->getNotnull(), $name);
            self::assertNull($column->getDefault(), $name);
        }
    }

    public function testTheAnswerClaimIsNullableAndTheAttemptsCountFromZero(): void
    {
        $table = $this->connection()->createSchemaManager()->introspectTable('webhook_event');

        $claim = $table->getColumn('answer_claimed_at');
        self::assertFalse($claim->getNotnull());
        self::assertNull($claim->getDefault());

        $attempts = $table->getColumn('answer_attempts');
        self::assertInstanceOf(IntegerType::class, $attempts->getType());
        self::assertTrue($attempts->getNotnull());
        self::assertSame('0', (string) $attempts->getDefault());
    }

    public function testTheClassifierColumns(): void
    {
        $schemaManager = $this->connection()->createSchemaManager();
        $event = $schemaManager->introspectTable('webhook_event');

        $origin = $event->getColumn('route_origin');
        self::assertInstanceOf(StringType::class, $origin->getType());
        self::assertSame(20, $origin->getLength());
        self::assertFalse($origin->getNotnull());
        self::assertNull($origin->getDefault());

        $attributes = $event->getColumn('attributes');
        self::assertInstanceOf(JsonType::class, $attributes->getType());
        self::assertFalse($attributes->getNotnull());
        self::assertNull($attributes->getDefault());

        $claim = $event->getColumn('classify_claimed_at');
        self::assertFalse($claim->getNotnull());
        self::assertNull($claim->getDefault());

        $limit = $schemaManager->introspectTable('webhook_endpoint')->getColumn('classifier_rate_limit');
        self::assertInstanceOf(IntegerType::class, $limit->getType());
        self::assertTrue($limit->getNotnull());
        self::assertSame('20', (string) $limit->getDefault());
    }

    /**
     * TEXT on PostgreSQL, LONGTEXT on MySQL: both hold the maximum body cap
     * of 1 MiB (a MySQL TEXT ends at 64 KiB).
     */
    public function testThePayloadColumnHoldsOneMebibyte(): void
    {
        $connection = $this->connection();
        $platform = $connection->getDatabasePlatform();
        $payload = $connection->createSchemaManager()->introspectTable('webhook_event')->getColumn('payload');

        self::assertInstanceOf(TextType::class, $payload->getType());
        self::assertSame(
            $platform instanceof AbstractMySQLPlatform ? 'LONGTEXT' : 'TEXT',
            strtoupper($platform->getClobTypeDeclarationSQL($payload->toArray())),
        );
    }

    /**
     * MySQL: the generated schema and the stored column carry the binary
     * collation the listener names, so the unique index compares exactly.
     * Other platforms: the generated schema carries no collation for the
     * column (the PostgreSQL schema stays as 0.1.0 created it).
     */
    public function testTheDedupeKeyCollation(): void
    {
        self::bootKernel();
        /** @var EntityManagerInterface $entityManager */
        $entityManager = self::getContainer()->get('doctrine.orm.entity_manager');
        $connection = $entityManager->getConnection();
        $expected = DedupeKeyCollationListener::collation($connection->getDatabasePlatform());

        $generated = (new SchemaTool($entityManager))
            ->getSchemaFromMetadata($entityManager->getMetadataFactory()->getAllMetadata())
            ->getTable('webhook_event')
            ->getColumn('dedupe_key');

        if (null === $expected) {
            self::assertFalse($generated->hasPlatformOption('collation'));

            return;
        }

        self::assertSame($expected, $generated->getPlatformOption('collation'));
        $stored = $connection->createSchemaManager()->introspectTable('webhook_event')->getColumn('dedupe_key');
        self::assertTrue($stored->hasPlatformOption('collation'));
        self::assertSame($expected, $stored->getPlatformOption('collation'));
    }

    public function testOrmSchemaToolReportsNoDiffForWebhookTables(): void
    {
        self::bootKernel();
        /** @var EntityManagerInterface $entityManager */
        $entityManager = self::getContainer()->get('doctrine.orm.entity_manager');

        $statements = (new SchemaTool($entityManager))->getUpdateSchemaSql($entityManager->getMetadataFactory()->getAllMetadata());

        foreach ($statements as $statement) {
            self::assertDoesNotMatchRegularExpression('/\bwebhook_(endpoint|event|route)\b/', $statement);
        }
    }

    private function connection(): Connection
    {
        self::bootKernel();
        /** @var Connection $connection */
        $connection = self::getContainer()->get('doctrine.dbal.default_connection');

        return $connection;
    }
}

// - revised 2026-12-01 (PostgreSQL and MySQL: schema manager instead of information_schema, second migration, payload type, dedupe key collation)
// - revised 2026-12-03 (endpoint mode column, webhook_route)
// - revised 2026-12-05 (start claim and reference columns of webhook_event)
// - revised 2026-12-07 (answer claim and attempt counter of webhook_event)
// - revised 2026-12-08 (route origin, filter attributes, classification claim, classifier rate limit)
