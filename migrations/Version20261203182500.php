<?php

// file generated with AI assistance: Claude Code - 2026-12-03 18:24:37 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\Migrations;

use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\DBAL\Types\Types;
use Doctrine\Migrations\AbstractMigration;

/**
 * Endpoint mode and routes: the column `webhook_endpoint.mode`
 * ({@see \Dmstr\Webhook\Entity\WebhookEndpoint::getMode()}) and the table
 * `webhook_route` ({@see \Dmstr\Webhook\Entity\WebhookRoute}).
 *
 * `mode` is NOT NULL without a database default: an endpoint names its mode
 * when it is created. Every existing endpoint gets `process`. Adding a NOT
 * NULL column without a default to a table with rows fails, so the column
 * goes through three steps, in this order:
 *
 *  1. add `mode` as a nullable column (`ALTER TABLE ... ADD mode ... DEFAULT
 *     NULL` on MySQL and PostgreSQL);
 *  2. `UPDATE webhook_endpoint SET mode = 'process'` (the only hand-written
 *     statement; portable SQL);
 *  3. make `mode` NOT NULL (`ALTER TABLE ... CHANGE mode mode VARCHAR(20)
 *     NOT NULL` on MySQL, `ALTER TABLE ... ALTER mode SET NOT NULL` on
 *     PostgreSQL). No default is set at any point, so none is left behind.
 *
 * Doctrine Migrations runs the statements added with addSql() before the
 * SQL it derives from the changes to `$schema`, so the column steps cannot
 * be changes to `$schema`: the UPDATE would run before the column exists.
 * Each step is therefore described on a copy of the schema with the Schema
 * API, and DBAL's comparator turns the difference between two copies into
 * the SQL of the platform. `webhook_route` is created through `$schema` and
 * so after the column steps; it does not depend on them.
 *
 * Order: `webhook_route` references `webhook_endpoint` of
 * `Version20261127220000`, which sorts before this class.
 */
final class Version20261203182500 extends AbstractMigration
{
    private const string ENDPOINT_TABLE = 'webhook_endpoint';
    private const string ROUTE_TABLE = 'webhook_route';
    private const string MODE_COLUMN = 'mode';
    /** The mode of every endpoint that exists before this migration. */
    private const string EXISTING_ENDPOINT_MODE = 'process';

    public function getDescription(): string
    {
        return 'Add webhook_endpoint.mode (existing endpoints: process) and create webhook_route (of dmstr/webhook-bundle)';
    }

    /**
     * PostgreSQL runs the steps in one transaction, so a failure leaves no
     * nullable column behind. DDL on MySQL commits implicitly, so a
     * transaction there would protect nothing.
     */
    public function isTransactional(): bool
    {
        return !$this->platform instanceof AbstractMySQLPlatform;
    }

    public function up(Schema $schema): void
    {
        $withNullableMode = clone $schema;
        $withNullableMode->getTable(self::ENDPOINT_TABLE)
            ->addColumn(self::MODE_COLUMN, Types::STRING, ['length' => 20, 'notnull' => false]);
        $this->addAlterSql($schema, $withNullableMode);

        $this->addSql(\sprintf("UPDATE %s SET %s = '%s'", self::ENDPOINT_TABLE, self::MODE_COLUMN, self::EXISTING_ENDPOINT_MODE));

        $withMode = clone $withNullableMode;
        $withMode->getTable(self::ENDPOINT_TABLE)->getColumn(self::MODE_COLUMN)->setNotnull(true);
        $this->addAlterSql($withNullableMode, $withMode);

        $route = $schema->createTable(self::ROUTE_TABLE);
        $route->addColumn('id', 'uuid', ['notnull' => true]);
        $route->addColumn('endpoint_id', 'uuid', ['notnull' => true]);
        $route->addColumn('name', Types::STRING, ['length' => 100]);
        $route->addColumn('event_type', Types::STRING, ['length' => 190, 'notnull' => false]);
        $route->addColumn('filters', Types::JSON);
        $route->addColumn('process_definition_key', Types::STRING, ['length' => 255]);
        $route->addColumn('variables', Types::JSON);
        $route->addColumn('agent', Types::STRING, ['length' => 255, 'notnull' => false]);
        $route->addColumn('priority', Types::INTEGER, ['default' => 0]);
        $route->addColumn('active', Types::BOOLEAN, ['default' => true]);
        $route->addColumn('created_at', Types::DATETIMETZ_IMMUTABLE);
        $route->addColumn('updated_at', Types::DATETIMETZ_IMMUTABLE);
        $route->setPrimaryKey(['id']);
        $route->addUniqueIndex(['endpoint_id', 'name'], 'uniq_webhook_route_endpoint_name');
        // Unnamed like the index and foreign key of the ORM's join column,
        // so both generate the same names.
        $route->addIndex(['endpoint_id']);
        $route->addForeignKeyConstraint(self::ENDPOINT_TABLE, ['endpoint_id'], ['id'], ['onDelete' => 'CASCADE']);
    }

    public function down(Schema $schema): void
    {
        $schema->dropTable(self::ROUTE_TABLE);
        $schema->getTable(self::ENDPOINT_TABLE)->dropColumn(self::MODE_COLUMN);
    }

    /** Adds the platform's SQL that turns the schema $from into $to. */
    private function addAlterSql(Schema $from, Schema $to): void
    {
        $diff = $this->connection->createSchemaManager()->createComparator()->compareSchemas($from, $to);
        foreach ($this->platform->getAlterSchemaSQL($diff) as $sql) {
            $this->addSql($sql);
        }
    }
}
