<?php

// file generated with AI assistance: Claude Code - 2026-12-08 09:48:03 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\Tests\Unit\Intake;

use Dmstr\Webhook\Entity\WebhookEndpoint;
use Dmstr\Webhook\Intake\ActorRateLimiter;
use Dmstr\Webhook\Intake\ClassifierRateLimiter;
use Dmstr\Webhook\Intake\EndpointRateLimiter;
use Dmstr\Webhook\Intake\SlidingWindowLimiter;
use Dmstr\Webhook\Tests\Support\TravellingLimiterStorage;
use PHPUnit\Framework\TestCase;

/**
 * The hourly classifier budget per endpoint over in-memory storage.
 */
final class ClassifierRateLimiterTest extends TestCase
{
    private TravellingLimiterStorage $storage;
    private SlidingWindowLimiter $window;
    private ClassifierRateLimiter $limiter;

    protected function setUp(): void
    {
        $this->storage = new TravellingLimiterStorage();
        $this->window = new SlidingWindowLimiter($this->storage);
        $this->limiter = new ClassifierRateLimiter($this->window);
    }

    public function testTheTwentyFirstRunOfAnHourIsRejectedAtTheDefaultLimit(): void
    {
        $endpoint = new WebhookEndpoint();
        self::assertSame(20, $endpoint->getClassifierRateLimit());

        for ($i = 1; $i <= 20; ++$i) {
            self::assertNull($this->limiter->consume($endpoint), "run $i");
        }

        $retryAfter = $this->limiter->consume($endpoint);
        self::assertIsInt($retryAfter);
        self::assertGreaterThanOrEqual(1, $retryAfter);
        self::assertLessThanOrEqual(2 * 3600, $retryAfter);
    }

    public function testTheLimitIsTakenFromTheEndpoint(): void
    {
        $endpoint = new WebhookEndpoint()->setClassifierRateLimit(1);

        self::assertNull($this->limiter->consume($endpoint));
        self::assertNotNull($this->limiter->consume($endpoint));

        $endpoint->setClassifierRateLimit(2);
        self::assertNull($this->limiter->consume($endpoint));
    }

    public function testBudgetsArePerEndpointAndApartFromTheOtherLimits(): void
    {
        $first = new WebhookEndpoint()->setClassifierRateLimit(1)->setActorRateLimit(1);
        $second = new WebhookEndpoint()->setClassifierRateLimit(1);

        self::assertNull($this->limiter->consume($first));
        self::assertNotNull($this->limiter->consume($first));
        self::assertNull($this->limiter->consume($second));

        self::assertNull(new ActorRateLimiter($this->window)->consume($first, '4711'));
        self::assertNull(new EndpointRateLimiter($this->window)->consume($first, 1));
        self::assertNotContains(ClassifierRateLimiter::ID, [ActorRateLimiter::ID, EndpointRateLimiter::ID]);
    }

    public function testTheBudgetReturnsAfterTheHour(): void
    {
        $endpoint = new WebhookEndpoint()->setClassifierRateLimit(1);
        self::assertNull($this->limiter->consume($endpoint));
        self::assertNotNull($this->limiter->consume($endpoint));

        $this->storage->travel(7200);

        self::assertNull($this->limiter->consume($endpoint));
    }

    public function testResetForgetsTheCountOfThatEndpointOnly(): void
    {
        $first = new WebhookEndpoint()->setClassifierRateLimit(1);
        $second = new WebhookEndpoint()->setClassifierRateLimit(1);
        $this->limiter->consume($first);
        $this->limiter->consume($second);

        $this->limiter->reset($first);

        self::assertNull($this->limiter->consume($first));
        self::assertNotNull($this->limiter->consume($second));
    }
}
