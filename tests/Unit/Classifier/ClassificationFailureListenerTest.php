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
 * once Messenger stops retrying; a retry pending, another message, an
 * event that meanwhile was routed and an invalid id change nothing; the
 * log names the category only, never the message of a throwable.
 */
final class ClassificationFailureListenerTest extends TestCase
{
    private const string MARKER = 'listener-text-marker-Wm3Kc8';

    private ClassifierHarness $harness;
    private ClassificationFailureListener $listener;

    protected function setUp(): void
    {
        $this->harness = new ClassifierHarness($this);
        $this->listener = new ClassificationFailureListener($this->harness->intake->events, $this->harness->logger);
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

    public function testAnEventWhoseAttemptStillHoldsAClaimIsIgnoredToo(): void
    {
        $eventId = $this->harness->classifying('claimed');
        self::assertTrue($this->harness->intake->events->claimClassification(Uuid::fromString($eventId), $this->harness->intake->clock->now(), ClassifierHarness::LEASE));

        ($this->listener)($this->failed(new ClassifyEvent($eventId), new ClassificationFailedException(ClassificationFailedException::CLASSIFICATION_FAILED)));

        self::assertSame(IgnoreReason::ClassifierFailed->value, $this->harness->row($eventId)['reason']);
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
