<?php

// file generated with AI assistance: Claude Code - 2026-12-01 18:13:05 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\Migrations;

use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Platforms\MySQL80Platform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * MySQL and MariaDB only: `webhook_event.dedupe_key` compares exactly, and
 * `webhook_event.payload` holds the full body cap of 1 MiB.
 *
 * - `dedupe_key` gets a binary collation (`utf8mb4_0900_bin` on MySQL 8,
 *   `utf8mb4_bin` on older MySQL and MariaDB), so the unique index on
 *   (`endpoint_id`, `dedupe_key`) no longer treats keys that differ in
 *   letter case or accents as one delivery. The collation must stay equal
 *   to {@see \Dmstr\Webhook\Doctrine\DedupeKeyCollationListener::collation()},
 *   which adds it to the schema the ORM generates; it is written out here
 *   because a migration must not change when that code changes later.
 * - `payload` becomes LONGTEXT. The migration `Version20261127220000`
 *   already creates it as LONGTEXT (DBAL maps a TEXT column without length
 *   to LONGTEXT on MySQL); this step only corrects a table created in
 *   another way with a shorter TEXT type, and changes nothing otherwise.
 *
 * Every other platform keeps its schema: there `up()` and `down()` change
 * nothing, Doctrine Migrations logs that the migration produced no SQL and
 * records it as executed. A skipIf() would not record it, so the migration
 * would stay pending forever.
 *
 * Written with the Schema API; DBAL's MySQL comparator turns the changed
 * column options into `ALTER TABLE ... CHANGE`.
 */
final class Version20261201180000 extends AbstractMigration
{
    private const string TABLE = 'webhook_event';

    public function getDescription(): string
    {
        return 'MySQL/MariaDB: binary collation for webhook_event.dedupe_key, LONGTEXT payload (of dmstr/webhook-bundle); no change on other platforms';
    }

    /**
     * DDL on MySQL commits implicitly, so a transaction around it would
     * protect nothing.
     */
    public function isTransactional(): bool
    {
        return false;
    }

    public function up(Schema $schema): void
    {
        if (!$this->platform instanceof AbstractMySQLPlatform) {
            return;
        }

        $table = $schema->getTable(self::TABLE);
        $table->getColumn('dedupe_key')
            ->setPlatformOption('charset', 'utf8mb4')
            ->setPlatformOption('collation', $this->platform instanceof MySQL80Platform ? 'utf8mb4_0900_bin' : 'utf8mb4_bin');
        // No length: LONGTEXT on MySQL.
        $table->getColumn('payload')->setLength(null);
    }

    /**
     * Gives `dedupe_key` the table's default character set and collation
     * back. The payload stays LONGTEXT, the type the first migration creates.
     */
    public function down(Schema $schema): void
    {
        if (!$this->platform instanceof AbstractMySQLPlatform) {
            return;
        }

        $column = $schema->getTable(self::TABLE)->getColumn('dedupe_key');
        $options = $column->getPlatformOptions();
        unset($options['charset'], $options['collation']);
        $column->setPlatformOptions($options);
    }
}
