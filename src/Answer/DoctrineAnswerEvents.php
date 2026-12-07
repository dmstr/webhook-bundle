<?php

// file generated with AI assistance: Claude Code - 2026-12-07 12:12:16 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\Answer;

use Dmstr\Webhook\Entity\WebhookEvent;
use Dmstr\Webhook\Entity\WebhookRoute;
use Dmstr\Webhook\Intake\EventStore;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Uid\Uuid;

/**
 * {@see AnswerEventsInterface} on Doctrine: reads through the entity
 * manager, writes only through {@see EventStore} (one conditional DBAL
 * update each).
 *
 * {@see self::load()} clears the entity manager first: the answer worker is
 * a long-running console process, so an entity of an earlier job would be a
 * stale copy (the writes go around the unit of work) and memory would grow.
 */
final readonly class DoctrineAnswerEvents implements AnswerEventsInterface
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private EventStore $events,
    ) {
    }

    public function load(Uuid $eventId): ?WebhookEvent
    {
        $this->entityManager->clear();

        return $this->entityManager->find(WebhookEvent::class, $eventId);
    }

    public function routeAgent(WebhookEvent $event): ?string
    {
        $routeId = $event->getRoute();
        if (null === $routeId || !Uuid::isValid($routeId)) {
            return null;
        }
        $route = $this->entityManager->find(WebhookRoute::class, Uuid::fromString($routeId));
        if (!$route instanceof WebhookRoute || !$route->getEndpoint()?->getId()->equals($event->getEndpoint()->getId())) {
            return null;
        }

        return $route->getAgent();
    }

    public function claim(Uuid $eventId, \DateTimeImmutable $now, int $leaseSeconds): ?int
    {
        return $this->events->claimAnswer($eventId, $now, $leaseSeconds);
    }

    public function release(Uuid $eventId, \DateTimeImmutable $claimedAt, ?string $category = null): bool
    {
        return $this->events->releaseAnswer($eventId, $claimedAt, $category);
    }

    public function record(Uuid $eventId, \DateTimeImmutable $claimedAt, string $replyReference): bool
    {
        return $this->events->recordAnswer($eventId, $claimedAt, $replyReference);
    }

    public function fail(Uuid $eventId, string $category, ?string $replyReference = null): bool
    {
        return $this->events->failAnswer($eventId, $category, $replyReference);
    }
}
