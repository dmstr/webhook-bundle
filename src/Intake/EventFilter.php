<?php

// file generated with AI assistance: Claude Code - 2026-12-03 18:40:18 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\Intake;

use Dmstr\Webhook\Entity\WebhookEndpoint;
use Dmstr\Webhook\Model\EventContext;
use Dmstr\Webhook\Model\IgnoreReason;

/**
 * The filter decision of the intake: whether an event of an endpoint is
 * ignored, and why. Stateless and without I/O, so it runs synchronously
 * in the request.
 *
 * The filters run in a fixed order and the first that applies is the
 * reason ({@see IgnoreReason}):
 *
 *  1. own identity: the event's actor id equals the endpoint's `actorId`
 *     (both set) — in both modes;
 *
 * then, unless the endpoint is in the mode `handler`:
 *
 *  2. system generated (fact Yes),
 *  3. edit (fact Yes),
 *  4. does not mention the endpoint (fact No),
 *  5. confidential or internal (fact Yes),
 *  6. actor not on the allowlist: an empty allowlist allows nobody, an
 *     event without actor is not on it.
 *
 * An unknown fact never triggers its filter. Actors are compared by id
 * with `===` (strings), never by display name, so a renamed actor keeps
 * its place on the allowlist and a reused name gains nothing.
 *
 * The rate limit per actor ({@see ActorRateLimiter}) and the routing come
 * after this decision and are not part of it. An endpoint without a valid
 * mode gets the filters of the mode `process` (the stricter one).
 */
final readonly class EventFilter
{
    /** The reason to ignore the event; null when it passes every filter. */
    public function decide(WebhookEndpoint $endpoint, EventContext $context): ?IgnoreReason
    {
        $actorId = $context->actorId();
        $ownId = $endpoint->getActorId();
        if (null !== $actorId && null !== $ownId && $actorId === $ownId) {
            return IgnoreReason::OwnActor;
        }

        if ($endpoint->isHandlerMode()) {
            return null;
        }

        $facts = $context->facts;

        return match (true) {
            $facts->systemGenerated->isYes() => IgnoreReason::SystemGenerated,
            $facts->edit->isYes() => IgnoreReason::Edit,
            $facts->mentionsEndpoint->isNo() => IgnoreReason::NotMentioned,
            $facts->confidential->isYes() => IgnoreReason::Confidential,
            null === $actorId || !\in_array($actorId, $endpoint->getAllowedActorIds(), true) => IgnoreReason::ActorNotAllowed,
            default => null,
        };
    }
}
