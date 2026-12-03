<?php

// file generated with AI assistance: Claude Code - 2026-12-03 18:16:20 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\Intake;

use Symfony\Component\Lock\LockFactory;
use Symfony\Component\RateLimiter\LimiterInterface;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\RateLimiter\Storage\StorageInterface;

/**
 * Sliding-window rate limit over the shared limiter storage, the mechanism
 * behind the intake's limiters.
 *
 * The limiter is built per call from the given limit: the sliding window
 * keeps only hit counts in the storage (stored under limiter id and key),
 * so a changed limit applies to the next call. The lock factory, if there
 * is one, keeps concurrent calls for one key from overshooting.
 */
final readonly class SlidingWindowLimiter
{
    public function __construct(
        private StorageInterface $storage,
        private ?LockFactory $lockFactory = null,
    ) {
    }

    /**
     * Counts one hit for the key.
     *
     * @param string $id       limiter id, part of the storage key
     * @param string $interval window length, e.g. '1 minute'
     * @param int    $limit    hits per window, at least 1
     * @param string $key      what the budget belongs to, e.g. an endpoint id
     *
     * @return int|null null when accepted, else the seconds until a hit is accepted again
     */
    public function consume(string $id, string $interval, int $limit, string $key): ?int
    {
        $rateLimit = $this->limiter($id, $interval, $limit, $key)->consume();
        if ($rateLimit->isAccepted()) {
            return null;
        }

        return max(1, $rateLimit->getRetryAfter()->getTimestamp() - time());
    }

    /** Forgets the key's count. */
    public function reset(string $id, string $interval, string $key): void
    {
        $this->limiter($id, $interval, 1, $key)->reset();
    }

    private function limiter(string $id, string $interval, int $limit, string $key): LimiterInterface
    {
        $factory = new RateLimiterFactory(
            ['id' => $id, 'policy' => 'sliding_window', 'limit' => max(1, $limit), 'interval' => $interval],
            $this->storage,
            $this->lockFactory,
        );

        return $factory->create($key);
    }
}
