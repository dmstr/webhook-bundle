<?php

// file generated with AI assistance: Claude Code - 2026-12-05 23:58:00 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\Tests\Unit\Process\Start;

use Dmstr\Webhook\Adapter\GitlabParser;
use Dmstr\Webhook\Entity\WebhookEvent;
use Dmstr\Webhook\Model\EndpointMode;
use Dmstr\Webhook\Process\ProcessEngineFailure;
use Dmstr\Webhook\Process\Start\ProcessStartFailedException;
use Dmstr\Webhook\Process\Start\ProcessStartFailure;
use Dmstr\Webhook\Process\Start\ProcessStartFailureListener;
use Dmstr\Webhook\Process\Start\StartProcess;
use Dmstr\Webhook\Tests\Support\GitlabFixtures;
use Dmstr\Webhook\Tests\Support\HostTestMessage;
use Dmstr\Webhook\Tests\Support\IntakeHarness;
use Monolog\Level;
use Monolog\Logger;
use Monolog\LogRecord;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Event\WorkerMessageFailedEvent;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Uid\Uuid;

/**
 * The listener that gives a start up, without kernel and database
 * ({@see IntakeHarness} over the in-memory rows): a `routed` event becomes
 * `failed` with the category only once Messenger stops retrying; a retry
 * pending, another message, an event that meanwhile `started` and an
 * invalid id change nothing; any other throwable is `start_failed`, its
 * message never reaches the row or the log.
 */
final class ProcessStartFailureListenerTest extends TestCase
{
    private const string MARKER = 'engine-text-marker-Kp4Rw7';

    private IntakeHarness $harness;
    private ProcessStartFailureListener $listener;

    protected function setUp(): void
    {
        $this->harness = new IntakeHarness($this);
        $this->listener = new ProcessStartFailureListener($this->harness->events, new Logger('webhook', [$this->harness->log]));
    }

    public function testAGivenUpStartFailsTheRoutedEventWithItsCategory(): void
    {
        $eventId = $this->routedEvent();
        $message = new StartProcess($eventId->toRfc4122());

        ($this->listener)($this->failed($message, $this->wrapped($message, ProcessStartFailedException::of(ProcessEngineFailure::DefinitionNotDeployed->value))));

        $row = $this->harness->row($eventId);
        self::assertSame(WebhookEvent::STATUS_FAILED, $row['status']);
        self::assertSame(ProcessEngineFailure::DefinitionNotDeployed->value, $row['reason']);
        $errors = $this->errors();
        self::assertCount(1, $errors);
        self::assertSame(ProcessStartFailureListener::FAILED_MESSAGE, $errors[0]->message);
        self::assertSame(['event_id' => $eventId->toRfc4122(), 'category' => ProcessEngineFailure::DefinitionNotDeployed->value], $errors[0]->context);
    }

    public function testAnUnwrappedFailureIsReadToo(): void
    {
        $eventId = $this->routedEvent();
        $message = new StartProcess($eventId->toRfc4122());

        ($this->listener)($this->failed($message, ProcessStartFailedException::of(ProcessEngineFailure::EngineUnreachable->value)));

        self::assertSame(ProcessEngineFailure::EngineUnreachable->value, $this->harness->row($eventId)['reason']);
    }

    public function testARetryPendingLeavesTheEventRouted(): void
    {
        $eventId = $this->routedEvent();
        $message = new StartProcess($eventId->toRfc4122());
        $event = $this->failed($message, $this->wrapped($message, ProcessStartFailedException::of(ProcessEngineFailure::EngineUnreachable->value)));
        $event->setForRetry();

        ($this->listener)($event);

        self::assertSame(WebhookEvent::STATUS_ROUTED, $this->harness->row($eventId)['status']);
        self::assertSame([], $this->errors());
    }

    public function testAnotherMessageIsIgnored(): void
    {
        $eventId = $this->routedEvent();
        $writes = \count($this->harness->store->writes);

        ($this->listener)($this->failed(new HostTestMessage($eventId->toRfc4122()), new \RuntimeException('other')));

        self::assertSame(WebhookEvent::STATUS_ROUTED, $this->harness->row($eventId)['status']);
        self::assertCount($writes, $this->harness->store->writes);
        self::assertSame([], $this->errors());
    }

    public function testAnInvalidEventIdIsIgnored(): void
    {
        $writes = \count($this->harness->store->writes);

        ($this->listener)($this->failed(new StartProcess('not-a-uuid'), ProcessStartFailedException::of(ProcessStartFailure::START_FAILED)));

        self::assertCount($writes, $this->harness->store->writes);
        self::assertSame([], $this->errors());
    }

    public function testAStartedEventStaysStarted(): void
    {
        $eventId = $this->routedEvent();
        self::assertTrue($this->harness->events->transition($eventId, WebhookEvent::STATUS_STARTED, null, null, WebhookEvent::STATUS_ROUTED));
        $message = new StartProcess($eventId->toRfc4122());

        ($this->listener)($this->failed($message, $this->wrapped($message, ProcessStartFailedException::of(ProcessEngineFailure::EngineError->value))));

        $row = $this->harness->row($eventId);
        self::assertSame(WebhookEvent::STATUS_STARTED, $row['status']);
        self::assertNull($row['reason']);
        self::assertSame([], $this->errors());
    }

    public function testAnyOtherThrowableIsStartFailedWithoutItsMessage(): void
    {
        $eventId = $this->routedEvent();
        $message = new StartProcess($eventId->toRfc4122());

        ($this->listener)($this->failed($message, $this->wrapped($message, new \RuntimeException(self::MARKER))));

        $row = $this->harness->row($eventId);
        self::assertSame(WebhookEvent::STATUS_FAILED, $row['status']);
        self::assertSame(ProcessStartFailure::START_FAILED, $row['reason']);
        $logged = '';
        foreach ($this->harness->log->getRecords() as $record) {
            $logged .= $record->message.json_encode($record->context, \JSON_THROW_ON_ERROR)."\n";
        }
        self::assertStringNotContainsString(self::MARKER, $logged);
        self::assertStringContainsString(ProcessStartFailure::START_FAILED, $logged);
    }

    public function testTheCategoryOfAThrowable(): void
    {
        $message = new StartProcess(Uuid::v7()->toRfc4122());
        $failure = ProcessStartFailedException::of(ProcessStartFailure::ROUTE_MISSING);

        self::assertSame(ProcessStartFailure::ROUTE_MISSING, ProcessStartFailureListener::category($failure));
        self::assertSame(ProcessStartFailure::ROUTE_MISSING, ProcessStartFailureListener::category($this->wrapped($message, $failure)));
        // Messenger nests a handler failure of a nested dispatch.
        self::assertSame(ProcessStartFailure::ROUTE_MISSING, ProcessStartFailureListener::category($this->wrapped($message, $this->wrapped($message, $failure))));
        self::assertSame(ProcessStartFailure::START_FAILED, ProcessStartFailureListener::category(new \LogicException(self::MARKER)));
        self::assertSame(ProcessStartFailure::START_FAILED, ProcessStartFailureListener::category($this->wrapped($message, new \LogicException(self::MARKER))));
    }

    /**
     * A GitLab process endpoint with one catch-all route and the mention of
     * the fixtures delivered to it: `routed`.
     */
    private function routedEvent(): Uuid
    {
        $slug = 'listener-'.bin2hex(random_bytes(4));
        $endpoint = $this->harness->endpoint($slug, GitlabParser::SOURCE, GitlabFixtures::TOKEN, EndpointMode::Process, [
            'actorId' => GitlabFixtures::BOT_ID,
            'actorHandle' => GitlabFixtures::BOT_HANDLE,
            'allowedActorIds' => [GitlabFixtures::ANN_ID],
        ]);
        $this->harness->store->route($endpoint, 'all');

        $outcome = $this->harness->receive($slug, GitlabFixtures::headers('note-merge-request-mention'), GitlabFixtures::body('note-merge-request-mention'));

        self::assertSame(202, $outcome->statusCode());
        $eventId = $outcome->events[0]->eventId;
        self::assertNotNull($eventId);
        self::assertSame(WebhookEvent::STATUS_ROUTED, $this->harness->row($eventId)['status']);

        return $eventId;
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
            $this->harness->log->getRecords(),
            static fn (LogRecord $record): bool => $record->level->isHigherThan(Level::Warning),
        ));
    }
}
