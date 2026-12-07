<?php

// file generated with AI assistance: Claude Code - 2026-12-07 12:12:16 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\Answer;

use Dmstr\Webhook\Entity\WebhookEvent;
use Symfony\Component\Uid\Uuid;

/**
 * The events of the answer path as the answer workers see them: read one
 * event fresh, and the conditional writes of {@see \Dmstr\Webhook\Intake\EventStore}
 * (claim, release, record, fail). A narrow seam, so the state tables of
 * {@see AnswerHandler} and {@see ErrorAnswerHandler} are testable without a
 * database; {@see DoctrineAnswerEvents} is the implementation.
 *
 * An implementation may throw on a database failure; the handlers catch it.
 */
interface AnswerEventsInterface
{
    /**
     * The event, read fresh: nothing of an earlier job is kept (the worker
     * is a long-running process), so a status written by another process
     * is seen. Null when it does not exist.
     */
    public function load(Uuid $eventId): ?WebhookEvent;

    /**
     * The agent of the route the intake matched for the event, when the
     * route still exists, belongs to the event's endpoint and has one.
     */
    public function routeAgent(WebhookEvent $event): ?string;

    /** @see \Dmstr\Webhook\Intake\EventStore::claimAnswer() */
    public function claim(Uuid $eventId, \DateTimeImmutable $now, int $leaseSeconds): ?int;

    /** @see \Dmstr\Webhook\Intake\EventStore::releaseAnswer() */
    public function release(Uuid $eventId, \DateTimeImmutable $claimedAt, ?string $category = null): bool;

    /** @see \Dmstr\Webhook\Intake\EventStore::recordAnswer() */
    public function record(Uuid $eventId, \DateTimeImmutable $claimedAt, string $replyReference): bool;

    /** @see \Dmstr\Webhook\Intake\EventStore::failAnswer() */
    public function fail(Uuid $eventId, string $category, ?string $replyReference = null): bool;
}
