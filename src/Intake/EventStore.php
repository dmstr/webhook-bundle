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
 * {@see self::transition()}: the only way the bundle changes the status of
 * a stored event, one conditional `UPDATE … WHERE id = ? AND status = ?`
 * with the origin status (`received` unless the caller names another one).
 * It never leaves a terminal status and never moves an event to its origin
 * or back to `received`, so it is race-free: of two concurrent transitions
 * from the same origin exactly one changes the row.
 *
 * Both are plain DBAL calls with the id bound as type `uuid` (native UUID on
 * PostgreSQL, BINARY(16) on MySQL), portable to every Doctrine platform.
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
