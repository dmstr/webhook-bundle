<?php

// file generated with AI assistance: Claude Code - 2026-12-01 18:13:05 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\Doctrine;

use Dmstr\Webhook\Entity\WebhookEvent;
use Doctrine\Bundle\DoctrineBundle\Attribute\AsDoctrineListener;
use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\DBAL\Platforms\MySQL80Platform;
use Doctrine\ORM\Tools\Event\GenerateSchemaEventArgs;
use Doctrine\ORM\Tools\ToolEvents;

/**
 * Exact comparison of `webhook_event.dedupe_key` on MySQL and MariaDB.
 *
 * The unique index on (`endpoint_id`, `dedupe_key`) stores each delivery
 * once. PostgreSQL compares text exactly, so keys that differ only in letter
 * case, accents or trailing spaces are different keys there. A MySQL column
 * with the usual `utf8mb4_unicode_ci` collation would treat them as equal
 * and drop the second delivery as a duplicate. The migration
 * `Dmstr\Webhook\Migrations\Version20261201180000` gives the column a binary
 * collation on MySQL; this listener adds the same collation to the schema
 * the ORM generates from the mapping, so `doctrine:schema:validate`,
 * `doctrine:schema:update` and `doctrine:migrations:diff` see no difference.
 *
 * Only the MySQL platforms get the option. On every other platform the
 * generated schema stays exactly what the mapping describes, so the
 * PostgreSQL schema and its diff do not change.
 */
#[AsDoctrineListener(event: ToolEvents::postGenerateSchema)]
final class DedupeKeyCollationListener
{
    public const string COLUMN = 'dedupe_key';

    public function postGenerateSchema(GenerateSchemaEventArgs $args): void
    {
        $schema = $args->getSchema();
        if (!$schema->hasTable(WebhookEvent::TABLE)) {
            return;
        }
        $table = $schema->getTable(WebhookEvent::TABLE);
        if (!$table->hasColumn(self::COLUMN)) {
            return;
        }

        $collation = self::collation($args->getEntityManager()->getConnection()->getDatabasePlatform());
        if (null !== $collation) {
            // Only the collation: DBAL's MySQL comparator derives the
            // character set (utf8mb4) from it, as it does for the column
            // it reads from the database.
            $table->getColumn(self::COLUMN)->setPlatformOption('collation', $collation);
        }
    }

    /**
     * The collation of `dedupe_key` on $platform; null where the bundle sets
     * none (every platform but MySQL and MariaDB).
     *
     * MySQL 8 gets `utf8mb4_0900_bin`: binary and NO PAD, so trailing spaces
     * count as on PostgreSQL. Older MySQL versions and MariaDB, which lack
     * that collation, get `utf8mb4_bin`, which is binary but PAD SPACE
     * (keys that differ only in trailing spaces are equal there).
     */
    public static function collation(AbstractPlatform $platform): ?string
    {
        return match (true) {
            $platform instanceof MySQL80Platform => 'utf8mb4_0900_bin',
            $platform instanceof AbstractMySQLPlatform => 'utf8mb4_bin',
            default => null,
        };
    }
}
