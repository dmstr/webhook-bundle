<?php

// file generated with AI assistance: Claude Code - 2026-12-03 18:40:18 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\Tests\Unit\Routing;

use Dmstr\Webhook\Entity\WebhookRoute;
use Dmstr\Webhook\Model\EventContext;
use Dmstr\Webhook\Routing\RouteMatcher;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The rule of one route: active, event type exact or any, filters strictly
 * equal to the event's attributes.
 */
final class RouteMatcherTest extends TestCase
{
    private RouteMatcher $matcher;

    protected function setUp(): void
    {
        $this->matcher = new RouteMatcher();
    }

    public function testTheEventTypeMatchesExactly(): void
    {
        $route = new WebhookRoute()->setEventType('note');

        self::assertTrue($this->matcher->matches($route, 'note', EventContext::none()));
        self::assertFalse($this->matcher->matches($route, 'Note', EventContext::none()));
        self::assertFalse($this->matcher->matches($route, 'note.edited', EventContext::none()));
        self::assertFalse($this->matcher->matches($route, 'merge_request', EventContext::none()));
    }

    public function testANullEventTypeMatchesAnyType(): void
    {
        $route = new WebhookRoute();

        self::assertTrue($this->matcher->matches($route, 'note', EventContext::none()));
        self::assertTrue($this->matcher->matches($route, 'tag_push', EventContext::none()));
    }

    public function testAnInactiveRouteNeverMatches(): void
    {
        self::assertFalse($this->matcher->matches(new WebhookRoute()->setActive(false), 'note', EventContext::none()));
    }

    public function testEveryFilterMustMatch(): void
    {
        $route = new WebhookRoute()->setFilters(['target_kind' => 'merge_request', 'project_id' => 42]);

        self::assertTrue($this->matcher->matches($route, 'note', self::attributes(['target_kind' => 'merge_request', 'project_id' => 42, 'other' => true])));
        self::assertFalse($this->matcher->matches($route, 'note', self::attributes(['target_kind' => 'merge_request', 'project_id' => 43])));
        self::assertFalse($this->matcher->matches($route, 'note', self::attributes(['target_kind' => 'issue', 'project_id' => 42])));
    }

    /**
     * @return iterable<string, array{string|int|bool, string|int|bool}>
     */
    public static function differentTypes(): iterable
    {
        yield 'string vs int' => ['42', 42];
        yield 'int vs string' => [42, '42'];
        yield 'int vs bool' => [1, true];
        yield 'bool vs int' => [false, 0];
        yield 'bool vs string' => [true, '1'];
        yield 'empty string vs false' => ['', false];
    }

    #[DataProvider('differentTypes')]
    public function testFiltersCompareStrictly(string|int|bool $required, string|int|bool $actual): void
    {
        $route = new WebhookRoute()->setFilters(['value' => $required]);

        self::assertFalse($this->matcher->matches($route, 'note', self::attributes(['value' => $actual])));
        self::assertTrue($this->matcher->matches($route, 'note', self::attributes(['value' => $required])));
    }

    public function testAnAbsentAttributeMatchesNoValue(): void
    {
        foreach (['', 0, false, 'x'] as $required) {
            $route = new WebhookRoute()->setFilters(['confidential' => $required]);

            self::assertFalse($this->matcher->matches($route, 'note', EventContext::none()));
        }
    }

    public function testAnEmptyFilterMapAddsNoCondition(): void
    {
        self::assertTrue($this->matcher->matches(new WebhookRoute()->setEventType('note'), 'note', self::attributes(['a' => 'b'])));
    }

    /**
     * @param array<string, string|int|bool> $attributes
     */
    private static function attributes(array $attributes): EventContext
    {
        return new EventContext(attributes: $attributes);
    }
}
