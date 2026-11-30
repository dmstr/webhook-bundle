<?php

// file generated with AI assistance: Claude Code - 2026-11-27 22:08:51 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\Intake;

use Symfony\Component\HttpFoundation\JsonResponse;

/**
 * Result of one delivery through {@see WebhookIntake::receive()} and its
 * response, shared by the HTTP controller and the console twin.
 *
 *  - accepted (stored, duplicate, or ignored by the adapter):
 *    `202 {"status":"accepted"}`, identical in every case, so the response
 *    tells a sender nothing about earlier deliveries;
 *  - rejected: the status code of the {@see RejectionReason} with
 *    `{"status":"rejected","reason":"<reason>"}`, plus `Retry-After` on 429.
 *    An unknown and an inactive slug get the same 404.
 */
final readonly class IntakeOutcome
{
    public const int ACCEPTED_STATUS = 202;

    /**
     * @param list<AcceptedDelivery> $accepted
     */
    private function __construct(
        public ?RejectionReason $reason,
        public array $accepted,
        public ?int $retryAfter,
    ) {
    }

    /**
     * @param list<AcceptedDelivery> $stored the newly stored events (none for a duplicate)
     */
    public static function accepted(array $stored): self
    {
        return new self(null, $stored, null);
    }

    public static function rejected(RejectionReason $reason, ?int $retryAfter = null): self
    {
        return new self($reason, [], RejectionReason::RateLimited === $reason ? $retryAfter : null);
    }

    public function isAccepted(): bool
    {
        return null === $this->reason;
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
