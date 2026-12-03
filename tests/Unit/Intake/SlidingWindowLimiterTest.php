<?php

// file generated with AI assistance: Claude Code - 2026-12-03 18:16:20 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\Tests\Unit\Intake;

use Dmstr\Webhook\Intake\SlidingWindowLimiter;
use PHPUnit\Framework\TestCase;
use Symfony\Component\RateLimiter\Storage\InMemoryStorage;

/**
 * The shared sliding window over in-memory storage: accept up to the limit,
 * reject with retry seconds, separate keys and limiter ids, reset, a changed
 * limit that applies to the next call.
 */
final class SlidingWindowLimiterTest extends TestCase
{
    private const string ID = 'test_limiter';
    private const string INTERVAL = '1 hour';

    private SlidingWindowLimiter $limiter;

    protected function setUp(): void
    {
        $this->limiter = new SlidingWindowLimiter(new InMemoryStorage());
    }

    public function testAcceptsUpToTheLimitThenRejectsWithRetrySeconds(): void
    {
        self::assertNull($this->limiter->consume(self::ID, self::INTERVAL, 2, 'a'));
        self::assertNull($this->limiter->consume(self::ID, self::INTERVAL, 2, 'a'));

        $retryAfter = $this->limiter->consume(self::ID, self::INTERVAL, 2, 'a');
        self::assertIsInt($retryAfter);
        self::assertGreaterThanOrEqual(1, $retryAfter);
        // The sliding window may wait into the next window (plus rounding of
        // the retry timestamp), never longer than two intervals.
        self::assertLessThanOrEqual(2 * 3600, $retryAfter);
    }

    public function testALimitBelowOneCountsAsOne(): void
    {
        self::assertNull($this->limiter->consume(self::ID, self::INTERVAL, 0, 'a'));
        self::assertNotNull($this->limiter->consume(self::ID, self::INTERVAL, 0, 'a'));
    }

    public function testSeparateKeysAndIdsDoNotShareABudget(): void
    {
        self::assertNull($this->limiter->consume(self::ID, self::INTERVAL, 1, 'a'));
        self::assertNotNull($this->limiter->consume(self::ID, self::INTERVAL, 1, 'a'));

        self::assertNull($this->limiter->consume(self::ID, self::INTERVAL, 1, 'b'));
        self::assertNull($this->limiter->consume('other_limiter', self::INTERVAL, 1, 'a'));
    }

    public function testResetForgetsTheCountOfTheKeyOnly(): void
    {
        $this->limiter->consume(self::ID, self::INTERVAL, 1, 'a');
        $this->limiter->consume(self::ID, self::INTERVAL, 1, 'b');

        $this->limiter->reset(self::ID, self::INTERVAL, 'a');

        self::assertNull($this->limiter->consume(self::ID, self::INTERVAL, 1, 'a'));
        self::assertNotNull($this->limiter->consume(self::ID, self::INTERVAL, 1, 'b'));
    }

    public function testAChangedLimitAppliesToTheNextCall(): void
    {
        self::assertNull($this->limiter->consume(self::ID, self::INTERVAL, 1, 'a'));
        self::assertNotNull($this->limiter->consume(self::ID, self::INTERVAL, 1, 'a'));

        self::assertNull($this->limiter->consume(self::ID, self::INTERVAL, 3, 'a'));
        self::assertNotNull($this->limiter->consume(self::ID, self::INTERVAL, 1, 'a'));
    }
}
