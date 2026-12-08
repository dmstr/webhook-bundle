<?php

// file generated with AI assistance: Claude Code - 2026-12-08 09:48:03 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\Tests\Support;

use Symfony\Component\RateLimiter\LimiterStateInterface;
use Symfony\Component\RateLimiter\Storage\StorageInterface;

/**
 * Test-only in-memory storage of the intake limiters whose stored windows
 * can be moved into the past ({@see self::travel()}), so a test lets an
 * hour pass without waiting.
 *
 * The rate limiter component measures its windows with `microtime()`, not
 * with a clock service, so a frozen `MockClock` cannot move them; this
 * storage shifts the end of every stored window back by the given seconds
 * instead (the private `windowEndAt` of the sliding window state), which is
 * the same to the limiter as the time moving forward. States are kept
 * serialized, as {@see \Symfony\Component\RateLimiter\Storage\InMemoryStorage}
 * keeps them, without expiry.
 */
final class TravellingLimiterStorage implements StorageInterface
{
    /** @var array<string, string> serialized state by id */
    private array $states = [];

    public function save(LimiterStateInterface $limiterState): void
    {
        $this->states[$limiterState->getId()] = serialize($limiterState);
    }

    public function fetch(string $limiterStateId): ?LimiterStateInterface
    {
        if (!isset($this->states[$limiterStateId])) {
            return null;
        }
        $state = unserialize($this->states[$limiterStateId], ['allowed_classes' => true]);

        return $state instanceof LimiterStateInterface ? $state : null;
    }

    public function delete(string $limiterStateId): void
    {
        unset($this->states[$limiterStateId]);
    }

    /** Lets $seconds pass for every stored window. */
    public function travel(int $seconds): void
    {
        foreach ($this->states as $id => $serialized) {
            $state = unserialize($serialized, ['allowed_classes' => true]);
            if (!\is_object($state) || !property_exists($state, 'windowEndAt')) {
                throw new \LogicException(\sprintf('The limiter state "%s" has no window to move.', $id));
            }
            $end = new \ReflectionProperty($state, 'windowEndAt');
            $end->setValue($state, (float) $end->getValue($state) - $seconds);
            $this->states[$id] = serialize($state);
        }
    }
}
