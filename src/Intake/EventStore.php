<?php

// file generated with AI assistance: Claude Code - 2026-11-27 22:08:51 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\Intake;

use Dmstr\Webhook\Adapter\WebhookRemoteEvent;
use Dmstr\Webhook\Entity\WebhookEndpoint;
use Dmstr\Webhook\Entity\WebhookEvent;
use Dmstr\Webhook\Model\EventContext;
use Dmstr\Webhook\Model\IgnoreReason;
use Dmstr\Webhook\Model\Reference;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\DBAL\Query\QueryBuilder;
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
 * (project, target, note, discussion; kind and id each) and the adapter's
 * filter attributes (`attributes`, JSON) go into the same insert, so they
 * need no second write; the attributes are never updated afterwards.
 *
 * {@see self::transition()}: the way the bundle changes the status of a
 * stored event, one conditional `UPDATE … WHERE id = ? AND status = ?`
 * with the origin status (`received` unless the caller names another one).
 * It never leaves a terminal status and never moves an event to its origin
 * or back to `received`, so it is race-free: of two concurrent transitions
 * from the same origin exactly one changes the row. A transition that sets
 * a route records who chose it in `route_origin` (`rule` unless the caller
 * names another origin).
 *
 * The classifier fallback of an event no route rule matches follows the
 * pattern of the process start: the event goes from `received` to
 * `classifying` ({@see self::markClassifying()}), an attempt claims it
 * ({@see self::claimClassification()}, a lease in `classify_claimed_at`;
 * the status stays `classifying`), releases its own claim when it fails and
 * will be retried ({@see self::releaseClassification()}), and ends it as
 * `routed` with the route and the origin `classifier`
 * ({@see self::routeClassified()}) or as `ignored` with a reason
 * ({@see self::ignoreClassified()}, or
 * {@see self::ignoreUnclaimedClassification()} when no attempt may hold a
 * live claim); each write is one conditional update
 * from `classifying`. The catch-up selects the classifying events that no
 * attempt holds within its window ({@see self::classifyCatchUpCandidates()})
 * and those older than the window ({@see self::expiredClassifications()}).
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
 * The answer of a started event follows the same pattern: an attempt claims
 * it and counts itself ({@see self::claimAnswer()}, a lease in
 * `answer_claimed_at` and the counter `answer_attempts`; the status stays
 * `started`), releases its own claim when it fails
 * ({@see self::releaseAnswer()}), records the posted answer (`started` →
 * `completed`, {@see self::recordAnswer()}) or ends the answer path
 * (`started` → `failed`, {@see self::failAnswer()}); each write is one
 * conditional update from `started`.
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
     * @param EventContext|null                    $context    the adapter's context of the event; its references (identifiers only) are stored with the row, null stores none
     * @param array<string, string|int|bool>|null $attributes the adapter's filter attributes of the event, stored once as JSON; null stores none
     *
     * @return Uuid|null the id of the new event row; null for a duplicate
     */
    public function insert(WebhookEndpoint $endpoint, RemoteEvent $event, string $source, string $payload, string $status = WebhookEvent::STATUS_RECEIVED, ?string $reason = null, ?EventContext $context = null, ?array $attributes = null): ?Uuid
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
                'attributes' => $attributes,
            ] + self::referenceColumns($context), [
                'id' => 'uuid',
                'endpoint_id' => 'uuid',
                'event_time' => Types::DATETIMETZ_IMMUTABLE,
                'received_at' => Types::DATETIMETZ_IMMUTABLE,
                'attributes' => Types::JSON,
            ]);
        } catch (UniqueConstraintViolationException) {
            return null;
        }

        return $id;
    }

    /**
     * Moves the event from $from (`received` by default) to $status with
     * $reason (and, for `routed`, the route id and its origin) in one
     * conditional update. Nothing happens when the event does not exist or
     * is not in $from.
     *
     * @param string|null $reason      null clears the reason
     * @param string|null $route       the id (RFC 4122) of the matching route; the column is written only when given
     * @param string      $from        the origin status the event must have; not terminal (`ignored`, `completed`, `failed`, `handled`) and not $status
     * @param string      $routeOrigin who chose $route, a value of {@see WebhookEvent::ROUTE_ORIGINS}; written to `route_origin` only together with $route
     *
     * @return bool whether this call changed the row
     */
    public function transition(Uuid $eventId, string $status, ?string $reason = null, ?string $route = null, string $from = WebhookEvent::STATUS_RECEIVED, string $routeOrigin = WebhookEvent::ROUTE_ORIGIN_RULE): bool
    {
        self::assertStatus($status);
        self::assertStatus($from);
        self::assertRouteOrigin($routeOrigin);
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
            $data['route_origin'] = $routeOrigin;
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
        $local = self::local($now);
        $utc = self::utc($now);

        $query = $this->entityManager->getConnection()->createQueryBuilder()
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
            ->setParameter('expired', $utc->modify(\sprintf('-%d seconds', $leaseSeconds)), Types::DATETIMETZ_IMMUTABLE);

        return $this->eventIds($query);
    }

    /**
     * Moves a just-inserted event from `received` to `classifying` (the
     * classifier decides on an event no route rule matched), with the reason
     * cleared; one conditional update from `received`
     * ({@see self::transition()}). Nothing happens when the event is no
     * longer `received`.
     *
     * @return bool whether this call changed the event
     */
    public function markClassifying(Uuid $eventId): bool
    {
        return $this->transition($eventId, WebhookEvent::STATUS_CLASSIFYING);
    }

    /**
     * Claims a classifying event for one classification attempt, in one
     * conditional update:
     *
     *     UPDATE webhook_event SET classify_claimed_at = :now
     *     WHERE id = :id AND status = 'classifying'
     *       AND (classify_claimed_at IS NULL OR classify_claimed_at < :expired)
     *
     * with `:expired` = $now minus $leaseSeconds. The status stays
     * `classifying` until the attempt routes or ignores the event, so an
     * attempt that dies after its claim leaves an event that a later attempt
     * claims again once the lease expired. Of two concurrent claims (e.g. a
     * duplicate message and the catch-up) exactly one changes the row, so
     * the classifier is asked once per lease.
     *
     * Affected rows, as in {@see self::claimStart()}: the column has second
     * precision and a row matches only while its claim is null or older
     * than $now minus the lease (at least one second), so the value written
     * always differs from the stored one and every match counts on MySQL
     * (changed rows) as on PostgreSQL. A second claim in the same second
     * does not match at all.
     *
     * The timestamps are written and compared in UTC (a MySQL DATETIME stores
     * no offset), so workers with different default time zones agree.
     *
     * @param int $leaseSeconds how long a claim blocks other attempts; at least 1
     *
     * @return bool whether this call claimed the event
     */
    public function claimClassification(Uuid $eventId, \DateTimeImmutable $now, int $leaseSeconds): bool
    {
        if ($leaseSeconds < 1) {
            throw new \InvalidArgumentException('The lease of a classification claim must be at least one second.');
        }
        $now = self::utc($now);

        $changed = $this->entityManager->getConnection()->executeStatement(
            'UPDATE '.WebhookEvent::TABLE.' SET classify_claimed_at = :now'
            .' WHERE id = :id AND status = :classifying'
            .' AND (classify_claimed_at IS NULL OR classify_claimed_at < :expired)',
            [
                'now' => $now,
                'id' => $eventId,
                'classifying' => WebhookEvent::STATUS_CLASSIFYING,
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
     * Gives up the claim of a failed classification attempt that will be
     * retried, so that the retry claims the event at once instead of after
     * the lease:
     *
     *     UPDATE webhook_event SET classify_claimed_at = NULL
     *     WHERE id = :id AND status = 'classifying' AND classify_claimed_at = :claimedAt
     *
     * Only the attempt's own claim ($claimedAt, the $now of its
     * {@see self::claimClassification()}) is released, never a later claim
     * of another attempt. The value always changes (to null), so the
     * affected rows are the matched rows on MySQL too.
     *
     * @return bool whether this call released the claim
     */
    public function releaseClassification(Uuid $eventId, \DateTimeImmutable $claimedAt): bool
    {
        $changed = $this->entityManager->getConnection()->executeStatement(
            'UPDATE '.WebhookEvent::TABLE.' SET classify_claimed_at = NULL'
            .' WHERE id = :id AND status = :classifying AND classify_claimed_at = :claimedAt',
            [
                'id' => $eventId,
                'classifying' => WebhookEvent::STATUS_CLASSIFYING,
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
     * Ends a classification with the route the classifier chose:
     * `classifying` → `routed` with the route id, the origin `classifier`
     * and the reason cleared. One conditional update:
     *
     *     UPDATE webhook_event
     *     SET status = 'routed', route = :route, route_origin = 'classifier', reason = NULL
     *     WHERE id = :id AND status = 'classifying' [AND classify_claimed_at = :claimedAt]
     *
     * With $claimedAt only the attempt that holds that claim routes the
     * event. The claim stays as a trace. Afterwards the event is a routed
     * event without instance and without start claim, as a rule-routed one
     * (only `route_origin` differs), so the process start
     * ({@see self::claimStart()} and the rest) treats it the same. The status
     * always changes, so the affected rows are the matched rows on MySQL too.
     *
     * @param string                  $routeId   the id (RFC 4122) of the chosen route, 1 to 255 characters
     * @param \DateTimeImmutable|null $claimedAt the $now of the attempt's {@see self::claimClassification()}; null routes the event whoever holds it
     *
     * @return bool whether this call routed the event
     */
    public function routeClassified(Uuid $eventId, string $routeId, ?\DateTimeImmutable $claimedAt = null): bool
    {
        if ('' === $routeId || mb_strlen($routeId) > WebhookEvent::MAX_REFERENCE_LENGTH) {
            throw new \InvalidArgumentException('A route id must have 1 to 255 characters.');
        }

        return $this->finishClassification($eventId, 'status = :target, route = :route, route_origin = :origin, reason = NULL', [
            'target' => WebhookEvent::STATUS_ROUTED,
            'route' => $routeId,
            'origin' => WebhookEvent::ROUTE_ORIGIN_CLASSIFIER,
        ], $claimedAt);
    }

    /**
     * Ends a classification without a route: `classifying` → `ignored` with
     * the reason. One conditional update:
     *
     *     UPDATE webhook_event SET status = 'ignored', reason = :reason
     *     WHERE id = :id AND status = 'classifying' [AND classify_claimed_at = :claimedAt]
     *
     * With $claimedAt only the attempt that holds that claim ignores the
     * event; without, whichever caller ends it (e.g. the catch-up expiring
     * an event with {@see IgnoreReason::ClassifierExpired}). The claim stays
     * as a trace. The status always changes, so the affected rows are the
     * matched rows on MySQL too.
     *
     * @param \DateTimeImmutable|null $claimedAt the $now of the attempt's {@see self::claimClassification()}; null ignores the event whoever holds it
     *
     * @return bool whether this call ignored the event
     */
    public function ignoreClassified(Uuid $eventId, IgnoreReason $reason, ?\DateTimeImmutable $claimedAt = null): bool
    {
        return $this->finishClassification($eventId, 'status = :target, reason = :reason', [
            'target' => WebhookEvent::STATUS_IGNORED,
            'reason' => $reason->value,
        ], $claimedAt);
    }

    /**
     * Ends a classification without a route, unless an attempt holds a live
     * claim: `classifying` → `ignored` with the reason. One conditional
     * update:
     *
     *     UPDATE webhook_event SET status = 'ignored', reason = :reason
     *     WHERE id = :id AND status = 'classifying'
     *       AND (classify_claimed_at IS NULL OR classify_claimed_at < :expired)
     *
     * with `:expired` = $now minus $leaseSeconds, the condition of
     * {@see self::claimClassification()}: an event whose claim is not yet
     * expired belongs to a running attempt, which finishes it itself (e.g.
     * the failure listener after the last retry of one message, while a
     * second message of the catch-up holds the event). The claim stays as a
     * trace. The status always changes, so the affected rows are the
     * matched rows on MySQL too; the claim is compared in UTC with second
     * precision, as there.
     *
     * @param int $leaseSeconds how long a claim blocks other attempts; at least 1
     *
     * @return bool whether this call ignored the event (false: not `classifying`, or held by a live claim)
     */
    public function ignoreUnclaimedClassification(Uuid $eventId, IgnoreReason $reason, \DateTimeImmutable $now, int $leaseSeconds): bool
    {
        if ($leaseSeconds < 1) {
            throw new \InvalidArgumentException('The lease of a classification claim must be at least one second.');
        }

        return $this->finishClassification($eventId, 'status = :target, reason = :reason', [
            'target' => WebhookEvent::STATUS_IGNORED,
            'reason' => $reason->value,
        ], null, self::utc($now)->modify(\sprintf('-%d seconds', $leaseSeconds)));
    }

    /**
     * The classifying events that the catch-up of the classification may
     * classify, oldest first, in one SELECT:
     *
     *     SELECT id FROM webhook_event
     *     WHERE status = 'classifying'
     *       AND received_at <= :youngest AND received_at >= :oldest
     *       AND (classify_claimed_at IS NULL OR classify_claimed_at < :expired)
     *     ORDER BY received_at ASC, id ASC
     *     LIMIT :limit
     *
     * with `:youngest` = $now minus $minAgeSeconds (a younger event is still
     * its first message's), `:oldest` = $now minus $maxAgeSeconds (an older
     * one is expired instead, {@see self::expiredClassifications()}) and
     * `:expired` = $now minus $leaseSeconds (an unexpired claim belongs to a
     * running attempt). The limit goes through the platform
     * (`setMaxResults()`), never dialect SQL. Reading claims nothing: the
     * classification of each event claims it itself
     * ({@see self::claimClassification()}).
     *
     * Time zones as in {@see self::startCatchUpCandidates()}: the claim in
     * UTC, `received_at` in PHP's default time zone (as
     * {@see self::insert()} writes it).
     *
     * @param int $minAgeSeconds the minimum age of an event, at least 1
     * @param int $maxAgeSeconds the age limit of an event, greater than $minAgeSeconds
     * @param int $leaseSeconds  how long a claim blocks other attempts, at least 1
     * @param int $limit         the maximum number of events, at least 1
     *
     * @return list<Uuid>
     */
    public function classifyCatchUpCandidates(\DateTimeImmutable $now, int $minAgeSeconds, int $maxAgeSeconds, int $leaseSeconds, int $limit): array
    {
        if ($minAgeSeconds < 1 || $maxAgeSeconds <= $minAgeSeconds) {
            throw new \InvalidArgumentException('The minimum age must be at least one second and below the age limit.');
        }

        return $this->eventIds($this->classifyingEvents($now, $leaseSeconds, $limit)
            ->andWhere('received_at <= :youngest')
            ->andWhere('received_at >= :oldest')
            ->setParameter('youngest', self::local($now)->modify(\sprintf('-%d seconds', $minAgeSeconds)), Types::DATETIMETZ_IMMUTABLE)
            ->setParameter('oldest', self::local($now)->modify(\sprintf('-%d seconds', $maxAgeSeconds)), Types::DATETIMETZ_IMMUTABLE));
    }

    /**
     * The classifying events older than the catch-up window, which the
     * catch-up ends as `ignored` with {@see IgnoreReason::ClassifierExpired}
     * ({@see self::ignoreClassified()}), oldest first, in one SELECT:
     *
     *     SELECT id FROM webhook_event
     *     WHERE status = 'classifying' AND received_at < :oldest
     *       AND (classify_claimed_at IS NULL OR classify_claimed_at < :expired)
     *     ORDER BY received_at ASC, id ASC
     *     LIMIT :limit
     *
     * with `:oldest` = $now minus $maxAgeSeconds (the complement of the
     * window of {@see self::classifyCatchUpCandidates()}) and `:expired` =
     * $now minus $leaseSeconds: an event a running attempt holds is left to
     * it and expired by a later run. Limit and time zones as there.
     *
     * @param int $maxAgeSeconds the age limit of an event, at least 1
     * @param int $leaseSeconds  how long a claim blocks other attempts, at least 1
     * @param int $limit         the maximum number of events, at least 1
     *
     * @return list<Uuid>
     */
    public function expiredClassifications(\DateTimeImmutable $now, int $maxAgeSeconds, int $leaseSeconds, int $limit): array
    {
        if ($maxAgeSeconds < 1) {
            throw new \InvalidArgumentException('The age limit must be at least one second.');
        }

        return $this->eventIds($this->classifyingEvents($now, $leaseSeconds, $limit)
            ->andWhere('received_at < :oldest')
            ->setParameter('oldest', self::local($now)->modify(\sprintf('-%d seconds', $maxAgeSeconds)), Types::DATETIMETZ_IMMUTABLE));
    }

    /**
     * The columns of an event the classification needs, read through DBAL
     * in one SELECT (no ORM state):
     *
     *     SELECT endpoint_id, status, type, attributes, payload,
     *            project_kind, target_kind, note_kind, discussion_kind
     *     FROM webhook_event WHERE id = :id
     *
     * `endpoint_id` as a {@see Uuid}, `attributes` decoded (an array or
     * null), the kinds of the references only (never their ids); null when
     * the event does not exist. The payload is the raw request body, from
     * which the worker reads the note text through the adapter; it goes
     * nowhere else.
     *
     * @return array<string, mixed>|null
     */
    public function classificationCandidate(Uuid $eventId): ?array
    {
        $connection = $this->entityManager->getConnection();
        $columns = ['endpoint_id', 'status', 'type', 'attributes', 'payload'];
        foreach (self::REFERENCE_ROLES as $role) {
            $columns[] = $role.'_kind';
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
        $attributes = null === $row['attributes'] ? null : $connection->convertToPHPValue($row['attributes'], Types::JSON);
        $row['attributes'] = \is_array($attributes) ? $attributes : null;

        return $row;
    }

    /**
     * Claims a started event without posted answer for one answer attempt
     * and counts the attempt, in one conditional update:
     *
     *     UPDATE webhook_event
     *     SET answer_claimed_at = :now, answer_attempts = answer_attempts + 1
     *     WHERE id = :id AND status = 'started' AND reply_reference IS NULL
     *       AND (answer_claimed_at IS NULL OR answer_claimed_at < :expired)
     *
     * with `:expired` = $now minus $leaseSeconds. The status stays `started`
     * until the answer is recorded ({@see self::recordAnswer()}) or the
     * answer path gives up ({@see self::failAnswer()}), so an attempt that
     * dies after its claim leaves an event that a later attempt claims again
     * once the lease expired; the counter keeps every claim. Of two
     * concurrent claims exactly one changes the row.
     *
     * Affected rows: the counter always changes, so every match counts on
     * MySQL (which counts changed rows) as on PostgreSQL. As in
     * {@see self::claimStart()}, a second claim in the same second does not
     * match, because the first one's $now is not older than $now minus the
     * lease (at least one second; the column has second precision).
     *
     * The counter after the claim is read without `RETURNING` (MySQL has
     * none), in a SELECT on the claim just written:
     *
     *     SELECT answer_attempts FROM webhook_event
     *     WHERE id = :id AND answer_claimed_at = :now
     *
     * Null when that row is not found, e.g. because another attempt took the
     * claim over in between (only possible with clocks further apart than
     * the lease); the caller then does not hold the claim.
     *
     * The timestamps are written and compared in UTC (a MySQL DATETIME stores
     * no offset), so workers with different default time zones agree.
     *
     * @param int $leaseSeconds how long a claim blocks other attempts; at least 1
     *
     * @return int|null the attempt counter after this claim (1 for the first), null when not claimed
     */
    public function claimAnswer(Uuid $eventId, \DateTimeImmutable $now, int $leaseSeconds): ?int
    {
        if ($leaseSeconds < 1) {
            throw new \InvalidArgumentException('The lease of an answer claim must be at least one second.');
        }
        $now = self::utc($now);
        $connection = $this->entityManager->getConnection();

        $changed = $connection->executeStatement(
            'UPDATE '.WebhookEvent::TABLE.' SET answer_claimed_at = :now, answer_attempts = answer_attempts + 1'
            .' WHERE id = :id AND status = :started AND reply_reference IS NULL'
            .' AND (answer_claimed_at IS NULL OR answer_claimed_at < :expired)',
            [
                'now' => $now,
                'id' => $eventId,
                'started' => WebhookEvent::STATUS_STARTED,
                'expired' => $now->modify(\sprintf('-%d seconds', $leaseSeconds)),
            ],
            [
                'now' => Types::DATETIMETZ_IMMUTABLE,
                'id' => 'uuid',
                'expired' => Types::DATETIMETZ_IMMUTABLE,
            ],
        );
        if ((int) $changed < 1) {
            return null;
        }

        $attempts = $connection->fetchOne(
            'SELECT answer_attempts FROM '.WebhookEvent::TABLE.' WHERE id = :id AND answer_claimed_at = :now',
            ['id' => $eventId, 'now' => $now],
            ['id' => 'uuid', 'now' => Types::DATETIMETZ_IMMUTABLE],
        );

        return false === $attempts || null === $attempts ? null : (int) $attempts;
    }

    /**
     * Gives up the claim of a failed answer attempt, so that a retry claims
     * the event at once instead of after the lease; the counter stays:
     *
     *     UPDATE webhook_event SET answer_claimed_at = NULL [, error = :category]
     *     WHERE id = :id AND status = 'started' AND answer_claimed_at = :claimedAt
     *
     * Only the attempt's own claim ($claimedAt, the $now of its
     * {@see self::claimAnswer()}) is released, never a later claim of another
     * attempt. With $category (a reason category, clipped to the reason
     * length) the category is written to `error` as well; the event stays
     * `started`, and the category is what a later error answer reports. The
     * claim always changes (to null), so the affected rows are the matched
     * rows on MySQL too.
     *
     * @param string|null $category the reason category of the failed attempt, non-empty; null leaves `error` as it is
     *
     * @return bool whether this call released the claim
     */
    public function releaseAnswer(Uuid $eventId, \DateTimeImmutable $claimedAt, ?string $category = null): bool
    {
        $set = 'answer_claimed_at = NULL';
        $parameters = [
            'id' => $eventId,
            'started' => WebhookEvent::STATUS_STARTED,
            'claimedAt' => self::utc($claimedAt),
        ];
        if (null !== $category) {
            $set .= ', error = :category';
            $parameters['category'] = self::answerCategory($category);
        }

        $changed = $this->entityManager->getConnection()->executeStatement(
            'UPDATE '.WebhookEvent::TABLE.' SET '.$set
            .' WHERE id = :id AND status = :started AND answer_claimed_at = :claimedAt',
            $parameters,
            [
                'id' => 'uuid',
                'claimedAt' => Types::DATETIMETZ_IMMUTABLE,
            ],
        );

        return (int) $changed > 0;
    }

    /**
     * Records the posted answer of a started event: `started` → `completed`
     * with the reply reference, the reason and the error cleared and the
     * claim cleared. One conditional update that needs the attempt's own
     * claim:
     *
     *     UPDATE webhook_event
     *     SET status = 'completed', reply_reference = :reply, reason = NULL, error = NULL, answer_claimed_at = NULL
     *     WHERE id = :id AND status = 'started' AND answer_claimed_at = :claimedAt
     *
     * The status always changes, so the affected rows are the matched rows
     * on MySQL too. Nothing happens when the event is no longer started or
     * another attempt holds the claim (e.g. it took the claim over after the
     * lease).
     *
     * @param \DateTimeImmutable $claimedAt      the $now of the attempt's {@see self::claimAnswer()}
     * @param string             $replyReference the reference of the posted answer, 1 to 255 characters
     *
     * @return bool whether this call completed the event
     */
    public function recordAnswer(Uuid $eventId, \DateTimeImmutable $claimedAt, string $replyReference): bool
    {
        self::assertReplyReference($replyReference);

        $changed = $this->entityManager->getConnection()->executeStatement(
            'UPDATE '.WebhookEvent::TABLE.' SET status = :completed, reply_reference = :reply, reason = NULL, error = NULL, answer_claimed_at = NULL'
            .' WHERE id = :id AND status = :started AND answer_claimed_at = :claimedAt',
            [
                'completed' => WebhookEvent::STATUS_COMPLETED,
                'reply' => $replyReference,
                'id' => $eventId,
                'started' => WebhookEvent::STATUS_STARTED,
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
     * Ends an answer path that gave up: `started` → `failed` with the reason
     * category in `reason` and `error`, the reference of the posted error
     * answer when given, and the claim cleared. One conditional update from
     * `started`, without a claim (it ends an event the answer path gave up,
     * whichever attempt does so):
     *
     *     UPDATE webhook_event
     *     SET status = 'failed', reason = :category, error = :category, answer_claimed_at = NULL
     *         [, reply_reference = :reply]
     *     WHERE id = :id AND status = 'started'
     *
     * `reply_reference` is written only when $replyReference is given. The
     * status always changes, so the affected rows are the matched rows on
     * MySQL too. An event that meanwhile became `completed` stays untouched.
     *
     * @param string      $category       the reason category, non-empty (clipped to the reason length)
     * @param string|null $replyReference the reference of the posted error answer, 1 to 255 characters; null writes none
     *
     * @return bool whether this call changed the event
     */
    public function failAnswer(Uuid $eventId, string $category, ?string $replyReference = null): bool
    {
        $category = self::answerCategory($category);
        $set = 'status = :failed, reason = :reason, error = :error, answer_claimed_at = NULL';
        $parameters = [
            'failed' => WebhookEvent::STATUS_FAILED,
            'reason' => $category,
            'error' => $category,
            'id' => $eventId,
            'started' => WebhookEvent::STATUS_STARTED,
        ];
        if (null !== $replyReference) {
            self::assertReplyReference($replyReference);
            $set .= ', reply_reference = :reply';
            $parameters['reply'] = $replyReference;
        }

        $changed = $this->entityManager->getConnection()->executeStatement(
            'UPDATE '.WebhookEvent::TABLE.' SET '.$set.' WHERE id = :id AND status = :started',
            $parameters,
            ['id' => 'uuid'],
        );

        return (int) $changed > 0;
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

    /**
     * Ends a classifying event in one conditional update from `classifying`
     * (with $claimedAt: held by that claim; with $expired: held by no claim
     * newer than $expired).
     *
     * @param string                $set        the SET clause, its values as named parameters
     * @param array<string, string> $parameters the values of $set (strings, bound without a type)
     */
    private function finishClassification(Uuid $eventId, string $set, array $parameters, ?\DateTimeImmutable $claimedAt, ?\DateTimeImmutable $expired = null): bool
    {
        $where = 'id = :id AND status = :classifying';
        $parameters += ['id' => $eventId, 'classifying' => WebhookEvent::STATUS_CLASSIFYING];
        $types = ['id' => 'uuid'];
        if (null !== $claimedAt) {
            $where .= ' AND classify_claimed_at = :claimedAt';
            $parameters['claimedAt'] = self::utc($claimedAt);
            $types['claimedAt'] = Types::DATETIMETZ_IMMUTABLE;
        }
        if (null !== $expired) {
            $where .= ' AND (classify_claimed_at IS NULL OR classify_claimed_at < :expired)';
            $parameters['expired'] = self::utc($expired);
            $types['expired'] = Types::DATETIMETZ_IMMUTABLE;
        }

        $changed = $this->entityManager->getConnection()->executeStatement(
            'UPDATE '.WebhookEvent::TABLE.' SET '.$set.' WHERE '.$where,
            $parameters,
            $types,
        );

        return (int) $changed > 0;
    }

    /**
     * The selection shared by both catch-up selections of the
     * classification: classifying events with an empty or expired claim,
     * oldest first, at most $limit.
     */
    private function classifyingEvents(\DateTimeImmutable $now, int $leaseSeconds, int $limit): QueryBuilder
    {
        if ($leaseSeconds < 1) {
            throw new \InvalidArgumentException('The lease of a classification claim must be at least one second.');
        }
        if ($limit < 1) {
            throw new \InvalidArgumentException('The limit must be at least one.');
        }

        return $this->entityManager->getConnection()->createQueryBuilder()
            ->select('id')
            ->from(WebhookEvent::TABLE)
            ->where('status = :classifying')
            ->andWhere('(classify_claimed_at IS NULL OR classify_claimed_at < :expired)')
            ->orderBy('received_at', 'ASC')
            ->addOrderBy('id', 'ASC')
            ->setMaxResults($limit)
            ->setParameter('classifying', WebhookEvent::STATUS_CLASSIFYING)
            ->setParameter('expired', self::utc($now)->modify(\sprintf('-%d seconds', $leaseSeconds)), Types::DATETIMETZ_IMMUTABLE);
    }

    /**
     * Runs a selection of event ids and converts them to {@see Uuid}.
     *
     * @return list<Uuid>
     */
    private function eventIds(QueryBuilder $query): array
    {
        $connection = $this->entityManager->getConnection();
        $ids = [];
        foreach ($query->executeQuery()->fetchFirstColumn() as $id) {
            $uuid = $connection->convertToPHPValue($id, 'uuid');
            if ($uuid instanceof Uuid) {
                $ids[] = $uuid;
            }
        }

        return $ids;
    }

    /** $time in PHP's default time zone, the zone {@see self::insert()} writes `received_at` in. */
    private static function local(\DateTimeImmutable $time): \DateTimeImmutable
    {
        return $time->setTimezone(new \DateTimeZone(date_default_timezone_get()));
    }

    private static function utc(\DateTimeImmutable $time): \DateTimeImmutable
    {
        return $time->setTimezone(new \DateTimeZone('UTC'));
    }

    private static function clipReason(?string $reason): ?string
    {
        return null === $reason ? null : mb_substr($reason, 0, WebhookEvent::MAX_REASON_LENGTH);
    }

    /** A reason category of the answer: non-empty, clipped to the reason column like every reason. */
    private static function answerCategory(string $category): string
    {
        if ('' === $category) {
            throw new \InvalidArgumentException('The reason category of an answer must not be empty.');
        }

        return (string) self::clipReason($category);
    }

    private static function assertReplyReference(string $replyReference): void
    {
        if ('' === $replyReference || mb_strlen($replyReference) > WebhookEvent::MAX_REFERENCE_LENGTH) {
            throw new \InvalidArgumentException('A reply reference must have 1 to 255 characters.');
        }
    }

    private static function assertRouteOrigin(string $routeOrigin): void
    {
        if (!\in_array($routeOrigin, WebhookEvent::ROUTE_ORIGINS, true)) {
            throw new \InvalidArgumentException(\sprintf('Unknown route origin "%s".', $routeOrigin));
        }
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
// - revised 2026-12-07 (answer of a started event: claim with attempt counter, release, record and fail)
// - revised 2026-12-08 (classifier fallback: route origin, filter attributes, classifying, claim, release, route, ignore, catch-up selections)
// - revised 2026-12-08 (classifier worker: read of a classification candidate)
// - revised 2026-12-08 (classifier failure: ignore only an event without a live claim)
