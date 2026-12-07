<?php

// file generated with AI assistance: Claude Code - 2026-12-07 12:00:00 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\Migrations;

use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\DBAL\Types\Types;
use Doctrine\Migrations\AbstractMigration;

/**
 * Answer of started events: the columns of `webhook_event` for the claim of
 * an answer attempt and the attempt counter
 * ({@see \Dmstr\Webhook\Entity\WebhookEvent}).
 *
 *  - `answer_claimed_at`: when an answer attempt claimed the started event
 *    (the lease); nullable without a default.
 *  - `answer_attempts`: how many answer attempts claimed the event; NOT NULL
 *    with the default 0, so existing events get 0 and inserts that do not
 *    name the column (the intake's) count from 0.
 *
 * The migration adds columns only and writes no row: the default fills the
 * counter of existing events.
 *
 * No index: the answer claims a single event by its id.
 *
 * Written with the Schema API, so it runs on every platform Doctrine
 * supports. Order: it changes the table of `Version20261127220000`, which
 * sorts before this class.
 */
final class Version20261207120000 extends AbstractMigration
{
    private const string TABLE = 'webhook_event';
    private const string CLAIM_COLUMN = 'answer_claimed_at';
    private const string ATTEMPTS_COLUMN = 'answer_attempts';

    public function getDescription(): string
    {
        return 'Add webhook_event.answer_claimed_at and webhook_event.answer_attempts (of dmstr/webhook-bundle)';
    }

    /**
     * DDL on MySQL commits implicitly, so a transaction there would protect
     * nothing; PostgreSQL adds both columns or none.
     */
    public function isTransactional(): bool
    {
        return !$this->platform instanceof AbstractMySQLPlatform;
    }

    public function up(Schema $schema): void
    {
        $table = $schema->getTable(self::TABLE);
        $table->addColumn(self::CLAIM_COLUMN, Types::DATETIMETZ_IMMUTABLE, ['notnull' => false]);
        $table->addColumn(self::ATTEMPTS_COLUMN, Types::INTEGER, ['notnull' => true, 'default' => 0]);
    }

    public function down(Schema $schema): void
    {
        $table = $schema->getTable(self::TABLE);
        $table->dropColumn(self::ATTEMPTS_COLUMN);
        $table->dropColumn(self::CLAIM_COLUMN);
    }
}
