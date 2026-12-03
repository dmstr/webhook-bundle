<?php

// file generated with AI assistance: Claude Code - 2026-12-03 18:32:03 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\Tests\Unit\Entity;

use Dmstr\Webhook\Entity\WebhookEndpoint;
use Dmstr\Webhook\Entity\WebhookRoute;
use Dmstr\Webhook\Tests\Support\InMemoryWebhookStore;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Uid\Uuid;

/**
 * The route entity without kernel and database: defaults, accessors, maps
 * that are not rewritten when unchanged, and the entity's constraints
 * (`UniqueEntity` needs Doctrine and is a no-op here).
 */
final class WebhookRouteTest extends TestCase
{
    public function testDefaults(): void
    {
        $route = new WebhookRoute();

        self::assertInstanceOf(Uuid::class, $route->getId());
        self::assertNull($route->getEndpoint());
        self::assertSame('', $route->getName());
        self::assertNull($route->getEventType());
        self::assertSame([], $route->getFilters());
        self::assertSame('', $route->getProcessDefinitionKey());
        self::assertSame([], $route->getVariables());
        self::assertNull($route->getAgent());
        self::assertSame(0, $route->getPriority());
        self::assertTrue($route->isActive());
        self::assertEqualsWithDelta(time(), $route->getCreatedAt()->getTimestamp(), 5);
        self::assertEqualsWithDelta(time(), $route->getUpdatedAt()->getTimestamp(), 5);
        self::assertNotEquals((string) $route->getId(), (string) new WebhookRoute()->getId());
    }

    public function testAccessors(): void
    {
        $endpoint = new WebhookEndpoint()->setSlug('gitlab')->setMode('process');
        $route = self::route($endpoint)
            ->setEventType('note')
            ->setAgent('/api/agents/reviewer')
            ->setPriority(-5)
            ->setActive(false);

        self::assertSame($endpoint, $route->getEndpoint());
        self::assertSame('mention', $route->getName());
        self::assertSame('note', $route->getEventType());
        self::assertSame(['noteable_type' => 'MergeRequest', 'project_id' => 42, 'confidential' => false], $route->getFilters());
        self::assertSame('review', $route->getProcessDefinitionKey());
        self::assertSame(['language' => 'en', 'depth' => 2, 'dryRun' => true], $route->getVariables());
        self::assertSame('/api/agents/reviewer', $route->getAgent());
        self::assertSame(-5, $route->getPriority());
        self::assertFalse($route->isActive());

        $route->setEventType('')->setAgent('');
        self::assertNull($route->getEventType());
        self::assertNull($route->getAgent());
    }

    public function testUpdateStampsUpdatedAt(): void
    {
        $route = new WebhookRoute();
        $before = $route->getUpdatedAt();
        usleep(1000);

        $route->onPreUpdate();

        self::assertGreaterThan($before, $route->getUpdatedAt());
        self::assertLessThan($route->getUpdatedAt(), $route->getCreatedAt());
    }

    public function testAnEqualMapKeepsTheStoredOneAndAChangedMapReplacesIt(): void
    {
        $route = new WebhookRoute()->setFilters(['a' => 'x', 'b' => 1])->setVariables(['v' => true, 'w' => 'y']);

        // Same entries in another order: the stored map (and its order) stays.
        $route->setFilters(['b' => 1, 'a' => 'x'])->setVariables(['w' => 'y', 'v' => true]);
        self::assertSame(['a' => 'x', 'b' => 1], $route->getFilters());
        self::assertSame(['v' => true, 'w' => 'y'], $route->getVariables());

        // Strict comparison: "1" is not 1, "1" is not true.
        $route->setFilters(['a' => 'x', 'b' => '1'])->setVariables(['v' => '1', 'w' => 'y']);
        self::assertSame(['a' => 'x', 'b' => '1'], $route->getFilters());
        self::assertSame(['v' => '1', 'w' => 'y'], $route->getVariables());

        $route->setFilters(['a' => 'x'])->setVariables([]);
        self::assertSame(['a' => 'x'], $route->getFilters());
        self::assertSame([], $route->getVariables());
    }

    public function testAValidRouteHasNoViolations(): void
    {
        self::assertSame([], self::violations(self::route(new WebhookEndpoint())));
        self::assertSame([], self::violations(self::route(new WebhookEndpoint())->setFilters([])->setVariables([])));
    }

    /**
     * @return iterable<string, array{\Closure(WebhookRoute): mixed, string}>
     */
    public static function invalidRoutes(): iterable
    {
        yield 'no endpoint' => [static fn (WebhookRoute $route) => $route->setEndpoint(null), 'endpoint'];
        yield 'blank name' => [static fn (WebhookRoute $route) => $route->setName(''), 'name'];
        yield 'long name' => [static fn (WebhookRoute $route) => $route->setName(str_repeat('n', WebhookRoute::MAX_NAME_LENGTH + 1)), 'name'];
        yield 'long event type' => [static fn (WebhookRoute $route) => $route->setEventType(str_repeat('t', WebhookRoute::MAX_EVENT_TYPE_LENGTH + 1)), 'eventType'];
        yield 'blank process definition key' => [static fn (WebhookRoute $route) => $route->setProcessDefinitionKey(''), 'processDefinitionKey'];
        yield 'long agent' => [static fn (WebhookRoute $route) => $route->setAgent(str_repeat('a', WebhookRoute::MAX_REFERENCE_LENGTH + 1)), 'agent'];
        yield 'priority too low' => [static fn (WebhookRoute $route) => $route->setPriority(-WebhookRoute::MAX_PRIORITY - 1), 'priority'];
        yield 'priority too high' => [static fn (WebhookRoute $route) => $route->setPriority(WebhookRoute::MAX_PRIORITY + 1), 'priority'];
        yield 'filters as a list' => [static fn (WebhookRoute $route) => $route->setFilters(['MergeRequest']), 'filters'];
        yield 'filter name not snake case' => [static fn (WebhookRoute $route) => $route->setFilters(['NoteableType' => 'MergeRequest']), 'filters'];
        yield 'filter name too long' => [static fn (WebhookRoute $route) => $route->setFilters([str_repeat('a', 65) => 'x']), 'filters'];
        yield 'filter value null' => [static fn (WebhookRoute $route) => $route->setFilters(['project_id' => null]), 'filters[project_id]'];
        yield 'filter value float' => [static fn (WebhookRoute $route) => $route->setFilters(['project_id' => 4.2]), 'filters[project_id]'];
        yield 'filter value array' => [static fn (WebhookRoute $route) => $route->setFilters(['labels' => ['a']]), 'filters[labels]'];
        yield 'too many filters' => [static fn (WebhookRoute $route) => $route->setFilters(array_fill_keys(array_map(static fn (int $i): string => 'f'.$i, range(0, WebhookRoute::MAX_ENTRIES)), 'x')), 'filters'];
        yield 'variable name with a dash' => [static fn (WebhookRoute $route) => $route->setVariables(['dry-run' => true]), 'variables'];
        yield 'variable name starting with a digit' => [static fn (WebhookRoute $route) => $route->setVariables(['1st' => true]), 'variables'];
        yield 'variable value object' => [static fn (WebhookRoute $route) => $route->setVariables(['when' => new \stdClass()]), 'variables[when]'];
        yield 'variable value too long' => [static fn (WebhookRoute $route) => $route->setVariables(['text' => str_repeat('x', WebhookRoute::MAX_VALUE_LENGTH + 1)]), 'variables[text]'];
    }

    /**
     * @param \Closure(WebhookRoute): mixed $change
     */
    #[DataProvider('invalidRoutes')]
    public function testInvalidRoutesAreRejected(\Closure $change, string $path): void
    {
        $route = self::route(new WebhookEndpoint());
        $change($route);

        self::assertSame([$path], array_values(array_unique(self::violations($route))));
    }

    private static function route(WebhookEndpoint $endpoint): WebhookRoute
    {
        return new WebhookRoute()
            ->setEndpoint($endpoint)
            ->setName('mention')
            ->setFilters(['noteable_type' => 'MergeRequest', 'project_id' => 42, 'confidential' => false])
            ->setProcessDefinitionKey('review')
            ->setVariables(['language' => 'en', 'depth' => 2, 'dryRun' => true]);
    }

    /**
     * @return list<string> the property paths of the violations
     */
    private static function violations(WebhookRoute $route): array
    {
        $paths = [];
        foreach (new InMemoryWebhookStore()->validator->validate($route) as $violation) {
            $paths[] = $violation->getPropertyPath();
        }

        return $paths;
    }
}
