<?php

// file generated with AI assistance: Claude Code - 2026-11-27 22:08:51 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\Intake;

use Dmstr\Webhook\Entity\WebhookEndpoint;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\RateLimiter\LimiterInterface;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\RateLimiter\Storage\StorageInterface;

/**
 * Deliveries per endpoint within a sliding minute (pattern of the
 * FeedbackRateLimiter of dmstr/neuron-ai-bundle).
 *
 * The limiter key is the endpoint id, so endpoints never share a budget.
 * The limiter is built per call from the endpoint's effective limit: the
 * sliding window keeps only hit counts in the storage (service
 * `dmstr_webhook.rate_limiter_storage` over the cache pool
 * `cache.rate_limiter`), so a changed limit applies to the next delivery.
 *
 * Decided trade-off: the intake consumes the limit after the IP allowlist
 * but before the verification (fixed check order 404, 403, 413, 429, 401).
 * Whoever knows a slug and passes the IP allowlist can therefore use up the
 * endpoint's budget with unverified requests and block genuine deliveries
 * with 429 (a sender such as GitLab may disable a hook after repeated 4xx).
 * Accepted because the fixed order is a success criterion of the intake;
 * the mitigation is the endpoint's IP allowlist, since requests it rejects
 * never reach the limiter.
 */
final readonly class EndpointRateLimiter
{
    public const string ID = 'dmstr_webhook_endpoint';
    public const string INTERVAL = '1 minute';

    public function __construct(
        private StorageInterface $storage,
        private ?LockFactory $lockFactory = null,
    ) {
    }

    /**
     * Counts one delivery of the endpoint.
     *
     * @param int $limit deliveries per minute, at least 1
     *
     * @return int|null null when accepted, else the seconds until a delivery is accepted again
     */
    public function consume(WebhookEndpoint $endpoint, int $limit): ?int
    {
        $rateLimit = $this->limiter($endpoint, $limit)->consume();
        if ($rateLimit->isAccepted()) {
            return null;
        }

        return max(1, $rateLimit->getRetryAfter()->getTimestamp() - time());
    }

    /** Forgets the endpoint's count (operators, tests). */
    public function reset(WebhookEndpoint $endpoint): void
    {
        $this->limiter($endpoint, 1)->reset();
    }

    private function limiter(WebhookEndpoint $endpoint, int $limit): LimiterInterface
    {
        $factory = new RateLimiterFactory(
            ['id' => self::ID, 'policy' => 'sliding_window', 'limit' => max(1, $limit), 'interval' => self::INTERVAL],
            $this->storage,
            $this->lockFactory,
        );

        return $factory->create($endpoint->getId()->toRfc4122());
    }
}
