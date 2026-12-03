<?php

// file generated with AI assistance: Claude Code - 2026-12-03 18:40:18 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\Tests\Unit\Routing;

use Dmstr\Webhook\Entity\WebhookEndpoint;
use Dmstr\Webhook\Entity\WebhookRoute;
use Dmstr\Webhook\Model\EventContext;
use Dmstr\Webhook\Routing\EventRouter;
use Dmstr\Webhook\Routing\RouteMatcher;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\EntityRepository;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Uid\Uuid;

/**
 * The router over an in-memory repository: the first matching active route
 * of the endpoint by priority, then `createdAt`, then id, whatever order
 * the repository returns.
 */
final class EventRouterTest extends TestCase
{
    /** @var list<WebhookRoute> */
    private array $routes = [];

    /** @var list<array<string, mixed>> */
    private array $queries = [];

    private WebhookEndpoint $endpoint;

    protected function setUp(): void
    {
        $this->endpoint = new WebhookEndpoint()->setSlug('bot')->setMode('process');
    }

    public function testNoRoutesGiveNoMatch(): void
    {
        self::assertNull($this->router()->route($this->endpoint, 'note', EventContext::none()));
    }

    public function testTheLowestPriorityWins(): void
    {
        $this->add('late', priority: 10);
        $this->add('early', priority: -5);
        $this->add('middle', priority: 0);

        self::assertSame('early', $this->router()->route($this->endpoint, 'note', EventContext::none())?->getName());
        self::assertSame(['early', 'middle', 'late'], $this->names($this->router()->activeRoutes($this->endpoint)));
    }

    public function testTiesAreOrderedByCreatedAtThenId(): void
    {
        $this->add('newer', createdAt: '2026-12-03 10:00:01');
        $this->add('second-of-twins', createdAt: '2026-12-03 10:00:00', id: '00000000-0000-4000-8000-000000000002');
        $this->add('first-of-twins', createdAt: '2026-12-03 10:00:00', id: '00000000-0000-4000-8000-000000000001');
        $this->add('higher', priority: 1, createdAt: '2026-12-03 09:00:00');

        self::assertSame(['first-of-twins', 'second-of-twins', 'newer', 'higher'], $this->names($this->router()->activeRoutes($this->endpoint)));
    }

    public function testTheFirstMatchingRouteInOrderWins(): void
    {
        $this->add('issues', priority: 0, filters: ['target_kind' => 'issue']);
        $this->add('merge-requests', priority: 1, filters: ['target_kind' => 'merge_request']);
        $this->add('fallback', priority: 2);

        $context = new EventContext(attributes: ['target_kind' => 'merge_request']);
        self::assertSame('merge-requests', $this->router()->route($this->endpoint, 'note', $context)?->getName());

        self::assertSame('fallback', $this->router()->route($this->endpoint, 'note', EventContext::none())?->getName());
    }

    public function testNoMatchingRouteGivesNull(): void
    {
        $this->add('notes', eventType: 'note');

        self::assertNull($this->router()->route($this->endpoint, 'merge_request', EventContext::none()));
    }

    public function testInactiveRoutesAndRoutesOfOtherEndpointsAreSkipped(): void
    {
        $this->add('inactive', priority: -10)->setActive(false);
        $other = new WebhookEndpoint()->setSlug('other')->setMode('process');
        $this->add('foreign', priority: -5)->setEndpoint($other);
        $this->add('own', priority: 0);

        self::assertSame('own', $this->router()->route($this->endpoint, 'note', EventContext::none())?->getName());
        self::assertSame(['endpoint' => $this->endpoint, 'active' => true], $this->queries[0]);
    }

    public function testAnInactiveRouteNeverMatchesEvenIfTheRepositoryReturnsIt(): void
    {
        $this->add('inactive')->setActive(false);

        $repository = $this->createStub(EntityRepository::class);
        $repository->method('findBy')->willReturn($this->routes);
        $entityManager = $this->createStub(EntityManagerInterface::class);
        $entityManager->method('getRepository')->willReturn($repository);

        self::assertNull(new EventRouter($entityManager, new RouteMatcher())->route($this->endpoint, 'note', EventContext::none()));
    }

    private function router(): EventRouter
    {
        $repository = $this->createStub(EntityRepository::class);
        $repository->method('findBy')->willReturnCallback(function (array $criteria): array {
            $this->queries[] = $criteria;

            // Deliberately reversed, so the router cannot rely on the insertion order.
            return array_reverse(array_values(array_filter(
                $this->routes,
                static fn (WebhookRoute $route): bool => $route->getEndpoint() === $criteria['endpoint'] && $route->isActive() === $criteria['active'],
            )));
        });

        $entityManager = $this->createStub(EntityManagerInterface::class);
        $entityManager->method('getRepository')->willReturnCallback(
            static fn (string $class): EntityRepository => WebhookRoute::class === $class ? $repository : throw new \LogicException($class),
        );

        return new EventRouter($entityManager, new RouteMatcher());
    }

    /**
     * @param array<string, string|int|bool> $filters
     */
    private function add(string $name, int $priority = 0, ?string $eventType = null, array $filters = [], ?string $createdAt = null, ?string $id = null): WebhookRoute
    {
        $route = new WebhookRoute()
            ->setEndpoint($this->endpoint)
            ->setName($name)
            ->setEventType($eventType)
            ->setFilters($filters)
            ->setProcessDefinitionKey('review')
            ->setPriority($priority);
        if (null !== $createdAt) {
            new \ReflectionProperty(WebhookRoute::class, 'createdAt')->setValue($route, new \DateTimeImmutable($createdAt));
        }
        if (null !== $id) {
            new \ReflectionProperty(WebhookRoute::class, 'id')->setValue($route, Uuid::fromString($id));
        }
        $this->routes[] = $route;

        return $route;
    }

    /**
     * @param list<WebhookRoute> $routes
     *
     * @return list<string>
     */
    private function names(array $routes): array
    {
        return array_map(static fn (WebhookRoute $route): string => $route->getName(), $routes);
    }
}
