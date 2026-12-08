<?php

// file generated with AI assistance: Claude Code - 2026-12-08 09:35:07 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\Migrations;

use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\DBAL\Types\Types;
use Doctrine\Migrations\AbstractMigration;

/**
 * Classifier fallback: the columns of `webhook_event` for the route origin,
 * the filter attributes and the claim of a classification attempt, and the
 * classifier rate limit of `webhook_endpoint`
 * ({@see \Dmstr\Webhook\Entity\WebhookEvent},
 * {@see \Dmstr\Webhook\Entity\WebhookEndpoint}).
 *
 *  - `webhook_event.route_origin`: who chose the route, `rule` or
 *    `classifier`; nullable without a default. Existing events keep null.
 *  - `webhook_event.attributes`: the adapter's filter attributes of the
 *    event (JSON), written once with the row; nullable without a default.
 *  - `webhook_event.classify_claimed_at`: when a classification attempt
 *    claimed the classifying event (the lease); nullable without a default.
 *  - `webhook_endpoint.classifier_rate_limit`: classifier runs per hour;
 *    NOT NULL with the default 20, so existing endpoints get 20 and inserts
 *    that do not name the column get it too.
 *
 * The migration adds columns only and writes no row: the default fills the
 * rate limit of existing endpoints, and no route origin is backfilled.
 *
 * No index: a classification claims a single event by its id, and the
 * catch-up selects by `status` (indexed) and `received_at` (indexed).
 *
 * Written with the Schema API, so it runs on every platform Doctrine
 * supports. Order: it changes the tables of `Version20261127220000`, which
 * sorts before this class.
 */
final class Version20261208093500 extends AbstractMigration
{
    private const string EVENT_TABLE = 'webhook_event';
    private const string ENDPOINT_TABLE = 'webhook_endpoint';
    private const string ORIGIN_COLUMN = 'route_origin';
    private const string ATTRIBUTES_COLUMN = 'attributes';
    private const string CLAIM_COLUMN = 'classify_claimed_at';
    private const string RATE_LIMIT_COLUMN = 'classifier_rate_limit';

    public function getDescription(): string
    {
        return 'Add webhook_event.route_origin, webhook_event.attributes, webhook_event.classify_claimed_at and webhook_endpoint.classifier_rate_limit (of dmstr/webhook-bundle)';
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
        $event = $schema->getTable(self::EVENT_TABLE);
        $event->addColumn(self::ORIGIN_COLUMN, Types::STRING, ['length' => 20, 'notnull' => false]);
        $event->addColumn(self::ATTRIBUTES_COLUMN, Types::JSON, ['notnull' => false]);
        $event->addColumn(self::CLAIM_COLUMN, Types::DATETIMETZ_IMMUTABLE, ['notnull' => false]);

        $schema->getTable(self::ENDPOINT_TABLE)
            ->addColumn(self::RATE_LIMIT_COLUMN, Types::INTEGER, ['notnull' => true, 'default' => 20]);
    }

    public function down(Schema $schema): void
    {
        $schema->getTable(self::ENDPOINT_TABLE)->dropColumn(self::RATE_LIMIT_COLUMN);

        $event = $schema->getTable(self::EVENT_TABLE);
        $event->dropColumn(self::CLAIM_COLUMN);
        $event->dropColumn(self::ATTRIBUTES_COLUMN);
        $event->dropColumn(self::ORIGIN_COLUMN);
    }
}
