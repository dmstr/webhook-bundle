<?php

// file generated with AI assistance: Claude Code - 2026-12-03 18:40:18 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\Intake;

use Dmstr\Webhook\Entity\WebhookEndpoint;

/**
 * Events per endpoint and actor within a sliding hour, the limit
 * `actorRateLimit` of the endpoint (default 20). A second limit next to
 * {@see EndpointRateLimiter}, with its own limiter id.
 *
 * The key is the endpoint id plus the SHA-256 of the actor id, so every
 * pair of endpoint and actor has its own budget and an arbitrarily long
 * actor id gives a key of bounded length. The limit is read from the
 * endpoint on every call, so a changed limit applies to the next event.
 *
 * Meant for the mode `process`: the intake consumes it only for a new
 * event that passed the filters ({@see EventFilter}), before routing, so
 * an event without a matching route uses budget as well.
 */
final readonly class ActorRateLimiter
{
    public const string ID = 'dmstr_webhook_actor';
    public const string INTERVAL = '1 hour';

    public function __construct(
        private SlidingWindowLimiter $limiter,
    ) {
    }

    /**
     * Counts one event of the actor at the endpoint.
     *
     * @return int|null null when the event is within the budget, else the seconds until the actor has budget again
     */
    public function consume(WebhookEndpoint $endpoint, string $actorId): ?int
    {
        return $this->limiter->consume(self::ID, self::INTERVAL, $endpoint->getActorRateLimit(), self::key($endpoint, $actorId));
    }

    /** Forgets the actor's count at the endpoint (operators, tests). */
    public function reset(WebhookEndpoint $endpoint, string $actorId): void
    {
        $this->limiter->reset(self::ID, self::INTERVAL, self::key($endpoint, $actorId));
    }

    private static function key(WebhookEndpoint $endpoint, string $actorId): string
    {
        return $endpoint->getId()->toRfc4122().'.'.hash('sha256', $actorId);
    }
}
