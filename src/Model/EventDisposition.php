<?php

// file generated with AI assistance: Claude Code - 2026-12-03 20:20:45 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\Model;

use Dmstr\Webhook\Entity\WebhookEvent;
use Symfony\Component\Uid\Uuid;

/**
 * What the intake did with one event of an accepted delivery
 * ({@see \Dmstr\Webhook\Intake\IntakeOutcome::$events}), for the console
 * twin and for tests; the event row is the durable record.
 *
 *  - a duplicate: no row was written, `eventId` and `status` are null;
 *  - otherwise the new row's id and the status the intake left it in:
 *    `ignored` with a {@see IgnoreReason}, `routed` with the route id
 *    (mode `process`), or `received` (mode `handler`, handed over to the
 *    delivery handlers, `handOff` true).
 */
final readonly class EventDisposition
{
    public function __construct(
        /** CloudEvents `type` of the event, as the adapter named it. */
        public string $type,
        /** The dedupe key the event was stored (or found as duplicate) under. */
        public string $dedupeKey,
        /** Id of the new event row; null for a duplicate. */
        public ?Uuid $eventId = null,
        /** Status of the row after the intake; null for a duplicate. */
        public ?string $status = null,
        public ?IgnoreReason $reason = null,
        /** Id (RFC 4122) of the matching route, for `routed`. */
        public ?string $route = null,
        /** Whether the event goes to the delivery handlers. */
        public bool $handOff = false,
    ) {
    }

    public function isDuplicate(): bool
    {
        return null === $this->eventId;
    }

    public function isIgnored(): bool
    {
        return WebhookEvent::STATUS_IGNORED === $this->status;
    }
}
