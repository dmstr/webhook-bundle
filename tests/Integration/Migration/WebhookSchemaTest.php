<?php

// file generated with AI assistance: Claude Code - 2026-11-30 21:46:11 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\Tests\Integration\Migration;

use Dmstr\Webhook\Tests\Kernel\TestDatabase;
use Doctrine\DBAL\Connection;
use Doctrine\Migrations\DependencyFactory;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The schema the bundle migration produced on the test database (group
 * `database`, schema created by {@see TestDatabase::migrate()}): the
 * migration ran, both tables exist with the unique index on (endpoint_id,
 * dedupe_key), and the ORM mapping reports no difference for them, so the
 * Schema API migration and the entities agree.
 */
#[Group('database')]
final class WebhookSchemaTest extends KernelTestCase
{
    private const string MIGRATION = 'Dmstr\\Webhook\\Migrations\\Version20261127220000';

    protected function setUp(): void
    {
        TestDatabase::migrate(self::bootKernel());
        self::ensureKernelShutdown();
    }

    public function testTheMigrationRan(): void
    {
        self::bootKernel();
        /** @var DependencyFactory $factory */
        $factory = self::getContainer()->get('doctrine.migrations.dependency_factory');
        $available = array_map(static fn ($migration): string => (string) $migration->getVersion(), $factory->getMigrationPlanCalculator()->getMigrations()->getItems());

        self::assertContains(self::MIGRATION, $available);
        self::assertContains(self::MIGRATION, $this->connection()->fetchFirstColumn('SELECT version FROM doctrine_migration_versions'));
    }

    public function testTablesAndDedupeIndexExist(): void
    {
        $schemaManager = $this->connection()->createSchemaManager();

        self::assertTrue($schemaManager->tablesExist(['webhook_endpoint', 'webhook_event']));
        $indexes = $schemaManager->listTableIndexes('webhook_event');
        self::assertArrayHasKey('uniq_webhook_event_endpoint_dedupe', $indexes);
        self::assertTrue($indexes['uniq_webhook_event_endpoint_dedupe']->isUnique());
        self::assertSame(['endpoint_id', 'dedupe_key'], $indexes['uniq_webhook_event_endpoint_dedupe']->getColumns());
        self::assertSame('text', strtolower($this->connection()->fetchOne(
            "SELECT data_type FROM information_schema.columns WHERE table_schema = 'public' AND table_name = 'webhook_event' AND column_name = 'payload'",
        )));
    }

    public function testOrmSchemaToolReportsNoDiffForWebhookTables(): void
    {
        self::bootKernel();
        /** @var EntityManagerInterface $entityManager */
        $entityManager = self::getContainer()->get('doctrine.orm.entity_manager');

        $statements = (new SchemaTool($entityManager))->getUpdateSchemaSql($entityManager->getMetadataFactory()->getAllMetadata());

        foreach ($statements as $statement) {
            self::assertDoesNotMatchRegularExpression('/\bwebhook_(endpoint|event)\b/', $statement);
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
