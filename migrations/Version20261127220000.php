<?php

// file generated with AI assistance: Claude Code - 2026-11-27 21:41:27 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\DBAL\Types\Types;
use Doctrine\Migrations\AbstractMigration;

/**
 * Tables `webhook_endpoint` ({@see \Dmstr\Webhook\Entity\WebhookEndpoint})
 * and `webhook_event` ({@see \Dmstr\Webhook\Entity\WebhookEvent}).
 *
 * Written with the Schema API instead of SQL, so the migration runs on every
 * platform Doctrine supports (PostgreSQL, MySQL/MariaDB) and produces the
 * schema the ORM mapping describes. The connection columns reference
 * `dmstr_api_configuration` of dmstr/api-configuration-bundle, which must be
 * migrated first.
 *
 * Order: Doctrine Migrations sorts all registered migrations by their fully
 * qualified class name (`AlphabeticalComparator`), not by the timestamp
 * alone, and the bundle ships no custom comparator. The foreign keys hold
 * because `Dmstr\ApiConfiguration\Migrations\...` sorts before
 * `Dmstr\Webhook\Migrations\...` ("A" < "W"). Keep the namespace; the
 * integration test `MigrationOrderTest` guards the order. A host
 * application with its own comparator has to keep that order as well.
 */
final class Version20261127220000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Create webhook_endpoint and webhook_event (of dmstr/webhook-bundle)';
    }

    public function up(Schema $schema): void
    {
        $endpoint = $schema->createTable('webhook_endpoint');
        $endpoint->addColumn('id', 'uuid', ['notnull' => true]);
        $endpoint->addColumn('slug', Types::STRING, ['length' => 100]);
        $endpoint->addColumn('source_type', Types::STRING, ['length' => 50]);
        $endpoint->addColumn('secret_ciphertext', Types::TEXT, ['notnull' => false]);
        $endpoint->addColumn('secret_changed_at', Types::DATETIMETZ_IMMUTABLE, ['notnull' => false]);
        $endpoint->addColumn('active', Types::BOOLEAN, ['default' => true]);
        $endpoint->addColumn('actor_id', Types::STRING, ['length' => 190, 'notnull' => false]);
        $endpoint->addColumn('actor_handle', Types::STRING, ['length' => 190, 'notnull' => false]);
        $endpoint->addColumn('allowed_actor_ids', Types::JSON);
        $endpoint->addColumn('actor_rate_limit', Types::INTEGER, ['default' => 20]);
        $endpoint->addColumn('ip_allowlist', Types::JSON);
        $endpoint->addColumn('flowable_connection_id', 'uuid', ['notnull' => false]);
        $endpoint->addColumn('reply_connection_id', 'uuid', ['notnull' => false]);
        $endpoint->addColumn('classifier_agent', Types::STRING, ['length' => 255, 'notnull' => false]);
        $endpoint->addColumn('body_cap', Types::INTEGER, ['notnull' => false]);
        $endpoint->addColumn('rate_limit', Types::INTEGER, ['notnull' => false]);
        $endpoint->addColumn('created_at', Types::DATETIMETZ_IMMUTABLE);
        $endpoint->addColumn('updated_at', Types::DATETIMETZ_IMMUTABLE);
        $endpoint->setPrimaryKey(['id']);
        $endpoint->addUniqueIndex(['slug'], 'uniq_webhook_endpoint_slug');
        // Unnamed like the indexes and foreign keys of the ORM's join
        // columns, so both generate the same names.
        $endpoint->addIndex(['flowable_connection_id']);
        $endpoint->addIndex(['reply_connection_id']);
        $endpoint->addForeignKeyConstraint('dmstr_api_configuration', ['flowable_connection_id'], ['id'], ['onDelete' => 'SET NULL']);
        $endpoint->addForeignKeyConstraint('dmstr_api_configuration', ['reply_connection_id'], ['id'], ['onDelete' => 'SET NULL']);

        $event = $schema->createTable('webhook_event');
        $event->addColumn('id', 'uuid', ['notnull' => true]);
        $event->addColumn('endpoint_id', 'uuid', ['notnull' => true]);
        $event->addColumn('source', Types::STRING, ['length' => 255]);
        $event->addColumn('type', Types::STRING, ['length' => 190]);
        $event->addColumn('event_time', Types::DATETIMETZ_IMMUTABLE, ['notnull' => false]);
        $event->addColumn('status', Types::STRING, ['length' => 20, 'default' => 'received']);
        $event->addColumn('reason', Types::STRING, ['length' => 255, 'notnull' => false]);
        $event->addColumn('dedupe_key', Types::STRING, ['length' => 255]);
        $event->addColumn('route', Types::STRING, ['length' => 255, 'notnull' => false]);
        $event->addColumn('process_instance_id', Types::STRING, ['length' => 255, 'notnull' => false]);
        $event->addColumn('reply_reference', Types::STRING, ['length' => 255, 'notnull' => false]);
        $event->addColumn('error', Types::TEXT, ['notnull' => false]);
        $event->addColumn('payload', Types::TEXT);
        $event->addColumn('received_at', Types::DATETIMETZ_IMMUTABLE);
        $event->setPrimaryKey(['id']);
        $event->addUniqueIndex(['endpoint_id', 'dedupe_key'], 'uniq_webhook_event_endpoint_dedupe');
        $event->addIndex(['received_at'], 'idx_webhook_event_received_at');
        $event->addIndex(['status'], 'idx_webhook_event_status');
        $event->addIndex(['endpoint_id']);
        $event->addForeignKeyConstraint('webhook_endpoint', ['endpoint_id'], ['id'], ['onDelete' => 'CASCADE']);
    }

    public function down(Schema $schema): void
    {
        $schema->dropTable('webhook_event');
        $schema->dropTable('webhook_endpoint');
    }
}

// - revised 2026-11-30 (comment on the migration order)
