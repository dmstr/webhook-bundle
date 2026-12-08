<?php

// file generated with AI assistance: Claude Code - 2026-12-08 10:00:35 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\Tests\Unit\Classifier;

use Dmstr\Webhook\Classifier\ClassificationFailedException;
use Dmstr\Webhook\Classifier\ClassificationFailureListener;
use Dmstr\Webhook\Classifier\ClassifyEvent;
use Dmstr\Webhook\Entity\WebhookEvent;
use Dmstr\Webhook\Model\IgnoreReason;
use Dmstr\Webhook\Tests\Support\ClassifierHarness;
use Dmstr\Webhook\Tests\Support\HostTestMessage;
use Monolog\Level;
use Monolog\LogRecord;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Event\WorkerMessageFailedEvent;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Uid\Uuid;

/**
 * The listener that gives a classification up, without kernel and
 * database: a `classifying` event becomes `ignored` (`classifier_failed`)
 * once Messenger stops retrying, when no claim or only an expired one
 * holds it; an event another attempt holds with a live claim stays
 * `classifying` (logged as left to that attempt); a retry pending, another
 * message, an event that meanwhile was routed and an invalid id change
 * nothing; the log names the category only, never the message of a
 * throwable.
 */
final class ClassificationFailureListenerTest extends TestCase
{
    private const string MARKER = 'listener-text-marker-Wm3Kc8';

    private ClassifierHarness $harness;
    private ClassificationFailureListener $listener;

    protected function setUp(): void
    {
        $this->harness = new ClassifierHarness($this);
        $this->listener = new ClassificationFailureListener($this->harness->intake->events, $this->harness->logger, $this->harness->intake->clock, ClassifierHarness::LEASE);
    }

    public function testAGivenUpClassificationIgnoresTheEvent(): void
    {
        $eventId = $this->harness->classifying('given-up');
        $message = new ClassifyEvent($eventId);

        ($this->listener)($this->failed($message, $this->wrapped($message, new ClassificationFailedException(ClassificationFailedException::AGENT_FAILED))));

        $row = $this->harness->row($eventId);
        self::assertSame(WebhookEvent::STATUS_IGNORED, $row['status']);
        self::assertSame(IgnoreReason::ClassifierFailed->value, $row['reason']);
        $errors = $this->errors();
        self::assertCount(1, $errors);
        self::assertSame(ClassificationFailureListener::FAILED_MESSAGE, $errors[0]->message);
        self::assertSame(['event_id' => $eventId, 'category' => ClassificationFailedException::AGENT_FAILED, 'reason' => 'classifier_failed'], $errors[0]->context);
    }

    public function testAnEventWithAnExpiredClaimIsIgnored(): void
    {
        $eventId = $this->harness->classifying('expired');
        self::assertTrue($this->harness->intake->events->claimClassification(Uuid::fromString($eventId), $this->harness->intake->clock->now(), ClassifierHarness::LEASE));
        $this->harness->intake->clock->sleep(ClassifierHarness::LEASE + 1);

        ($this->listener)($this->failed(new ClassifyEvent($eventId), new ClassificationFailedException(ClassificationFailedException::CLASSIFICATION_FAILED)));

        $row = $this->harness->row($eventId);
        self::assertSame(WebhookEvent::STATUS_IGNORED, $row['status']);
        self::assertSame(IgnoreReason::ClassifierFailed->value, $row['reason']);
        self::assertSame(ClassificationFailureListener::FAILED_MESSAGE, $this->errors()[0]->message);
        self::assertSame([], $this->harness->records(ClassificationFailureListener::LEFT_TO_ATTEMPT_MESSAGE));
    }

    public function testAnEventAnotherAttemptHoldsWithALiveClaimIsLeftToThatAttempt(): void
    {
        $eventId = $this->harness->classifying('claimed');
        $claimedAt = $this->harness->intake->clock->now();
        self::assertTrue($this->harness->intake->events->claimClassification(Uuid::fromString($eventId), $claimedAt, ClassifierHarness::LEASE));
        $this->harness->intake->clock->sleep(ClassifierHarness::LEASE - 1);
        $before = $this->harness->row($eventId);
        $message = new ClassifyEvent($eventId);

        ($this->listener)($this->failed($message, $this->wrapped($message, new ClassificationFailedException(ClassificationFailedException::AGENT_FAILED))));

        self::assertSame($before, $this->harness->row($eventId));
        self::assertSame(WebhookEvent::STATUS_CLASSIFYING, $this->harness->row($eventId)['status']);
        self::assertNull($this->harness->row($eventId)['reason'] ?? null);
        self::assertSame([], $this->errors());
        $left = $this->harness->records(ClassificationFailureListener::LEFT_TO_ATTEMPT_MESSAGE);
        self::assertCount(1, $left);
        self::assertSame(Level::Info, $left[0]->level);
        self::assertSame('webhook', $left[0]->channel);
        self::assertSame(['event_id' => $eventId, 'category' => ClassificationFailedException::AGENT_FAILED], $left[0]->context);

        // The running attempt still finishes the event with its own claim.
        self::assertTrue($this->harness->intake->events->ignoreClassified(Uuid::fromString($eventId), IgnoreReason::ClassifierNoRoute, $claimedAt));
        self::assertSame(IgnoreReason::ClassifierNoRoute->value, $this->harness->row($eventId)['reason']);
    }

    public function testALeaseBelowOneSecondIsRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new ClassificationFailureListener($this->harness->intake->events, $this->harness->logger, $this->harness->intake->clock, 0);
    }

    public function testARetryPendingLeavesTheEventClassifying(): void
    {
        $eventId = $this->harness->classifying('retry');
        $message = new ClassifyEvent($eventId);
        $event = $this->failed($message, $this->wrapped($message, new ClassificationFailedException(ClassificationFailedException::AGENT_FAILED)));
        $event->setForRetry();

        ($this->listener)($event);

        self::assertSame(WebhookEvent::STATUS_CLASSIFYING, $this->harness->row($eventId)['status']);
        self::assertSame([], $this->errors());
    }

    public function testAnotherMessageAndAnInvalidIdAreIgnored(): void
    {
        $eventId = $this->harness->classifying('other');
        $writes = \count($this->harness->intake->store->writes);

        ($this->listener)($this->failed(new HostTestMessage($eventId), new \RuntimeException('other')));
        ($this->listener)($this->failed(new ClassifyEvent('not-a-uuid'), new ClassificationFailedException(ClassificationFailedException::AGENT_FAILED)));

        self::assertSame(WebhookEvent::STATUS_CLASSIFYING, $this->harness->row($eventId)['status']);
        self::assertCount($writes, $this->harness->intake->store->writes);
        self::assertSame([], $this->errors());
    }

    public function testARoutedEventStaysRouted(): void
    {
        $eventId = $this->harness->classifying('routed');
        self::assertTrue($this->harness->intake->events->routeClassified(Uuid::fromString($eventId), $this->harness->routeId('routed', 'bugs')));

        ($this->listener)($this->failed(new ClassifyEvent($eventId), new ClassificationFailedException(ClassificationFailedException::AGENT_FAILED)));

        self::assertSame(WebhookEvent::STATUS_ROUTED, $this->harness->row($eventId)['status']);
        self::assertSame([], $this->errors());
        self::assertSame([], $this->harness->records(ClassificationFailureListener::LEFT_TO_ATTEMPT_MESSAGE));
    }

    public function testAnIgnoredEventStaysAsItIs(): void
    {
        $eventId = $this->harness->classifying('ignored');
        self::assertTrue($this->harness->intake->events->ignoreClassified(Uuid::fromString($eventId), IgnoreReason::ClassifierNoRoute));
        $writes = \count($this->harness->intake->store->writesOf($eventId));

        ($this->listener)($this->failed(new ClassifyEvent($eventId), new ClassificationFailedException(ClassificationFailedException::AGENT_FAILED)));

        self::assertSame(IgnoreReason::ClassifierNoRoute->value, $this->harness->row($eventId)['reason']);
        self::assertCount($writes, $this->harness->intake->store->writesOf($eventId));
        self::assertSame([], $this->errors());
        self::assertSame([], $this->harness->records(ClassificationFailureListener::LEFT_TO_ATTEMPT_MESSAGE));
    }

    public function testAnyOtherThrowableIsClassificationFailedWithoutItsMessage(): void
    {
        $eventId = $this->harness->classifying('other-throwable');
        $message = new ClassifyEvent($eventId);

        ($this->listener)($this->failed($message, $this->wrapped($message, new \RuntimeException(self::MARKER))));

        self::assertSame(IgnoreReason::ClassifierFailed->value, $this->harness->row($eventId)['reason']);
        self::assertSame(ClassificationFailedException::CLASSIFICATION_FAILED, $this->errors()[0]->context['category']);
        self::assertStringNotContainsString(self::MARKER, $this->harness->logText());
    }

    public function testTheCategoryOfAThrowable(): void
    {
        $message = new ClassifyEvent('0193a5b0-0000-7000-8000-0000000000cc');
        $failure = new ClassificationFailedException(ClassificationFailedException::AGENT_FAILED);

        self::assertSame('agent_failed', ClassificationFailureListener::category($failure));
        self::assertSame('agent_failed', ClassificationFailureListener::category($this->wrapped($message, $failure)));
        self::assertSame('agent_failed', ClassificationFailureListener::category($this->wrapped($message, $this->wrapped($message, $failure))));
        self::assertSame('classification_failed', ClassificationFailureListener::category(new \LogicException(self::MARKER)));
    }

    private function failed(object $message, \Throwable $throwable): WorkerMessageFailedEvent
    {
        return new WorkerMessageFailedEvent(new Envelope($message), 'webhook', $throwable);
    }

    private function wrapped(object $message, \Throwable $throwable): HandlerFailedException
    {
        return new HandlerFailedException(new Envelope($message), ['handler' => $throwable]);
    }

    /** @return list<LogRecord> */
    private function errors(): array
    {
        return array_values(array_filter(
            $this->harness->intake->log->getRecords(),
            static fn (LogRecord $record): bool => $record->level->isHigherThan(Level::Warning),
        ));
    }
}

// - revised 2026-12-08 (a live claim of another attempt leaves the event to it)
