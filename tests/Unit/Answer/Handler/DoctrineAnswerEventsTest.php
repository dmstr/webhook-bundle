<?php

// file generated with AI assistance: Claude Code - 2026-12-07 12:12:16 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\Tests\Unit\Answer\Handler;

use Dmstr\Webhook\Answer\DoctrineAnswerEvents;
use Dmstr\Webhook\Entity\WebhookEndpoint;
use Dmstr\Webhook\Entity\WebhookEvent;
use Dmstr\Webhook\Entity\WebhookRoute;
use Dmstr\Webhook\Intake\EventStore;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Uid\Uuid;

/**
 * The reads of {@see DoctrineAnswerEvents}: every job starts with a cleared
 * entity manager (long-running worker), and the route's agent counts only
 * for a route of the event's endpoint. The writes delegate to
 * {@see EventStore} and are covered with it.
 */
final class DoctrineAnswerEventsTest extends TestCase
{
    public function testLoadClearsTheEntityManagerBeforeReading(): void
    {
        $id = Uuid::v7();
        $event = new WebhookEvent(new WebhookEndpoint(), 'key', '{}', '/webhook/sample', 'note');
        $calls = [];
        $entityManager = $this->createMock(EntityManagerInterface::class);
        $entityManager->expects(self::once())->method('clear')->willReturnCallback(static function () use (&$calls): void {
            $calls[] = 'clear';
        });
        $entityManager->expects(self::once())->method('find')->with(WebhookEvent::class, $id)->willReturnCallback(static function () use (&$calls, $event): WebhookEvent {
            $calls[] = 'find';

            return $event;
        });

        self::assertSame($event, new DoctrineAnswerEvents($entityManager, new EventStore($entityManager))->load($id));
        self::assertSame(['clear', 'find'], $calls);
    }

    public function testRouteAgentOfTheEventsEndpointOnly(): void
    {
        $endpoint = new WebhookEndpoint();
        $route = new WebhookRoute()->setEndpoint($endpoint)->setAgent('route-agent');
        $foreign = new WebhookRoute()->setEndpoint(new WebhookEndpoint())->setAgent('foreign-agent');
        $routes = [$route->getId()->toRfc4122() => $route, $foreign->getId()->toRfc4122() => $foreign];

        $entityManager = $this->createStub(EntityManagerInterface::class);
        $entityManager->method('find')->willReturnCallback(static fn (string $class, Uuid $id): ?WebhookRoute => $routes[$id->toRfc4122()] ?? null);
        $events = new DoctrineAnswerEvents($entityManager, new EventStore($entityManager));

        $event = new WebhookEvent($endpoint, 'key', '{}', '/webhook/sample', 'note');
        self::assertNull($events->routeAgent($event), 'No route.');
        self::assertSame('route-agent', $events->routeAgent($event->setRoute($route->getId()->toRfc4122())));
        self::assertNull($events->routeAgent($event->setRoute($foreign->getId()->toRfc4122())));
        self::assertNull($events->routeAgent($event->setRoute('not-a-uuid')));
        self::assertNull($events->routeAgent($event->setRoute(Uuid::v7()->toRfc4122())));
    }
}
