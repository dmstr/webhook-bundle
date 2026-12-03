<?php

// file generated with AI assistance: Claude Code - 2026-12-03 18:40:18 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\Routing;

use Dmstr\Webhook\Entity\WebhookRoute;
use Dmstr\Webhook\Model\EventContext;

/**
 * The rule of one route against one event, without I/O. A route matches
 * when
 *
 *  - it is active,
 *  - its `eventType` is null (any type) or exactly the event's type, and
 *  - every entry of its `filters` is strictly equal (`===`) to the event's
 *    attribute of that name: `"1"` does not match `1`, `1` not `true`, and
 *    an attribute the event does not carry matches no value.
 *
 * An empty filter map adds no condition.
 */
final readonly class RouteMatcher
{
    public function matches(WebhookRoute $route, string $eventType, EventContext $context): bool
    {
        if (!$route->isActive()) {
            return false;
        }

        $routeType = $route->getEventType();
        if (null !== $routeType && $routeType !== $eventType) {
            return false;
        }

        foreach ($route->getFilters() as $name => $value) {
            if (!\array_key_exists($name, $context->attributes) || $context->attributes[$name] !== $value) {
                return false;
            }
        }

        return true;
    }
}
