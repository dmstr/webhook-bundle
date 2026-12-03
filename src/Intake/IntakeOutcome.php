<?php

// file generated with AI assistance: Claude Code - 2026-11-27 22:08:51 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\Intake;

use Dmstr\Webhook\Model\EndpointMode;
use Dmstr\Webhook\Model\EventDisposition;
use Symfony\Component\HttpFoundation\JsonResponse;

/**
 * Result of one delivery through {@see WebhookIntake::receive()} and its
 * response, shared by the HTTP controller and the console twin.
 *
 *  - accepted (stored, duplicate, ignored, routed, or no event from the
 *    adapter): `202 {"status":"accepted"}`, identical in every case, so the
 *    response tells a sender nothing about earlier deliveries or about the
 *    filters;
 *  - rejected: the status code of the {@see RejectionReason} with
 *    `{"status":"rejected","reason":"<reason>"}`, plus `Retry-After` on 429.
 *    An unknown and an inactive slug get the same 404.
 *
 * {@see self::$accepted} lists the deliveries for the
 * {@see DeliveryHandOff}: new events of an endpoint in the mode `handler`
 * that passed the filter, nothing else. {@see self::$events} tells what
 * happened to every event of the delivery, {@see self::$mode} the mode of
 * the endpoint (null for a rejection).
 */
final readonly class IntakeOutcome
{
    public const int ACCEPTED_STATUS = 202;

    /**
     * @param list<AcceptedDelivery> $accepted
     * @param list<EventDisposition> $events
     */
    private function __construct(
        public ?RejectionReason $reason,
        public array $accepted,
        public ?int $retryAfter,
        public array $events = [],
        public ?string $mode = null,
    ) {
    }

    /**
     * @param list<AcceptedDelivery> $deliveries the events for the delivery handlers (mode `handler`, new, not filtered)
     * @param list<EventDisposition> $events     what happened to each event of the delivery
     * @param string|null            $mode       the endpoint's mode
     */
    public static function accepted(array $deliveries, array $events = [], ?string $mode = null): self
    {
        return new self(null, $deliveries, null, $events, $mode);
    }

    public static function rejected(RejectionReason $reason, ?int $retryAfter = null): self
    {
        return new self($reason, [], RejectionReason::RateLimited === $reason ? $retryAfter : null);
    }

    public function isAccepted(): bool
    {
        return null === $this->reason;
    }

    /** Whether the endpoint hands its events to the delivery handlers (mode `handler`). */
    public function handsOff(): bool
    {
        return EndpointMode::Handler->value === $this->mode;
    }

    public function statusCode(): int
    {
        return $this->reason?->statusCode() ?? self::ACCEPTED_STATUS;
    }

    public function toResponse(): JsonResponse
    {
        if (null === $this->reason) {
            return new JsonResponse(['status' => 'accepted'], self::ACCEPTED_STATUS);
        }

        $headers = null !== $this->retryAfter ? ['Retry-After' => (string) $this->retryAfter] : [];

        return new JsonResponse(['status' => 'rejected', 'reason' => $this->reason->value], $this->reason->statusCode(), $headers);
    }
}

// - revised 2026-12-03 (deliveries only for mode handler, event dispositions, endpoint mode)
