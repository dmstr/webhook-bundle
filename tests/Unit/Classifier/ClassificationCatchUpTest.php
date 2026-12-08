<?php

// file generated with AI assistance: Claude Code - 2026-12-08 10:00:35 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\Tests\Unit\Classifier;

use Dmstr\Webhook\Classifier\Agent\ClassifierAgentResult;
use Dmstr\Webhook\Classifier\ClassificationCatchUp;
use Dmstr\Webhook\Classifier\ClassificationOutcome;
use Dmstr\Webhook\Command\ProcessCatchUpCommand;
use Dmstr\Webhook\Entity\WebhookEvent;
use Dmstr\Webhook\Model\IgnoreReason;
use Dmstr\Webhook\Process\Start\ProcessStartCatchUp;
use Dmstr\Webhook\Tests\Support\ClassifierHarness;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Uid\Uuid;

/**
 * The catch-up of the classification inside the catch-up of the process
 * start, without kernel and database ({@see ClassifierHarness}; the intake
 * stamps `received_at` with the system time, so the catch-up runs on a
 * clock some minutes later): a `classifying` event whose dispatch failed is
 * dispatched again and then classified; an event with a live claim is not
 * selected; an event beyond the age limit expires (`classifier_expired`);
 * without a classifier only the expiry runs; a failed re-dispatch is
 * counted and left for the next run; the catch-up never calls the agent;
 * the command shows the counts.
 */
final class ClassificationCatchUpTest extends TestCase
{
    private ClassifierHarness $harness;

    protected function setUp(): void
    {
        $this->harness = new ClassifierHarness($this);
    }

    public function testAnEventWhoseDispatchFailedIsDispatchedAgainAndClassified(): void
    {
        $this->harness->intake->bus->failWith(new \RuntimeException('transport down'));
        $eventId = $this->harness->classifying('lost');
        $this->harness->intake->bus->failWith(null);
        self::assertSame([], $this->harness->intake->bus->classifyEventIds());
        $clock = self::minutesLater(10);

        $result = $this->harness->catchUp($clock)->run();

        self::assertSame(0, $this->harness->agent->calls(), 'the catch-up never calls the agent');
        self::assertSame(0, $result->selected, 'no routed event');
        self::assertTrue($result->classification->dispatching);
        self::assertSame(1, $result->classification->selected);
        self::assertSame(1, $result->classification->dispatched);
        self::assertSame(0, $result->classification->dispatchFailed);
        self::assertSame(0, $result->classification->expired);
        self::assertSame([$eventId], $this->harness->intake->bus->classifyEventIds());
        self::assertSame(WebhookEvent::STATUS_CLASSIFYING, $this->harness->row($eventId)['status']);
        $summary = $this->harness->records(ClassificationCatchUp::SUMMARY_MESSAGE);
        self::assertCount(1, $summary);
        self::assertSame(['selected' => 1, 'dispatched' => 1, 'dispatch_failed' => 0, 'expired' => 0, 'expire_failed' => 0, 'classifier_available' => true], $summary[0]->context);
        // The start part's own summary line is unchanged.
        self::assertCount(1, $this->harness->records(ProcessStartCatchUp::SUMMARY_MESSAGE));

        // The worker handles the re-dispatched message.
        $this->harness->agent->script(ClassifierAgentResult::chosen('bugs'));
        self::assertSame(ClassificationOutcome::Routed, $this->harness->classifier($clock)->classify($eventId));
        self::assertSame(1, $this->harness->agent->calls());
        self::assertSame(WebhookEvent::ROUTE_ORIGIN_CLASSIFIER, $this->harness->row($eventId)['route_origin']);

        // The next run starts it, if its start message got lost too.
        $next = $this->harness->catchUp($clock)->run();
        self::assertSame(1, $next->started);
        self::assertSame(0, $next->classification->selected);
        self::assertSame(WebhookEvent::STATUS_STARTED, $this->harness->row($eventId)['status']);
        self::assertSame(1, $this->harness->agent->calls());
    }

    public function testAnEventWithALiveClaimIsNotSelected(): void
    {
        $eventId = $this->harness->classifying('claimed');
        $clock = self::minutesLater(10);
        self::assertTrue($this->harness->intake->events->claimClassification(Uuid::fromString($eventId), $clock->now(), ClassifierHarness::LEASE));
        $before = \count($this->harness->intake->bus->classifyEventIds());

        $result = $this->harness->catchUp($clock)->run();

        self::assertSame(0, $result->classification->selected);
        self::assertCount($before, $this->harness->intake->bus->classifyEventIds());

        // Once the lease is over, the event is selected again.
        $clock->sleep(ClassifierHarness::LEASE + 1);
        self::assertSame(1, $this->harness->catchUp($clock)->run()->classification->dispatched);
    }

    public function testAYoungEventIsLeftToItsFirstMessage(): void
    {
        $this->harness->classifying('young');
        $before = \count($this->harness->intake->bus->classifyEventIds());

        $result = $this->harness->catchUp(self::minutesLater(1))->run();

        self::assertSame(0, $result->classification->selected);
        self::assertCount($before, $this->harness->intake->bus->classifyEventIds());
    }

    public function testAnEventBeyondTheAgeLimitExpires(): void
    {
        $eventId = $this->harness->classifying('old');
        $before = \count($this->harness->intake->bus->classifyEventIds());

        $result = $this->harness->catchUp(self::minutesLater(24 * 60 + 5))->run();

        self::assertSame(1, $result->classification->expired);
        self::assertSame(0, $result->classification->selected);
        $row = $this->harness->row($eventId);
        self::assertSame(WebhookEvent::STATUS_IGNORED, $row['status']);
        self::assertSame(IgnoreReason::ClassifierExpired->value, $row['reason']);
        self::assertCount($before, $this->harness->intake->bus->classifyEventIds());
        self::assertSame(0, $this->harness->agent->calls());
    }

    public function testWithoutAClassifierOnlyTheExpiryRuns(): void
    {
        $this->harness->intake->bus->failWith(new \RuntimeException('transport down'));
        $old = $this->harness->classifying('expiring');
        $this->harness->intake->bus->failWith(null);
        $clock = self::minutesLater(24 * 60 + 5);
        // Received a day later than the first one, so within the window.
        $young = $this->harness->classifying('waiting');
        $this->harness->intake->store->rows[$young]['received_at'] = $clock->now()->modify('-10 minutes');
        $before = \count($this->harness->intake->bus->classifyEventIds());

        $result = $this->harness->catchUp($clock, classifierAvailable: false)->run();

        self::assertFalse($result->classification->dispatching);
        self::assertSame(0, $result->classification->selected);
        self::assertSame(1, $result->classification->expired);
        self::assertSame(IgnoreReason::ClassifierExpired->value, $this->harness->row($old)['reason']);
        self::assertSame(WebhookEvent::STATUS_CLASSIFYING, $this->harness->row($young)['status']);
        self::assertCount($before, $this->harness->intake->bus->classifyEventIds());
    }

    public function testAFailedReDispatchIsCountedAndLeftForTheNextRun(): void
    {
        $eventId = $this->harness->classifying('down');
        $clock = self::minutesLater(10);
        $this->harness->intake->bus->failWith(new \RuntimeException('transport down: secret-dsn-marker'));

        $result = $this->harness->catchUp($clock)->run();

        self::assertSame(1, $result->classification->selected);
        self::assertSame(0, $result->classification->dispatched);
        self::assertSame(1, $result->classification->dispatchFailed);
        self::assertSame(WebhookEvent::STATUS_CLASSIFYING, $this->harness->row($eventId)['status']);
        $warnings = $this->harness->records(ClassificationCatchUp::NOT_DISPATCHED_MESSAGE);
        self::assertCount(1, $warnings);
        self::assertSame(['event_id' => $eventId, 'exception_class' => \RuntimeException::class], $warnings[0]->context);
        self::assertStringNotContainsString('secret-dsn-marker', $this->harness->logText());

        $this->harness->intake->bus->failWith(null);
        self::assertSame(1, $this->harness->catchUp($clock)->run()->classification->dispatched);
    }

    public function testTheCommandShowsTheCounts(): void
    {
        $this->harness->intake->bus->failWith(new \RuntimeException('transport down'));
        $this->harness->classifying('command');
        $this->harness->intake->bus->failWith(null);
        $clock = self::minutesLater(10);

        $tester = new CommandTester(new ProcessCatchUpCommand($this->harness->catchUp($clock)));
        self::assertSame(Command::SUCCESS, $tester->execute([]));
        $display = (string) preg_replace('/\s+/', ' ', $tester->getDisplay());

        self::assertStringContainsString('Routed events without process instance, received 300 to 86400 seconds ago:', $display);
        self::assertStringContainsString('Classifying events: 1 dispatched again to the classifier, 0 not dispatched (left for the next run), 0 expired.', $display);
        self::assertStringContainsString('No routed event without process instance to catch up.', $display);

        $without = new CommandTester(new ProcessCatchUpCommand($this->harness->catchUp(self::minutesLater(24 * 60 + 5), classifierAvailable: false)));
        self::assertSame(Command::SUCCESS, $without->execute([]));
        self::assertStringContainsString('Classifying events: none dispatched again (no classifier available), 0 not dispatched (left for the next run), 1 expired.', (string) preg_replace('/\s+/', ' ', $without->getDisplay()));

        // The dry run lists the start candidates only.
        $dry = new CommandTester(new ProcessCatchUpCommand($this->harness->catchUp($clock)));
        self::assertSame(Command::SUCCESS, $dry->execute(['--dry-run' => true]));
        self::assertStringNotContainsString('Classifying events', $dry->getDisplay());
    }

    public function testTheWindowAndTheLeaseAreChecked(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new ClassificationCatchUp($this->harness->intake->events, $this->harness->intake->bus, $this->harness->logger, leaseSeconds: 0);
    }

    private static function minutesLater(int $minutes): MockClock
    {
        return new MockClock(new \DateTimeImmutable(\sprintf('+%d minutes', $minutes)));
    }
}
