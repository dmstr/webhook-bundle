<?php

// file generated with AI assistance: Claude Code - 2026-12-05 22:55:04 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\Migrations;

use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\DBAL\Types\Types;
use Doctrine\Migrations\AbstractMigration;

/**
 * Process start of routed events: the columns of `webhook_event` for the
 * claim of a start attempt and the references of the event context
 * ({@see \Dmstr\Webhook\Entity\WebhookEvent}).
 *
 *  - `start_claimed_at`: when a start attempt claimed the routed event (the
 *    lease); the process instance id has its column since
 *    `Version20261127220000`.
 *  - `project_kind`/`project_id`, `target_kind`/`target_id`,
 *    `note_kind`/`note_id`, `discussion_kind`/`discussion_id`: the
 *    references of the event context, kind and id per role.
 *
 * Every column is nullable without a default: existing events have neither
 * a claim nor stored references, so the migration adds columns only and
 * writes no row.
 *
 * No index: the catch-up of routed events without instance selects by
 * `status`, which `idx_webhook_event_status` covers, and `routed` is a
 * transient status (an event leaves it when its instance starts or the
 * start fails), so the few rows it selects are filtered by `received_at`,
 * `process_instance_id` and `start_claimed_at` without another index.
 *
 * Written with the Schema API, so it runs on every platform Doctrine
 * supports. Order: it changes the table of `Version20261127220000`, which
 * sorts before this class.
 */
final class Version20261205225504 extends AbstractMigration
{
    private const string TABLE = 'webhook_event';
    /** Length of a reference kind (`WebhookEvent::MAX_REFERENCE_KIND_LENGTH` when written). */
    private const int KIND_LENGTH = 50;
    /** Length of a reference id (`WebhookEvent::MAX_REFERENCE_LENGTH` when written). */
    private const int ID_LENGTH = 255;
    private const array ROLES = ['project', 'target', 'note', 'discussion'];
    private const string CLAIM_COLUMN = 'start_claimed_at';

    public function getDescription(): string
    {
        return 'Add webhook_event.start_claimed_at and the reference columns of the event context (of dmstr/webhook-bundle)';
    }

    /**
     * DDL on MySQL commits implicitly, so a transaction there would protect
     * nothing; PostgreSQL adds all columns or none.
     */
    public function isTransactional(): bool
    {
        return !$this->platform instanceof AbstractMySQLPlatform;
    }

    public function up(Schema $schema): void
    {
        $table = $schema->getTable(self::TABLE);
        $table->addColumn(self::CLAIM_COLUMN, Types::DATETIMETZ_IMMUTABLE, ['notnull' => false]);
        foreach (self::ROLES as $role) {
            $table->addColumn($role.'_kind', Types::STRING, ['length' => self::KIND_LENGTH, 'notnull' => false]);
            $table->addColumn($role.'_id', Types::STRING, ['length' => self::ID_LENGTH, 'notnull' => false]);
        }
    }

    public function down(Schema $schema): void
    {
        $table = $schema->getTable(self::TABLE);
        foreach (array_reverse(self::ROLES) as $role) {
            $table->dropColumn($role.'_id');
            $table->dropColumn($role.'_kind');
        }
        $table->dropColumn(self::CLAIM_COLUMN);
    }
}
