<?php

// file generated with AI assistance: Claude Code - 2026-11-27 22:08:51 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\Intake;

use Dmstr\Webhook\Adapter\WebhookRemoteEvent;
use Dmstr\Webhook\Entity\WebhookEndpoint;
use Dmstr\Webhook\Entity\WebhookEvent;
use Dmstr\Webhook\Model\EventContext;
use Dmstr\Webhook\Model\Reference;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\RemoteEvent\RemoteEvent;
use Symfony\Component\Uid\Uuid;

/**
 * Writes `webhook_event` rows through DBAL, not through the ORM.
 *
 * {@see self::insert()}: one insert per accepted event. A unique violation
 * on (`endpoint_id`, `dedupe_key`) is the duplicate of an earlier (or
 * concurrent) delivery, and a failed ORM flush would close the
 * EntityManager. The insert runs outside a transaction, so the violation
 * leaves the connection usable. An event the intake decides on before
 * storing it (an ignored one) is inserted with its final status and reason,
 * so it is written exactly once. The references of the event context
 * (project, target, note, discussion; kind and id each) go into the same
 * insert, so they need no second write.
 *
 * {@see self::transition()}: the way the bundle changes the status of a
 * stored event, one conditional `UPDATE … WHERE id = ? AND status = ?`
 * with the origin status (`received` unless the caller names another one).
 * It never leaves a terminal status and never moves an event to its origin
 * or back to `received`, so it is race-free: of two concurrent transitions
 * from the same origin exactly one changes the row.
 *
 * The process start of a routed event
 * ({@see \Dmstr\Webhook\Process\Start\ProcessStarter}) reads its columns
 * ({@see self::startCandidate()}), claims it for one attempt
 * ({@see self::claimStart()}, a lease in `start_claimed_at`; the status
 * stays `routed`), releases the claim of a failed attempt
 * ({@see self::releaseStart()}), records the instance (`routed` →
 * `started`, {@see self::recordStart()}) or ends it (`routed` → `failed`,
 * {@see self::failStart()}); each write is one conditional update from
 * `routed` without instance. The catch-up of the process start selects the
 * routed events without instance that no attempt holds
 * ({@see self::startCatchUpCandidates()}).
 *
 * All are plain DBAL calls with the id bound as type `uuid` (native UUID on
 * PostgreSQL, BINARY(16) on MySQL) and timestamps computed in PHP and bound
 * as `datetimetz_immutable`, portable to every Doctrine platform.
 */
final readonly class EventStore
{
    /** The statuses an event never leaves: no transition starts from one of them. */
    private const array TERMINAL_STATUSES = [
        WebhookEvent::STATUS_IGNORED,
        WebhookEvent::STATUS_COMPLETED,
        WebhookEvent::STATUS_FAILED,
        WebhookEvent::STATUS_HANDLED,
    ];

    /** The roles of the reference columns (`<role>_kind`, `<role>_id`). */
    private const array REFERENCE_ROLES = ['project', 'target', 'note', 'discussion'];

    public function __construct(private EntityManagerInterface $entityManager)
    {
    }

    /**
     * @param string            $payload the raw request body
     * @param string            $status  the status of the new row: `received`, unless the intake decided on the event already
     * @param string|null       $reason  why the event has that status (e.g. an {@see \Dmstr\Webhook\Model\IgnoreReason} value)
     * @param EventContext|null $context the adapter's context of the event; its references (identifiers only) are stored with the row, null stores none
     *
     * @return Uuid|null the id of the new event row; null for a duplicate
     */
    public function insert(WebhookEndpoint $endpoint, RemoteEvent $event, string $source, string $payload, string $status = WebhookEvent::STATUS_RECEIVED, ?string $reason = null, ?EventContext $context = null): ?Uuid
    {
        self::assertStatus($status);
        $id = Uuid::v7();

        try {
            $this->entityManager->getConnection()->insert(WebhookEvent::TABLE, [
                'id' => $id,
                'endpoint_id' => $endpoint->getId(),
                'source' => mb_substr($source, 0, WebhookEvent::MAX_SOURCE_LENGTH),
                'type' => mb_substr($event->getName(), 0, WebhookEvent::MAX_TYPE_LENGTH),
                'event_time' => WebhookRemoteEvent::timeOf($event),
                'status' => $status,
                'reason' => self::clipReason($reason),
                'dedupe_key' => self::dedupeKey($event->getId()),
                'payload' => $payload,
                'received_at' => new \DateTimeImmutable(),
            ] + self::referenceColumns($context), [
                'id' => 'uuid',
                'endpoint_id' => 'uuid',
                'event_time' => Types::DATETIMETZ_IMMUTABLE,
                'received_at' => Types::DATETIMETZ_IMMUTABLE,
            ]);
        } catch (UniqueConstraintViolationException) {
            return null;
        }

        return $id;
    }

    /**
     * Moves the event from $from (`received` by default) to $status with
     * $reason (and, for `routed`, the route id) in one conditional update.
     * Nothing happens when the event does not exist or is not in $from.
     *
     * @param string|null $reason null clears the reason
     * @param string|null $route  the id (RFC 4122) of the matching route; the column is written only when given
     * @param string      $from   the origin status the event must have; not terminal (`ignored`, `completed`, `failed`, `handled`) and not $status
     *
     * @return bool whether this call changed the row
     */
    public function transition(Uuid $eventId, string $status, ?string $reason = null, ?string $route = null, string $from = WebhookEvent::STATUS_RECEIVED): bool
    {
        self::assertStatus($status);
        self::assertStatus($from);
        if (WebhookEvent::STATUS_RECEIVED === $status) {
            throw new \InvalidArgumentException('An event cannot move to the status "received".');
        }
        if ($from === $status) {
            throw new \InvalidArgumentException(\sprintf('An event cannot move from the status "%s" to itself.', $from));
        }
        if (\in_array($from, self::TERMINAL_STATUSES, true)) {
            throw new \InvalidArgumentException(\sprintf('An event cannot leave the terminal status "%s".', $from));
        }

        $data = ['status' => $status, 'reason' => self::clipReason($reason)];
        if (null !== $route) {
            $data['route'] = mb_substr($route, 0, WebhookEvent::MAX_REFERENCE_LENGTH);
        }

        // The status always changes ($from !== $status), so the affected rows
        // equal the matched rows on MySQL too (which counts changed rows by
        // default).
        $changed = $this->entityManager->getConnection()->update(
            WebhookEvent::TABLE,
            $data,
            ['id' => $eventId, 'status' => $from],
            ['id' => 'uuid'],
        );

        return (int) $changed > 0;
    }

    /**
     * The columns of an event the process start needs, read through DBAL
     * (no ORM state, never the payload): `endpoint_id` (as a {@see Uuid}),
     * `status`, `route`, `dedupe_key`, `process_instance_id` and the
     * reference columns (`<role>_kind`, `<role>_id`); null when the event
     * does not exist.
     *
     * @return array<string, mixed>|null
     */
    public function startCandidate(Uuid $eventId): ?array
    {
        $connection = $this->entityManager->getConnection();
        $columns = ['endpoint_id', 'status', 'route', 'dedupe_key', 'process_instance_id'];
        foreach (self::REFERENCE_ROLES as $role) {
            $columns[] = $role.'_kind';
            $columns[] = $role.'_id';
        }

        $row = $connection->fetchAssociative(
            'SELECT '.implode(', ', $columns).' FROM '.WebhookEvent::TABLE.' WHERE id = :id',
            ['id' => $eventId],
            ['id' => 'uuid'],
        );
        if (false === $row) {
            return null;
        }
        $row['endpoint_id'] = $connection->convertToPHPValue($row['endpoint_id'], 'uuid');

        return $row;
    }

    /**
     * Claims a routed event without process instance for one start attempt,
     * in one conditional update:
     *
     *     UPDATE webhook_event SET start_claimed_at = :now
     *     WHERE id = :id AND status = 'routed' AND process_instance_id IS NULL
     *       AND (start_claimed_at IS NULL OR start_claimed_at < :expired)
     *
     * with `:expired` = $now minus $leaseSeconds. The status stays `routed`
     * until the instance id is recorded ({@see self::recordStart()}), so an
     * attempt that dies after its claim leaves an event that a later attempt
     * claims again once the lease expired. Of two concurrent claims exactly
     * one changes the row.
     *
     * Affected rows: MySQL counts changed rows, not matched ones, and the
     * column has second precision (DATETIME on MySQL, TIMESTAMP(0) on
     * PostgreSQL; the bound value carries no fraction). A row matches only
     * while its claim is null or older than $now minus the lease (at least
     * one second), so the value written ($now) always differs from the
     * stored one: every match changes the row and counts on both platforms.
     * A second claim in the same second does not match at all, because the
     * first one's $now is not older than $now minus the lease.
     *
     * The timestamps are written and compared in UTC (a MySQL DATETIME stores
     * no offset), so workers with different default time zones agree.
     *
     * @param int $leaseSeconds how long a claim blocks other attempts; at least 1
     *
     * @return bool whether this call claimed the event
     */
    public function claimStart(Uuid $eventId, \DateTimeImmutable $now, int $leaseSeconds): bool
    {
        if ($leaseSeconds < 1) {
            throw new \InvalidArgumentException('The lease of a start claim must be at least one second.');
        }
        $now = self::utc($now);

        $changed = $this->entityManager->getConnection()->executeStatement(
            'UPDATE '.WebhookEvent::TABLE.' SET start_claimed_at = :now'
            .' WHERE id = :id AND status = :routed AND process_instance_id IS NULL'
            .' AND (start_claimed_at IS NULL OR start_claimed_at < :expired)',
            [
                'now' => $now,
                'id' => $eventId,
                'routed' => WebhookEvent::STATUS_ROUTED,
                'expired' => $now->modify(\sprintf('-%d seconds', $leaseSeconds)),
            ],
            [
                'now' => Types::DATETIMETZ_IMMUTABLE,
                'id' => 'uuid',
                'expired' => Types::DATETIMETZ_IMMUTABLE,
            ],
        );

        return (int) $changed > 0;
    }

    /**
     * Gives up the claim of a failed start attempt, so that its retry claims
     * the event at once instead of after the lease:
     *
     *     UPDATE webhook_event SET start_claimed_at = NULL
     *     WHERE id = :id AND status = 'routed' AND process_instance_id IS NULL
     *       AND start_claimed_at = :claimedAt
     *
     * Only the attempt's own claim ($claimedAt, the $now of its
     * {@see self::claimStart()}) is released, never a later claim of another
     * attempt. The value always changes (to null), so the affected rows are
     * the matched rows on MySQL too.
     *
     * @return bool whether this call released the claim
     */
    public function releaseStart(Uuid $eventId, \DateTimeImmutable $claimedAt): bool
    {
        $changed = $this->entityManager->getConnection()->executeStatement(
            'UPDATE '.WebhookEvent::TABLE.' SET start_claimed_at = NULL'
            .' WHERE id = :id AND status = :routed AND process_instance_id IS NULL AND start_claimed_at = :claimedAt',
            [
                'id' => $eventId,
                'routed' => WebhookEvent::STATUS_ROUTED,
                'claimedAt' => self::utc($claimedAt),
            ],
            [
                'id' => 'uuid',
                'claimedAt' => Types::DATETIMETZ_IMMUTABLE,
            ],
        );

        return (int) $changed > 0;
    }

    /**
     * Records the process instance of a routed event: `routed` → `started`
     * with the instance id and the reason cleared; the route and the claim
     * stay as they are. One conditional update:
     *
     *     UPDATE webhook_event SET status = 'started', process_instance_id = :instance, reason = NULL
     *     WHERE id = :id AND status = 'routed' AND process_instance_id IS NULL
     *
     * The status always changes, so the affected rows are the matched rows
     * on MySQL too. Nothing happens when the event is no longer routed
     * without instance (e.g. another attempt recorded its instance first).
     *
     * @param string $processInstanceId the id the engine returned, 1 to 255 characters
     *
     * @return bool whether this call recorded the instance
     */
    public function recordStart(Uuid $eventId, string $processInstanceId): bool
    {
        if ('' === $processInstanceId || mb_strlen($processInstanceId) > WebhookEvent::MAX_REFERENCE_LENGTH) {
            throw new \InvalidArgumentException('A process instance id must have 1 to 255 characters.');
        }

        $changed = $this->entityManager->getConnection()->executeStatement(
            'UPDATE '.WebhookEvent::TABLE.' SET status = :started, process_instance_id = :instance, reason = NULL'
            .' WHERE id = :id AND status = :routed AND process_instance_id IS NULL',
            [
                'started' => WebhookEvent::STATUS_STARTED,
                'instance' => $processInstanceId,
                'id' => $eventId,
                'routed' => WebhookEvent::STATUS_ROUTED,
            ],
            ['id' => 'uuid'],
        );

        return (int) $changed > 0;
    }

    /**
     * Ends a start that will not be tried again: `routed` → `failed` with
     * the reason category (a value of
     * {@see \Dmstr\Webhook\Process\Start\ProcessStartFailure}), one
     * conditional update from `routed` ({@see self::transition()}). An event
     * that meanwhile became `started` stays untouched.
     *
     * @return bool whether this call changed the event
     */
    public function failStart(Uuid $eventId, string $category): bool
    {
        return $this->transition($eventId, WebhookEvent::STATUS_FAILED, $category, null, WebhookEvent::STATUS_ROUTED);
    }

    /**
     * The routed events without process instance that the catch-up of the
     * process start may start ({@see \Dmstr\Webhook\Process\Start\ProcessStartCatchUp}),
     * oldest first, in one SELECT:
     *
     *     SELECT id FROM webhook_event
     *     WHERE status = 'routed' AND process_instance_id IS NULL
     *       AND received_at <= :youngest AND received_at >= :oldest
     *       AND (start_claimed_at IS NULL OR start_claimed_at < :expired)
     *     ORDER BY received_at ASC, id ASC
     *     LIMIT :limit
     *
     * with `:youngest` = $now minus $minAgeSeconds (a younger event is still
     * the first dispatch's), `:oldest` = $now minus $maxAgeSeconds (an older
     * event is never started retroactively) and `:expired` = $now minus
     * $leaseSeconds (an unexpired claim belongs to a running attempt). The
     * limit goes through the platform (`setMaxResults()`), never dialect SQL.
     *
     * Reading claims nothing: the start of each event claims it itself
     * ({@see self::claimStart()}), so an event selected here and started by
     * another attempt meanwhile is harmless.
     *
     * Time zones: `start_claimed_at` is written and compared in UTC, as in
     * {@see self::claimStart()}; `received_at` is written by
     * {@see self::insert()} in PHP's default time zone, so its bounds are
     * bound in that zone (a MySQL DATETIME stores no offset; PostgreSQL
     * compares instants either way).
     *
     * @param int $minAgeSeconds the minimum age of an event, at least 1
     * @param int $maxAgeSeconds the age limit of an event, greater than $minAgeSeconds
     * @param int $leaseSeconds  how long a claim blocks other attempts, at least 1
     * @param int $limit         the maximum number of events, at least 1
     *
     * @return list<Uuid>
     */
    public function startCatchUpCandidates(\DateTimeImmutable $now, int $minAgeSeconds, int $maxAgeSeconds, int $leaseSeconds, int $limit): array
    {
        if ($minAgeSeconds < 1 || $maxAgeSeconds <= $minAgeSeconds) {
            throw new \InvalidArgumentException('The minimum age must be at least one second and below the age limit.');
        }
        if ($leaseSeconds < 1) {
            throw new \InvalidArgumentException('The lease of a start claim must be at least one second.');
        }
        if ($limit < 1) {
            throw new \InvalidArgumentException('The limit must be at least one.');
        }
        $local = $now->setTimezone(new \DateTimeZone(date_default_timezone_get()));
        $utc = self::utc($now);

        $connection = $this->entityManager->getConnection();
        $ids = $connection->createQueryBuilder()
            ->select('id')
            ->from(WebhookEvent::TABLE)
            ->where('status = :routed')
            ->andWhere('process_instance_id IS NULL')
            ->andWhere('received_at <= :youngest')
            ->andWhere('received_at >= :oldest')
            ->andWhere('(start_claimed_at IS NULL OR start_claimed_at < :expired)')
            ->orderBy('received_at', 'ASC')
            ->addOrderBy('id', 'ASC')
            ->setMaxResults($limit)
            ->setParameter('routed', WebhookEvent::STATUS_ROUTED)
            ->setParameter('youngest', $local->modify(\sprintf('-%d seconds', $minAgeSeconds)), Types::DATETIMETZ_IMMUTABLE)
            ->setParameter('oldest', $local->modify(\sprintf('-%d seconds', $maxAgeSeconds)), Types::DATETIMETZ_IMMUTABLE)
            ->setParameter('expired', $utc->modify(\sprintf('-%d seconds', $leaseSeconds)), Types::DATETIMETZ_IMMUTABLE)
            ->executeQuery()
            ->fetchFirstColumn();

        $candidates = [];
        foreach ($ids as $id) {
            $uuid = $connection->convertToPHPValue($id, 'uuid');
            if ($uuid instanceof Uuid) {
                $candidates[] = $uuid;
            }
        }

        return $candidates;
    }

    /** The adapter's id, or its SHA-256 hex when it exceeds the column. */
    public static function dedupeKey(string $id): string
    {
        return \strlen($id) > WebhookEvent::MAX_DEDUPE_KEY_LENGTH ? hash('sha256', $id) : $id;
    }

    /**
     * The reference columns of a context (`<role>_kind`, `<role>_id` per
     * role), null for a role without a reference. A reference whose kind or
     * id does not fit its column is stored as none: a clipped identifier
     * would name another object.
     *
     * @return array<string, string|null>
     */
    private static function referenceColumns(?EventContext $context): array
    {
        $columns = [];
        foreach ([
            'project' => $context?->project,
            'target' => $context?->target,
            'note' => $context?->note,
            'discussion' => $context?->discussion,
        ] as $role => $reference) {
            if (!$reference instanceof Reference
                || mb_strlen($reference->kind) > WebhookEvent::MAX_REFERENCE_KIND_LENGTH
                || mb_strlen($reference->id) > WebhookEvent::MAX_REFERENCE_LENGTH) {
                $reference = null;
            }
            $columns[$role.'_kind'] = $reference?->kind;
            $columns[$role.'_id'] = $reference?->id;
        }

        return $columns;
    }

    private static function utc(\DateTimeImmutable $time): \DateTimeImmutable
    {
        return $time->setTimezone(new \DateTimeZone('UTC'));
    }

    private static function clipReason(?string $reason): ?string
    {
        return null === $reason ? null : mb_substr($reason, 0, WebhookEvent::MAX_REASON_LENGTH);
    }

    private static function assertStatus(string $status): void
    {
        if (!\in_array($status, WebhookEvent::STATUSES, true)) {
            throw new \InvalidArgumentException(\sprintf('Unknown webhook event status "%s".', $status));
        }
    }
}

// - revised 2026-12-03 (insert with final status and reason, conditional status transition)
// - revised 2026-12-05 (origin status of the conditional transition as a parameter)
// - revised 2026-12-05 (references of the event context stored with the insert)
// - revised 2026-12-05 (process start: read, claim, release, record and fail of a routed event)
// - revised 2026-12-06 (process start: selection of the catch-up candidates)
