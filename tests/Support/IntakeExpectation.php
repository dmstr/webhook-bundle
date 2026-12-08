<?php

// file generated with AI assistance: Claude Code - 2026-12-03 20:20:45 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\Tests\Support;

use Dmstr\Webhook\Entity\WebhookEvent;
use Dmstr\Webhook\Model\IgnoreReason;

/**
 * The expected result of one {@see IntakeCase} in one endpoint mode: the
 * HTTP status, whether an event row exists, its status, reason and route
 * (by route name), whether the event was handed to the delivery handlers
 * and, if given, the stored filter attributes. Built with the named
 * constructors.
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
        /** The filter attributes stored with the row; null: not checked. */
        public ?array $attributes = null,
    ) {
    }

    /**
     * The same expectation, plus the filter attributes the row stores
     * (compared decoded and regardless of key order).
     *
     * @param array<string, string|int|bool> $attributes
     */
    public function withAttributes(array $attributes): self
    {
        return new self($this->httpStatus, $this->status, $this->reason, $this->route, $this->handedOver, $attributes);
    }

    /** Mode `process`: routed to the named route. */
    public static function routed(string $route): self
    {
        return new self(202, WebhookEvent::STATUS_ROUTED, route: $route);
    }

    /** Mode `process`: no route rule matched, handed to the classifier (`classifying`, one classify message). */
    public static function classifying(): self
    {
        return new self(202, WebhookEvent::STATUS_CLASSIFYING);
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
     * rate limit per actor, the routing or the classifier fallback decided on
     * (handlers not counted).
     */
    public function writes(): int
    {
        return match (true) {
            null === $this->status => 0,
            WebhookEvent::STATUS_ROUTED === $this->status,
            WebhookEvent::STATUS_CLASSIFYING === $this->status,
            \in_array($this->reason, [IgnoreReason::ActorRateLimited->value, IgnoreReason::NoRoute->value, IgnoreReason::ClassifierRateLimited->value], true) => 2,
            default => 1,
        };
    }
}

// - revised 2026-12-08 (classifying expectation, stored attributes)
