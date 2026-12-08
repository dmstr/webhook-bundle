<?php

// file generated with AI assistance: Claude Code - 2026-12-03 20:20:45 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\Intake;

use Dmstr\Webhook\Entity\WebhookEvent;
use Symfony\Component\Uid\Uuid;

/**
 * The public way for application code to give a stored event its terminal
 * status: a {@see DeliveryHandlerInterface} in the request's
 * `kernel.terminate`, or later a Messenger handler that only knows the
 * event id. Independent of the request and of {@see AcceptedDelivery}.
 *
 * Allowed is only the step from `received` to one of
 *
 *  - {@see self::handled()} (`handled`): the application processed the event;
 *  - {@see self::ignored()} (`ignored`): the application passed over it on
 *    purpose;
 *  - {@see self::failed()} (`failed`): processing failed;
 *
 * each with an optional reason (at most 255 characters, clipped; put no
 * payload or note text in it, it is shown in the admin API). Every call is
 * one conditional `UPDATE … WHERE id = ? AND status = 'received'`
 * ({@see EventStore::transition()} with its default origin `received`; this
 * class never names another origin): race-free, it never leaves a terminal
 * status, `routed` or `classifying`, and the first transition wins. The return value says whether the
 * call changed the event; false when the event does not exist or is no
 * longer `received` (e.g. a second transition, or an event the intake
 * already ignored, routed or handed to the classifier).
 *
 * The other steps belong to the bundle and go through {@see EventStore}
 * only, each one conditional update from its origin status:
 *
 *  - `received` → `ignored` or `routed` (route origin `rule`): the intake
 *    ({@see EventStore::transition()});
 *  - `received` → `classifying`: the intake, for an event no route rule
 *    matches at an endpoint with a classifier
 *    ({@see EventStore::markClassifying()});
 *  - `classifying` → `routed` (route origin `classifier`) or `ignored`
 *    (a classifier reason of {@see \Dmstr\Webhook\Model\IgnoreReason}):
 *    the classification ({@see EventStore::routeClassified()},
 *    {@see EventStore::ignoreClassified()});
 *  - `routed` → `started` or `failed`, `started` → `completed` or `failed`:
 *    the process start and the answer worker.
 *
 * The id is the {@see AcceptedDelivery::$eventId} as a {@see Uuid} or its
 * string form (as a message carries it); an invalid string throws
 * \InvalidArgumentException.
 */
final readonly class EventStatusTransition
{
    public function __construct(private EventStore $events)
    {
    }

    public function handled(Uuid|string $eventId, ?string $reason = null): bool
    {
        return $this->events->transition(self::id($eventId), WebhookEvent::STATUS_HANDLED, $reason);
    }

    public function ignored(Uuid|string $eventId, ?string $reason = null): bool
    {
        return $this->events->transition(self::id($eventId), WebhookEvent::STATUS_IGNORED, $reason);
    }

    public function failed(Uuid|string $eventId, ?string $reason = null): bool
    {
        return $this->events->transition(self::id($eventId), WebhookEvent::STATUS_FAILED, $reason);
    }

    private static function id(Uuid|string $eventId): Uuid
    {
        return $eventId instanceof Uuid ? $eventId : Uuid::fromString($eventId);
    }
}

// - revised 2026-12-08 (status classifying and the bundle's own steps)
