<?php

// file generated with AI assistance: Claude Code - 2026-12-03 18:40:18 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\Model;

/**
 * Why the intake or the classifier set an event to `ignored`: the value is
 * stored in the event's `reason`
 * ({@see \Dmstr\Webhook\Entity\WebhookEvent::getReason()}). The values are
 * part of the public contract and never change.
 *
 * Listed in the order the intake checks them; when several apply, the
 * first one is the reason. Only {@see self::OwnActor} applies in the mode
 * `handler`, all of them in the mode `process`:
 *
 *  1. {@see self::OwnActor}: the event was caused by the endpoint's own
 *     identity (`actorId`), e.g. the bot's own note;
 *  2. {@see self::SystemGenerated}: the source generated the event itself;
 *  3. {@see self::Edit}: the event is the edit of something that existed;
 *  4. {@see self::NotMentioned}: the event does not mention the endpoint;
 *  5. {@see self::Confidential}: confidential object or internal note;
 *  6. {@see self::ActorNotAllowed}: the actor is not on the endpoint's
 *     allowlist, or the event has no actor;
 *  7. {@see self::ActorRateLimited}: the actor used up its hourly budget
 *     at the endpoint;
 *  8. {@see self::NoRoute}: no active route of the endpoint matches.
 *
 * The classifier fallback (mode `process`): an event no route rule matches
 * at an endpoint with a classifier becomes `classifying` instead of
 * {@see self::NoRoute}; the classification ends it as `ignored` with one of
 *
 *  9. {@see self::ClassifierNoRoute}: the classifier chose no route;
 * 10. {@see self::ClassifierUnknownRoute}: the classifier named a route that
 *     is unknown, belongs to another endpoint or is inactive;
 * 11. {@see self::ClassifierInvalidAnswer}: the classifier gave no valid
 *     structured answer;
 * 12. {@see self::ClassifierFailed}: the classifier failed after the
 *     transport's retries;
 * 13. {@see self::ClassifierUnavailable}: the classifier's agent cannot be
 *     resolved (unknown, disabled or unpublished);
 * 14. {@see self::ClassifierRateLimited}: the endpoint's classifier rate
 *     limit was exceeded;
 * 15. {@see self::ClassifierExpired}: the event stayed `classifying` beyond
 *     the catch-up window.
 */
enum IgnoreReason: string
{
    case OwnActor = 'own_actor';
    case SystemGenerated = 'system_generated';
    case Edit = 'edit';
    case NotMentioned = 'not_mentioned';
    case Confidential = 'confidential';
    case ActorNotAllowed = 'actor_not_allowed';
    case ActorRateLimited = 'actor_rate_limited';
    case NoRoute = 'no_route';
    case ClassifierNoRoute = 'classifier_no_route';
    case ClassifierUnknownRoute = 'classifier_unknown_route';
    case ClassifierInvalidAnswer = 'classifier_invalid_answer';
    case ClassifierFailed = 'classifier_failed';
    case ClassifierUnavailable = 'classifier_unavailable';
    case ClassifierRateLimited = 'classifier_rate_limited';
    case ClassifierExpired = 'classifier_expired';
}

// - revised 2026-12-08 (reasons of the classifier fallback)
