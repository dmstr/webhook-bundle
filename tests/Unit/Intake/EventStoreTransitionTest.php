<?php

// file generated with AI assistance: Claude Code - 2026-12-05 22:50:05 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\Tests\Unit\Intake;

use Dmstr\Webhook\Entity\WebhookEndpoint;
use Dmstr\Webhook\Entity\WebhookEvent;
use Dmstr\Webhook\Model\EndpointMode;
use Dmstr\Webhook\Tests\Kernel\ContextTestAdapter;
use Dmstr\Webhook\Tests\Support\IntakeHarness;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\RemoteEvent\RemoteEvent;
use Symfony\Component\Uid\Uuid;

/**
 * The conditional status transition of {@see \Dmstr\Webhook\Intake\EventStore}
 * with its origin status, without kernel and database ({@see IntakeHarness}
 * over the in-memory rows): the default origin `received`, the origin
 * `routed`, {@see \Dmstr\Webhook\Intake\EventStatusTransition} on a routed
 * event, and the rejected arguments. The conditional UPDATE against the
 * database: {@see \Dmstr\Webhook\Tests\Integration\Intake\IntakeMatrixDatabaseTest}.
 */
final class EventStoreTransitionTest extends TestCase
{
    private IntakeHarness $harness;
    private WebhookEndpoint $endpoint;
    private int $sequence = 0;

    protected function setUp(): void
    {
        $this->harness = new IntakeHarness($this);
        $this->endpoint = $this->harness->endpoint('transition-origin', mode: EndpointMode::Process);
    }

    public function testTheDefaultOriginIsReceived(): void
    {
        $received = $this->event(WebhookEvent::STATUS_RECEIVED);
        $routed = $this->event(WebhookEvent::STATUS_ROUTED);

        self::assertTrue($this->harness->events->transition($received, WebhookEvent::STATUS_ROUTED, null, 'route-id'));
        self::assertSame(WebhookEvent::STATUS_ROUTED, $this->harness->row($received)['status']);
        self::assertSame('route-id', $this->harness->row($received)['route']);
        // Once moved, the same call from the default origin changes nothing.
        self::assertFalse($this->harness->events->transition($received, WebhookEvent::STATUS_IGNORED, 'late'));
        self::assertFalse($this->harness->events->transition($routed, WebhookEvent::STATUS_FAILED, 'x'));
        self::assertSame(WebhookEvent::STATUS_ROUTED, $this->harness->row($routed)['status']);
        self::assertNull($this->harness->row($routed)['reason']);
        self::assertFalse($this->harness->events->transition(Uuid::v7(), WebhookEvent::STATUS_HANDLED), 'unknown event');
    }

    public function testATransitionFromRoutedChangesARoutedEventOnce(): void
    {
        $routed = $this->event(WebhookEvent::STATUS_ROUTED);

        self::assertTrue($this->harness->events->transition($routed, WebhookEvent::STATUS_FAILED, str_repeat('ä', 300), from: WebhookEvent::STATUS_ROUTED));
        self::assertSame(WebhookEvent::STATUS_FAILED, $this->harness->row($routed)['status']);
        self::assertSame(str_repeat('ä', 255), $this->harness->row($routed)['reason']);
        self::assertSame(['insert', 'update'], $this->harness->store->writesOf($routed));

        // The first transition wins.
        self::assertFalse($this->harness->events->transition($routed, WebhookEvent::STATUS_STARTED, from: WebhookEvent::STATUS_ROUTED));
        self::assertSame(WebhookEvent::STATUS_FAILED, $this->harness->row($routed)['status']);
        self::assertFalse($this->harness->events->transition(Uuid::v7(), WebhookEvent::STATUS_STARTED, from: WebhookEvent::STATUS_ROUTED), 'unknown event');
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function notRouted(): iterable
    {
        foreach ([WebhookEvent::STATUS_RECEIVED, WebhookEvent::STATUS_HANDLED, WebhookEvent::STATUS_IGNORED, WebhookEvent::STATUS_FAILED] as $status) {
            yield $status => [$status];
        }
    }

    #[DataProvider('notRouted')]
    public function testATransitionFromRoutedLeavesAnEventInAnotherStatusUntouched(string $status): void
    {
        $eventId = $this->event($status, 'kept');
        $before = $this->harness->row($eventId);

        self::assertFalse($this->harness->events->transition($eventId, WebhookEvent::STATUS_STARTED, 'x', from: WebhookEvent::STATUS_ROUTED));
        self::assertFalse($this->harness->events->transition($eventId, WebhookEvent::STATUS_FAILED, 'x', from: WebhookEvent::STATUS_ROUTED));
        self::assertSame($before, $this->harness->row($eventId));
        self::assertSame(['insert'], $this->harness->store->writesOf($eventId));
    }

    public function testThePublicTransitionLeavesARoutedEventUntouched(): void
    {
        $routed = $this->event(WebhookEvent::STATUS_ROUTED);
        $before = $this->harness->row($routed);

        self::assertFalse($this->harness->transition->handled($routed));
        self::assertFalse($this->harness->transition->ignored($routed->toRfc4122(), 'x'));
        self::assertFalse($this->harness->transition->failed($routed, 'x'));
        self::assertSame($before, $this->harness->row($routed));
        self::assertSame(['insert'], $this->harness->store->writesOf($routed));
    }

    public function testThePublicTransitionLeavesAStartedEventUntouchedAndStillHandlesAReceivedOne(): void
    {
        $started = $this->event(WebhookEvent::STATUS_STARTED);
        $before = $this->harness->row($started);

        self::assertFalse($this->harness->transition->handled($started));
        self::assertFalse($this->harness->transition->ignored($started->toRfc4122(), 'x'));
        self::assertFalse($this->harness->transition->failed($started, 'x'));
        // Giving a start up touches only a routed event.
        self::assertFalse($this->harness->events->failStart($started, 'engine_error'));
        self::assertSame($before, $this->harness->row($started));
        self::assertSame(['insert'], $this->harness->store->writesOf($started));

        // The delivery handlers' path (mode handler) is unchanged.
        $received = $this->event(WebhookEvent::STATUS_RECEIVED);
        self::assertTrue($this->harness->transition->handled($received));
        self::assertSame(WebhookEvent::STATUS_HANDLED, $this->harness->row($received)['status']);
    }

    public function testGivingAStartUpFailsARoutedEventOnceWithTheCategory(): void
    {
        $routed = $this->event(WebhookEvent::STATUS_ROUTED);

        self::assertTrue($this->harness->events->failStart($routed, 'definition_not_deployed'));
        self::assertFalse($this->harness->events->failStart($routed, 'engine_error'));

        self::assertSame(WebhookEvent::STATUS_FAILED, $this->harness->row($routed)['status']);
        self::assertSame('definition_not_deployed', $this->harness->row($routed)['reason']);
        self::assertSame(['insert', 'update'], $this->harness->store->writesOf($routed));
    }

    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function rejectedArguments(): iterable
    {
        yield 'unknown status' => ['unknown', WebhookEvent::STATUS_RECEIVED, 'Unknown webhook event status "unknown".'];
        yield 'unknown origin' => [WebhookEvent::STATUS_FAILED, 'unknown', 'Unknown webhook event status "unknown".'];
        yield 'to received' => [WebhookEvent::STATUS_RECEIVED, WebhookEvent::STATUS_ROUTED, 'An event cannot move to the status "received".'];
        yield 'origin is the target' => [WebhookEvent::STATUS_ROUTED, WebhookEvent::STATUS_ROUTED, 'An event cannot move from the status "routed" to itself.'];
        foreach ([WebhookEvent::STATUS_IGNORED, WebhookEvent::STATUS_COMPLETED, WebhookEvent::STATUS_FAILED, WebhookEvent::STATUS_HANDLED] as $terminal) {
            $target = WebhookEvent::STATUS_FAILED === $terminal ? WebhookEvent::STATUS_HANDLED : WebhookEvent::STATUS_FAILED;
            yield 'from terminal '.$terminal => [$target, $terminal, \sprintf('An event cannot leave the terminal status "%s".', $terminal)];
        }
    }

    #[DataProvider('rejectedArguments')]
    public function testRejectedArgumentsWriteNothing(string $status, string $from, string $message): void
    {
        $eventId = $this->event('unknown' === $from ? WebhookEvent::STATUS_RECEIVED : $from);

        try {
            $this->harness->events->transition($eventId, $status, from: $from);
            self::fail('No exception for '.$status.' from '.$from);
        } catch (\InvalidArgumentException $exception) {
            self::assertSame($message, $exception->getMessage());
        }
        self::assertSame(['insert'], $this->harness->store->writesOf($eventId));
    }

    /** A stored event of the endpoint in $status. */
    private function event(string $status, ?string $reason = null): Uuid
    {
        $id = 'event-'.++$this->sequence;
        $eventId = $this->harness->events->insert($this->endpoint, new RemoteEvent('note', $id, []), ContextTestAdapter::SOURCE, '{}', $status, $reason);
        self::assertNotNull($eventId);

        return $eventId;
    }
}
