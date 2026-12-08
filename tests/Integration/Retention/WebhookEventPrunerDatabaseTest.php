<?php

// file generated with AI assistance: Claude Code - 2026-12-08 09:32:22 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\Tests\Integration\Retention;

use Dmstr\Webhook\Entity\WebhookEvent;
use Dmstr\Webhook\Retention\PruneWebhookEvents;
use Dmstr\Webhook\Retention\WebhookEventPruneResult;
use Dmstr\Webhook\Retention\WebhookEventPruner;
use Dmstr\Webhook\Tests\Kernel\TestDatabase;
use Dmstr\Webhook\Tests\Kernel\TestKernel;
use Dmstr\Webhook\Tests\Unit\Answer\Handler\RecordingLogger;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Types\Types;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;
use Symfony\Component\Uid\Uuid;

/**
 * {@see WebhookEventPruner} against the database (group `database`, CI only,
 * on PostgreSQL and MySQL): back-dated events, the cutoff with its exact
 * boundary, every status, the dry run, the batches, a second run, the
 * message handler and the console twin.
 *
 * The pruner deletes over the whole table, and all database tests share one
 * database. Each test therefore runs its own pruner with a clock far in the
 * past ({@see self::NOW}): every event another test leaves behind was
 * received at the real time, long after any cutoff here, so the counts are
 * exactly this test's events. The message handler and the command use the
 * container's pruner with the frozen clock of the test kernel
 * ({@see TestKernel::FROZEN_NOW}) and a retention that reaches back to
 * {@see self::NOW} as well.
 *
 * `received_at` is written as the intake writes it: in PHP's default time
 * zone (UTC in `phpunit.dist.xml`), bound as `datetimetz_immutable`.
 *
 * Endpoints carry the slug prefix {@see self::PREFIX} and are removed with
 * their events ({@see TestDatabase::removeEndpoints()}).
 */
#[Group('database')]
final class WebhookEventPrunerDatabaseTest extends KernelTestCase
{
    private const string PREFIX = 'test-webhook-prune-';
    private const string NOW = '2001-06-15 12:00:00 UTC';
    private const int DAYS = 30;
    /** The cutoff of {@see self::DAYS} days before {@see self::NOW}. */
    private const string CUTOFF = '2001-05-16 12:00:00 UTC';

    protected function setUp(): void
    {
        self::cleanUp();
        self::bootKernel();
    }

    protected function tearDown(): void
    {
        self::cleanUp();
        parent::tearDown();
    }

    public function testOnlyEventsReceivedBeforeTheCutoffAreDeleted(): void
    {
        $endpoint = $this->endpoint('cutoff');
        $older = $this->event($endpoint, 'older', self::at(self::CUTOFF, '-1 day'));
        $justBefore = $this->event($endpoint, 'just-before', self::at(self::CUTOFF, '-1 second'));
        $boundary = $this->event($endpoint, 'boundary', self::at(self::CUTOFF));
        $justAfter = $this->event($endpoint, 'just-after', self::at(self::CUTOFF, '+1 second'));
        $younger = $this->event($endpoint, 'younger', self::at(self::NOW, '-1 day'));

        $result = $this->pruner()->prune(self::DAYS);

        self::assertSame(self::DAYS, $result->days);
        self::assertSame(new \DateTimeImmutable(self::CUTOFF)->getTimestamp(), $result->before->getTimestamp());
        self::assertSame(2, $result->deleted);
        self::assertFalse($result->dryRun);
        self::assertSame([$boundary, $justAfter, $younger], $this->remaining([$older, $justBefore, $boundary, $justAfter, $younger]));
    }

    public function testEventsOfEveryStatusAndEndpointBeyondTheRetentionAreDeleted(): void
    {
        $endpoints = [$this->endpoint('status-a'), $this->endpoint('status-b')];
        $old = [];
        $young = [];
        foreach (WebhookEvent::STATUSES as $index => $status) {
            $endpoint = $endpoints[$index % 2];
            $old[] = $this->event($endpoint, 'old-'.$status, self::at(self::CUTOFF, '-1 hour'), $status);
            $young[] = $this->event($endpoint, 'young-'.$status, self::at(self::NOW), $status);
        }

        $result = $this->pruner()->prune(self::DAYS);

        self::assertSame(\count(WebhookEvent::STATUSES), $result->deleted);
        self::assertSame($young, $this->remaining([...$old, ...$young]));
    }

    public function testTheDryRunDeletesNothingAndCountsWhatTheRunDeletes(): void
    {
        $endpoint = $this->endpoint('dry-run');
        $ids = [];
        for ($i = 0; $i < 4; ++$i) {
            $ids[] = $this->event($endpoint, 'old-'.$i, self::at(self::CUTOFF, '-'.($i + 1).' days'));
        }
        $ids[] = $this->event($endpoint, 'young', self::at(self::NOW));
        $logger = new RecordingLogger();
        $pruner = $this->pruner(logger: $logger);

        $dryRun = $pruner->prune(self::DAYS, true);

        self::assertTrue($dryRun->dryRun);
        self::assertSame(4, $dryRun->deleted);
        self::assertSame($ids, $this->remaining($ids), 'the dry run deleted nothing');

        $run = $pruner->prune(self::DAYS);

        self::assertFalse($run->dryRun);
        self::assertSame($dryRun->deleted, $run->deleted);
        self::assertEquals($dryRun->before, $run->before);
        self::assertSame([$ids[4]], $this->remaining($ids));

        // A second run (and its dry run) finds nothing more.
        self::assertSame(0, $pruner->prune(self::DAYS, true)->deleted);
        self::assertSame(0, $pruner->prune(self::DAYS)->deleted);
        self::assertSame([$ids[4]], $this->remaining($ids));

        // Counts only in the log, never a payload.
        self::assertSame(
            [WebhookEventPruner::DRY_RUN_MESSAGE, WebhookEventPruner::PRUNED_MESSAGE, WebhookEventPruner::DRY_RUN_MESSAGE, WebhookEventPruner::PRUNED_MESSAGE],
            array_column($logger->records, 'message'),
        );
        self::assertSame(['days' => self::DAYS, 'deleted' => 4, 'batches' => 1, 'dry_run' => false], $logger->records[1]['context']);
        self::assertStringNotContainsString('payload-of-', $logger->dump());
    }

    public function testTheDeletionRunsInBatches(): void
    {
        $endpoint = $this->endpoint('batches');
        $old = [];
        for ($i = 0; $i < 10; ++$i) {
            // 1, 1, 1, 2, 2, 2, 3, 3, 3 and 4 days before the cutoff, all
            // strictly before it (an event at the cutoff stays). Some share a
            // second: oldest first, the batches 1+2, 1+2, 1+2 and 1 are cut by
            // id within it.
            $old[] = $this->event($endpoint, 'old-'.$i, self::at(self::CUTOFF, '-'.(intdiv($i, 3) + 1).' days'));
        }
        $young = [$this->event($endpoint, 'young-1', self::at(self::NOW)), $this->event($endpoint, 'young-2', self::at(self::CUTOFF))];
        $logger = new RecordingLogger();

        $result = $this->pruner(batchSize: 3, logger: $logger)->prune(self::DAYS);

        self::assertSame(10, $result->deleted);
        self::assertSame($young, $this->remaining([...$old, ...$young]));
        // 3 + 3 + 3 + 1: the short fourth batch ends the run.
        self::assertSame(4, $logger->records[0]['context']['batches']);

        // A multiple of the batch size: three full batches, then an empty
        // selection ends the run.
        $more = [];
        for ($i = 0; $i < 9; ++$i) {
            $more[] = $this->event($endpoint, 'more-'.$i, self::at(self::CUTOFF, '-1 minute'));
        }

        $second = $this->pruner(batchSize: 3, logger: $logger)->prune(self::DAYS);

        self::assertSame(9, $second->deleted);
        self::assertSame(3, $logger->records[1]['context']['batches']);
        self::assertSame($young, $this->remaining([...$more, ...$young]));
    }

    public function testTheMessageIsHandledByTheContainersPruner(): void
    {
        $endpoint = $this->endpoint('message');
        $old = $this->event($endpoint, 'old', self::at(self::CUTOFF));
        $young = $this->event($endpoint, 'young', self::at(self::NOW));
        // From the frozen clock of the kernel back to just after $old.
        $days = self::daysFromFrozenNowTo(self::CUTOFF) - 1;

        $bus = self::getContainer()->get('messenger.default_bus');
        self::assertInstanceOf(MessageBusInterface::class, $bus);
        // The bundle routes the message nowhere and the test kernel neither,
        // so the bus handles it at once.
        $envelope = $bus->dispatch(new PruneWebhookEvents($days));

        $handled = $envelope->last(HandledStamp::class);
        self::assertInstanceOf(HandledStamp::class, $handled);
        $result = $handled->getResult();
        self::assertInstanceOf(WebhookEventPruneResult::class, $result);
        self::assertSame($days, $result->days);
        self::assertSame(1, $result->deleted);
        self::assertSame([$young], $this->remaining([$old, $young]));
    }

    public function testTheConsoleTwinPrunesAndDryRuns(): void
    {
        $endpoint = $this->endpoint('command');
        $old = $this->event($endpoint, 'old', self::at(self::CUTOFF));
        $young = $this->event($endpoint, 'young', self::at(self::NOW));
        $days = (string) (self::daysFromFrozenNowTo(self::CUTOFF) - 1);
        $command = new CommandTester(new Application(self::$kernel ?? self::bootKernel())->find('webhook:event:prune'));

        self::assertSame(Command::SUCCESS, $command->execute(['--days' => $days, '--dry-run' => true]));
        self::assertStringContainsString('Dry run: 1 webhook event(s)', $command->getDisplay());
        self::assertSame([$old, $young], $this->remaining([$old, $young]));

        self::assertSame(Command::SUCCESS, $command->execute(['--days' => $days]));
        self::assertStringContainsString('Deleted 1 webhook event(s)', $command->getDisplay());
        self::assertStringNotContainsString('payload-of-', $command->getDisplay());
        self::assertSame([$young], $this->remaining([$old, $young]));
    }

    private function pruner(int $batchSize = WebhookEventPruner::BATCH_SIZE, ?RecordingLogger $logger = null): WebhookEventPruner
    {
        return new WebhookEventPruner($this->dbal(), $logger ?? new RecordingLogger(), new MockClock(self::NOW), WebhookEventPruner::DEFAULT_DAYS, $batchSize);
    }

    /** Whole days from the kernel's frozen clock back to $time (rounded down). */
    private static function daysFromFrozenNowTo(string $time): int
    {
        return intdiv(TestKernel::frozenNow() - new \DateTimeImmutable($time)->getTimestamp(), 86400);
    }

    /** An endpoint created through the console twin; its id (RFC 4122). */
    private function endpoint(string $slug): string
    {
        $create = new CommandTester(new Application(self::$kernel ?? self::bootKernel())->find('webhook:endpoint:create'));
        $create->execute([
            'slug' => self::PREFIX.$slug,
            '--mode' => 'handler',
            '--secret' => 'prune-secret-0123456789abcdefghijklmnopq',
        ], ['interactive' => false]);
        self::assertSame(Command::SUCCESS, $create->getStatusCode(), $create->getDisplay());

        return TestDatabase::endpointId($this->dbal(), self::PREFIX.$slug);
    }

    /** $time (a {@see self::NOW}-like constant) moved by $modifier, e.g. `-1 second`. */
    private static function at(string $time, string $modifier = '+0 seconds'): \DateTimeImmutable
    {
        return new \DateTimeImmutable($time)->modify($modifier);
    }

    /**
     * One event of the endpoint received at $receivedAt (written in PHP's
     * default time zone, as the intake writes it), with $status; its id
     * (RFC 4122).
     */
    private function event(string $endpointId, string $dedupeKey, \DateTimeImmutable $receivedAt, string $status = WebhookEvent::STATUS_RECEIVED): string
    {
        $id = TestDatabase::insertEvent($this->dbal(), $endpointId, $dedupeKey, '{"marker":"payload-of-'.$dedupeKey.'"}');
        $this->dbal()->update(
            WebhookEvent::TABLE,
            [
                'status' => $status,
                'received_at' => $receivedAt->setTimezone(new \DateTimeZone(date_default_timezone_get())),
            ],
            ['id' => Uuid::fromString($id)],
            ['id' => 'uuid', 'received_at' => Types::DATETIMETZ_IMMUTABLE],
        );

        return $id;
    }

    /**
     * The ids of $ids that still exist, in the order of $ids.
     *
     * @param list<string> $ids
     *
     * @return list<string>
     */
    private function remaining(array $ids): array
    {
        $existing = [];
        foreach ($ids as $id) {
            if (false !== $this->dbal()->fetchOne('SELECT 1 FROM '.WebhookEvent::TABLE.' WHERE id = ?', [Uuid::fromString($id)], ['uuid'])) {
                $existing[] = $id;
            }
        }

        return $existing;
    }

    private function dbal(): Connection
    {
        $kernel = self::$kernel;
        self::assertNotNull($kernel);

        return TestDatabase::connection($kernel);
    }

    private static function cleanUp(): void
    {
        static::ensureKernelShutdown();
        $kernel = static::bootKernel();
        TestDatabase::migrate($kernel);
        TestDatabase::removeEndpoints(TestDatabase::connection($kernel), self::PREFIX);
        static::ensureKernelShutdown();
    }
}
// - revised 2026-12-08 (old events of the batch test strictly before the cutoff)
