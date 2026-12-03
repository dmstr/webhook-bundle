<?php

// file generated with AI assistance: Claude Code - 2026-12-03 20:20:45 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\Tests\Support;

use Dmstr\Webhook\Entity\WebhookEvent;
use Dmstr\Webhook\Model\IgnoreReason;

/**
 * The expected result of one {@see IntakeCase} in one endpoint mode: the
 * HTTP status, whether an event row exists, its status, reason and route
 * (by route name), and whether the event was handed to the delivery
 * handlers. Built with the named constructors.
 */
final readonly class IntakeExpectation
{
    private function __construct(
        public int $httpStatus,
        /** Status of the one new event row; null: no row. */
        public ?string $status,
        public ?string $reason = null,
        /** Name of the matching route (of the case's endpoint config), for `routed`. */
        public ?string $route = null,
        public bool $handedOver = false,
    ) {
    }

    /** Mode `process`: routed to the named route. */
    public static function routed(string $route): self
    {
        return new self(202, WebhookEvent::STATUS_ROUTED, route: $route);
    }

    /** Stored as `ignored` with the reason, not handed over. */
    public static function ignored(IgnoreReason $reason): self
    {
        return new self(202, WebhookEvent::STATUS_IGNORED, $reason->value);
    }

    /** Mode `handler`: stored as `received` and handed over exactly once. */
    public static function handedOver(): self
    {
        return new self(202, WebhookEvent::STATUS_RECEIVED, handedOver: true);
    }

    /** Accepted (202) without an event row, e.g. an event kind the adapter skips. */
    public static function noEvent(): self
    {
        return new self(202, null);
    }

    /** Rejected with the HTTP status (404, 403, 413, 429, 401), no event row. */
    public static function rejected(int $httpStatus): self
    {
        return new self($httpStatus, null);
    }

    /**
     * The writes of the event row the intake makes: one for an event ignored
     * by the filter or handed over, two (insert plus one update) for one the
     * rate limit per actor or the routing decided on (handlers not counted).
     */
    public function writes(): int
    {
        return match (true) {
            null === $this->status => 0,
            WebhookEvent::STATUS_ROUTED === $this->status,
            \in_array($this->reason, [IgnoreReason::ActorRateLimited->value, IgnoreReason::NoRoute->value], true) => 2,
            default => 1,
        };
    }
}
