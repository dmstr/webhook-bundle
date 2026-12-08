<?php

// file generated with AI assistance: Claude Code - 2026-12-08 09:32:22 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\Retention;

use Dmstr\Webhook\Entity\WebhookEvent;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Types\Types;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Uid\Uuid;

/**
 * The retention of webhook events: deletes every event received before the
 * cutoff, now minus the retention in days, whatever its status and its
 * endpoint. An event received exactly at the cutoff stays (`<`, not `<=`).
 * Used by `POST /api/admin/webhook_events/prune`, the console twin
 * `webhook:event:prune` and the message {@see PruneWebhookEvents}.
 *
 * Batches: the run selects at most {@see self::BATCH_SIZE} ids of events
 * before the cutoff, oldest first, and deletes exactly those, until a
 * selection comes back short:
 *
 *     SELECT id FROM webhook_event WHERE received_at < :before
 *     ORDER BY received_at ASC, id ASC
 *     LIMIT :batch                       -- setMaxResults(), never dialect SQL
 *
 *     DELETE FROM webhook_event
 *     WHERE id IN (:id0, :id1, ...) AND received_at < :before
 *
 * Each DELETE runs on its own (autocommit), so a big run holds no long locks
 * and writes no single huge transaction to the binary log (a row-based
 * MySQL binlog records every deleted row with its payload). Each id is bound
 * as its own parameter of the DBAL type `uuid` (native UUID on PostgreSQL,
 * BINARY(16) on MySQL), as {@see \Dmstr\Webhook\Intake\EventStore} binds
 * ids; the bound value of the cutoff is the same in both statements.
 *
 * The dry run deletes nothing and counts the events a real run with the same
 * clock would delete:
 *
 *     SELECT COUNT(*) FROM webhook_event WHERE received_at < :before
 *
 * Time zones: `received_at` is written by
 * {@see \Dmstr\Webhook\Intake\EventStore::insert()} in PHP's default time
 * zone, so the cutoff is bound in that zone and as
 * `datetimetz_immutable`, as {@see \Dmstr\Webhook\Intake\EventStore::startCatchUpCandidates()}
 * binds its bounds (a MySQL DATETIME stores no offset; PostgreSQL compares
 * instants either way). The column has second precision, so the cutoff is
 * cut to whole seconds before it is bound and reported.
 *
 * The time is the host's `clock` service (optional; the system time without
 * it). One log line on the channel `webhook` per run, with counts only
 * (days, deleted, batches, dry run); never a payload or another column of
 * an event.
 */
final readonly class WebhookEventPruner
{
    /** The default retention in days (configuration `dmstr_webhook.retention.days`). */
    public const int DEFAULT_DAYS = 90;
    /** The longest retention in days (100 years): a longer one would move the cutoff out of the range of a database timestamp. */
    public const int MAX_DAYS = 36500;
    /**
     * Events deleted per DELETE statement: small, because a row-based MySQL
     * binlog records every deleted row with its payload (up to 1 MiB each),
     * and each statement is its own transaction.
     */
    public const int BATCH_SIZE = 100;

    public const string PRUNED_MESSAGE = 'Webhook events pruned.';
    public const string DRY_RUN_MESSAGE = 'Webhook events counted for pruning (dry run).';

    /**
     * @param int $defaultDays the retention when a run names none (`dmstr_webhook.retention.days`), 1 to {@see self::MAX_DAYS}
     * @param int $batchSize   the events per DELETE statement, at least 1
     */
    public function __construct(
        private Connection $connection,
        private LoggerInterface $webhookLogger,
        private ?ClockInterface $clock = null,
        private int $defaultDays = self::DEFAULT_DAYS,
        private int $batchSize = self::BATCH_SIZE,
    ) {
        self::assertDays($defaultDays);
        if ($batchSize < 1) {
            throw new \InvalidArgumentException('The batch size must be at least one.');
        }
    }

    /** The retention in days when a run names none. */
    public function defaultDays(): int
    {
        return $this->defaultDays;
    }

    /**
     * The cutoff of a run with $days: the clock's now in PHP's default time
     * zone minus $days days, cut to whole seconds.
     *
     * @param int|null $days the retention in days, 1 to {@see self::MAX_DAYS}; null is {@see self::defaultDays()}
     *
     * @throws \InvalidArgumentException for a retention out of range
     */
    public function cutoff(?int $days = null): \DateTimeImmutable
    {
        $days ??= $this->defaultDays;
        self::assertDays($days);

        $zone = new \DateTimeZone(date_default_timezone_get());
        $before = ($this->clock?->now() ?? new \DateTimeImmutable())
            ->setTimezone($zone)
            ->modify(\sprintf('-%d days', $days));

        return new \DateTimeImmutable('@'.$before->getTimestamp())->setTimezone($zone);
    }

    /**
     * Deletes every event received before {@see self::cutoff()}, in batches
     * (see the class comment); with $dryRun deletes nothing and counts them.
     *
     * @param int|null $days the retention in days, 1 to {@see self::MAX_DAYS}; null is {@see self::defaultDays()}
     *
     * @throws \InvalidArgumentException for a retention out of range
     */
    public function prune(?int $days = null, bool $dryRun = false): WebhookEventPruneResult
    {
        $days ??= $this->defaultDays;
        $before = $this->cutoff($days);

        if ($dryRun) {
            $count = (int) $this->connection->fetchOne(
                'SELECT COUNT(*) FROM '.WebhookEvent::TABLE.' WHERE received_at < :before',
                ['before' => $before],
                ['before' => Types::DATETIMETZ_IMMUTABLE],
            );
            $this->webhookLogger->info(self::DRY_RUN_MESSAGE, ['days' => $days, 'deleted' => $count, 'dry_run' => true]);

            return new WebhookEventPruneResult($days, $before, $count, true);
        }

        $deleted = 0;
        $batches = 0;
        do {
            $ids = $this->batch($before);
            if ([] !== $ids) {
                $deleted += $this->delete($ids, $before);
                ++$batches;
            }
        } while (\count($ids) >= $this->batchSize);

        $this->webhookLogger->info(self::PRUNED_MESSAGE, ['days' => $days, 'deleted' => $deleted, 'batches' => $batches, 'dry_run' => false]);

        return new WebhookEventPruneResult($days, $before, $deleted, false);
    }

    /**
     * The ids of at most one batch of events before the cutoff, oldest first.
     *
     * @return list<Uuid>
     */
    private function batch(\DateTimeImmutable $before): array
    {
        $values = $this->connection->createQueryBuilder()
            ->select('id')
            ->from(WebhookEvent::TABLE)
            ->where('received_at < :before')
            ->orderBy('received_at', 'ASC')
            ->addOrderBy('id', 'ASC')
            ->setMaxResults($this->batchSize)
            ->setParameter('before', $before, Types::DATETIMETZ_IMMUTABLE)
            ->executeQuery()
            ->fetchFirstColumn();

        $ids = [];
        foreach ($values as $value) {
            $id = $this->connection->convertToPHPValue($value, 'uuid');
            if ($id instanceof Uuid) {
                $ids[] = $id;
            }
        }

        return $ids;
    }

    /**
     * Deletes the events of one batch that are still before the cutoff; the
     * number of rows deleted (an event deleted meanwhile by a concurrent run
     * counts there, not here).
     *
     * @param non-empty-list<Uuid> $ids
     */
    private function delete(array $ids, \DateTimeImmutable $before): int
    {
        $query = $this->connection->createQueryBuilder()->delete(WebhookEvent::TABLE);
        $placeholders = [];
        foreach ($ids as $index => $id) {
            $placeholders[] = ':id'.$index;
            $query->setParameter('id'.$index, $id, 'uuid');
        }

        return (int) $query
            ->where($query->expr()->in('id', $placeholders))
            ->andWhere('received_at < :before')
            ->setParameter('before', $before, Types::DATETIMETZ_IMMUTABLE)
            ->executeStatement();
    }

    private static function assertDays(int $days): void
    {
        if ($days < 1 || $days > self::MAX_DAYS) {
            throw new \InvalidArgumentException(\sprintf('The retention must be 1 to %d days.', self::MAX_DAYS));
        }
    }
}
