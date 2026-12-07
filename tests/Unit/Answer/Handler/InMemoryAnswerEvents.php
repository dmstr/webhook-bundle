<?php

// file generated with AI assistance: Claude Code - 2026-12-07 12:12:16 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\Tests\Unit\Answer\Handler;

use Dmstr\Webhook\Answer\AnswerEventsInterface;
use Dmstr\Webhook\Entity\WebhookEvent;
use Symfony\Component\Uid\Uuid;

/**
 * {@see AnswerEventsInterface} over in-memory events, with the semantics of
 * the conditional updates of {@see \Dmstr\Webhook\Intake\EventStore}: a
 * claim matches a `started` event without reply reference whose claim is
 * empty or expired and counts the attempt; release and record need the
 * attempt's own claim; fail needs `started`.
 *
 * Test controls: {@see self::$claimDenied} (another attempt holds the
 * claim), {@see self::$recordFails} (the claim was lost after posting),
 * {@see self::$throwOn} (a method that throws, with a marker message), and
 * every call in {@see self::$calls}.
 */
final class InMemoryAnswerEvents implements AnswerEventsInterface
{
    /** @var array<string, WebhookEvent> by id */
    public array $events = [];

    /** @var array<string, \DateTimeImmutable> claims by event id */
    public array $claims = [];

    /** @var array<string, int> attempt counters by event id */
    public array $attempts = [];

    /** @var array<string, string> route agents by event id */
    public array $routeAgents = [];

    public bool $claimDenied = false;

    public bool $recordFails = false;

    /** @var array<string, string> method name => exception message */
    public array $throwOn = [];

    /** @var list<array{string, array<int, mixed>}> */
    public array $calls = [];

    /** How often {@see self::load()} ran, i.e. how often the identity map was cleared. */
    public int $loads = 0;

    public function add(WebhookEvent $event, int $attempts = 0): void
    {
        $this->events[$event->getId()->toRfc4122()] = $event;
        $this->attempts[$event->getId()->toRfc4122()] = $attempts;
    }

    public function load(Uuid $eventId): ?WebhookEvent
    {
        $this->call(__FUNCTION__, [$eventId]);
        ++$this->loads;

        return $this->events[$eventId->toRfc4122()] ?? null;
    }

    public function routeAgent(WebhookEvent $event): ?string
    {
        $this->call(__FUNCTION__, [$event->getId()]);

        return $this->routeAgents[$event->getId()->toRfc4122()] ?? null;
    }

    public function claim(Uuid $eventId, \DateTimeImmutable $now, int $leaseSeconds): ?int
    {
        $this->call(__FUNCTION__, [$eventId, $now, $leaseSeconds]);
        $key = $eventId->toRfc4122();
        $event = $this->events[$key] ?? null;
        $claim = $this->claims[$key] ?? null;
        if ($this->claimDenied || null === $event || WebhookEvent::STATUS_STARTED !== $event->getStatus() || null !== $event->getReplyReference()
            || (null !== $claim && $claim >= $now->modify(\sprintf('-%d seconds', $leaseSeconds)))) {
            return null;
        }
        $this->claims[$key] = $now;

        return $this->attempts[$key] = ($this->attempts[$key] ?? 0) + 1;
    }

    public function release(Uuid $eventId, \DateTimeImmutable $claimedAt, ?string $category = null): bool
    {
        $this->call(__FUNCTION__, [$eventId, $claimedAt, $category]);
        $key = $eventId->toRfc4122();
        if (!$this->ownsClaim($key, $claimedAt)) {
            return false;
        }
        unset($this->claims[$key]);
        if (null !== $category) {
            $this->events[$key]->setError($category);
        }

        return true;
    }

    public function record(Uuid $eventId, \DateTimeImmutable $claimedAt, string $replyReference): bool
    {
        $this->call(__FUNCTION__, [$eventId, $claimedAt, $replyReference]);
        $key = $eventId->toRfc4122();
        if ($this->recordFails || !$this->ownsClaim($key, $claimedAt)) {
            return false;
        }
        unset($this->claims[$key]);
        $this->events[$key]->setStatus(WebhookEvent::STATUS_COMPLETED)->setReplyReference($replyReference)->setError(null);

        return true;
    }

    public function fail(Uuid $eventId, string $category, ?string $replyReference = null): bool
    {
        $this->call(__FUNCTION__, [$eventId, $category, $replyReference]);
        $key = $eventId->toRfc4122();
        $event = $this->events[$key] ?? null;
        if (null === $event || WebhookEvent::STATUS_STARTED !== $event->getStatus()) {
            return false;
        }
        unset($this->claims[$key]);
        $event->setStatus(WebhookEvent::STATUS_FAILED, $category)->setError($category);
        if (null !== $replyReference) {
            $event->setReplyReference($replyReference);
        }

        return true;
    }

    /**
     * The calls of one method.
     *
     * @return list<array<int, mixed>>
     */
    public function callsOf(string $method): array
    {
        return array_values(array_map(
            static fn (array $call): array => $call[1],
            array_filter($this->calls, static fn (array $call): bool => $method === $call[0]),
        ));
    }

    /**
     * @param array<int, mixed> $arguments
     */
    private function call(string $method, array $arguments): void
    {
        $this->calls[] = [$method, $arguments];
        if (isset($this->throwOn[$method])) {
            throw new \RuntimeException($this->throwOn[$method]);
        }
    }

    private function ownsClaim(string $key, \DateTimeImmutable $claimedAt): bool
    {
        $event = $this->events[$key] ?? null;

        return null !== $event && WebhookEvent::STATUS_STARTED === $event->getStatus()
            && isset($this->claims[$key]) && $this->claims[$key] == $claimedAt;
    }
}
