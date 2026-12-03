<?php

// file generated with AI assistance: Claude Code - 2026-12-03 18:40:18 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\Routing;

use Dmstr\Webhook\Entity\WebhookEndpoint;
use Dmstr\Webhook\Entity\WebhookRoute;
use Dmstr\Webhook\Model\EventContext;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Finds the route of an event: the first active route of the endpoint that
 * matches ({@see RouteMatcher}), in the order priority ascending, then
 * `createdAt`, then id.
 *
 * The active routes of the endpoint are loaded with a plain repository
 * query (portable to every Doctrine platform) and ordered here, so the
 * order of ties does not depend on how a platform stores and compares
 * UUIDs; an endpoint has few routes.
 */
final readonly class EventRouter
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private RouteMatcher $matcher,
    ) {
    }

    /** The first matching route; null when no active route matches. */
    public function route(WebhookEndpoint $endpoint, string $eventType, EventContext $context): ?WebhookRoute
    {
        foreach ($this->activeRoutes($endpoint) as $route) {
            if ($this->matcher->matches($route, $eventType, $context)) {
                return $route;
            }
        }

        return null;
    }

    /**
     * The endpoint's active routes in routing order.
     *
     * @return list<WebhookRoute>
     */
    public function activeRoutes(WebhookEndpoint $endpoint): array
    {
        /** @var list<WebhookRoute> $routes */
        $routes = $this->entityManager->getRepository(WebhookRoute::class)->findBy(['endpoint' => $endpoint, 'active' => true]);

        usort($routes, static fn (WebhookRoute $a, WebhookRoute $b): int => [$a->getPriority(), $a->getCreatedAt(), $a->getId()->toRfc4122()]
            <=> [$b->getPriority(), $b->getCreatedAt(), $b->getId()->toRfc4122()]);

        return $routes;
    }
}
