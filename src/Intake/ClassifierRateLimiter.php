<?php

// file generated with AI assistance: Claude Code - 2026-12-08 09:48:03 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\Intake;

use Dmstr\Webhook\Entity\WebhookEndpoint;

/**
 * Classifier runs per endpoint within a sliding hour, the limit
 * `classifierRateLimit` of the endpoint (default 20). A third limit next to
 * {@see EndpointRateLimiter} and {@see ActorRateLimiter}, with its own
 * limiter id, so it never shares a counter with them.
 *
 * The key is the endpoint id, so endpoints never share a budget. The limit
 * is read from the endpoint on every call, so a changed limit applies to
 * the next event.
 *
 * Meant for the mode `process`: the intake consumes it once per new event
 * that no route rule matched and that would go to the classifier, before
 * the event becomes `classifying`. A duplicate delivery never reaches that
 * point, and neither a message retry nor the catch-up consumes it, so every
 * event counts at most once.
 */
final readonly class ClassifierRateLimiter
{
    public const string ID = 'dmstr_webhook_classifier';
    public const string INTERVAL = '1 hour';

    public function __construct(
        private SlidingWindowLimiter $limiter,
    ) {
    }

    /**
     * Counts one classifier run of the endpoint.
     *
     * @return int|null null when the run is within the budget, else the seconds until the endpoint has budget again
     */
    public function consume(WebhookEndpoint $endpoint): ?int
    {
        return $this->limiter->consume(self::ID, self::INTERVAL, $endpoint->getClassifierRateLimit(), self::key($endpoint));
    }

    /** Forgets the endpoint's count (operators, tests). */
    public function reset(WebhookEndpoint $endpoint): void
    {
        $this->limiter->reset(self::ID, self::INTERVAL, self::key($endpoint));
    }

    private static function key(WebhookEndpoint $endpoint): string
    {
        return $endpoint->getId()->toRfc4122();
    }
}
