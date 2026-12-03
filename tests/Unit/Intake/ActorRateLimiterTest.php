<?php

// file generated with AI assistance: Claude Code - 2026-12-03 18:40:18 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\Tests\Unit\Intake;

use Dmstr\Webhook\Entity\WebhookEndpoint;
use Dmstr\Webhook\Intake\ActorRateLimiter;
use Dmstr\Webhook\Intake\EndpointRateLimiter;
use Dmstr\Webhook\Intake\SlidingWindowLimiter;
use PHPUnit\Framework\TestCase;
use Symfony\Component\RateLimiter\Storage\InMemoryStorage;

/**
 * The hourly budget per endpoint and actor over in-memory storage.
 */
final class ActorRateLimiterTest extends TestCase
{
    private ActorRateLimiter $limiter;
    private SlidingWindowLimiter $window;

    protected function setUp(): void
    {
        $this->window = new SlidingWindowLimiter(new InMemoryStorage());
        $this->limiter = new ActorRateLimiter($this->window);
    }

    public function testTheTwentyFirstEventOfAnHourIsRejectedAtTheDefaultLimit(): void
    {
        $endpoint = new WebhookEndpoint();
        self::assertSame(20, $endpoint->getActorRateLimit());

        for ($i = 1; $i <= 20; ++$i) {
            self::assertNull($this->limiter->consume($endpoint, '4711'), "event $i");
        }

        $retryAfter = $this->limiter->consume($endpoint, '4711');
        self::assertIsInt($retryAfter);
        self::assertGreaterThanOrEqual(1, $retryAfter);
        self::assertLessThanOrEqual(2 * 3600, $retryAfter);
    }

    public function testTheLimitIsTakenFromTheEndpoint(): void
    {
        $endpoint = new WebhookEndpoint()->setActorRateLimit(2);

        self::assertNull($this->limiter->consume($endpoint, '4711'));
        self::assertNull($this->limiter->consume($endpoint, '4711'));
        self::assertNotNull($this->limiter->consume($endpoint, '4711'));

        $endpoint->setActorRateLimit(3);
        self::assertNull($this->limiter->consume($endpoint, '4711'));
    }

    public function testBudgetsAreSeparatePerEndpointAndPerActor(): void
    {
        $first = new WebhookEndpoint()->setActorRateLimit(1);
        $second = new WebhookEndpoint()->setActorRateLimit(1);

        self::assertNull($this->limiter->consume($first, '4711'));
        self::assertNotNull($this->limiter->consume($first, '4711'));

        self::assertNull($this->limiter->consume($first, '42'));
        self::assertNull($this->limiter->consume($second, '4711'));
    }

    public function testTheEndpointLimiterHasItsOwnBudget(): void
    {
        $endpoint = new WebhookEndpoint()->setActorRateLimit(1);

        self::assertNull($this->limiter->consume($endpoint, '4711'));
        self::assertNull(new EndpointRateLimiter($this->window)->consume($endpoint, 1));
        self::assertNotSame(ActorRateLimiter::ID, EndpointRateLimiter::ID);
    }

    public function testResetForgetsTheCountOfThatActorOnly(): void
    {
        $endpoint = new WebhookEndpoint()->setActorRateLimit(1);
        $this->limiter->consume($endpoint, '4711');
        $this->limiter->consume($endpoint, '42');

        $this->limiter->reset($endpoint, '4711');

        self::assertNull($this->limiter->consume($endpoint, '4711'));
        self::assertNotNull($this->limiter->consume($endpoint, '42'));
    }

    public function testArbitrarilyLongActorIdsAreSeparateBudgets(): void
    {
        $endpoint = new WebhookEndpoint()->setActorRateLimit(1);
        $long = str_repeat('x', 5000);

        self::assertNull($this->limiter->consume($endpoint, $long.'a'));
        self::assertNull($this->limiter->consume($endpoint, $long.'b'));
        self::assertNotNull($this->limiter->consume($endpoint, $long.'a'));
    }
}
