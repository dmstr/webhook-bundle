<?php

// file generated with AI assistance: Claude Code - 2026-12-08 09:32:22 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\Tests\Unit\Retention;

use Dmstr\Webhook\Retention\PruneWebhookEvents;
use Dmstr\Webhook\Retention\PruneWebhookEventsHandler;
use Dmstr\Webhook\Retention\WebhookEventPruner;
use Doctrine\DBAL\Cache\ArrayResult;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Query\QueryBuilder;
use Doctrine\DBAL\Result;
use Doctrine\DBAL\Types\Types;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Clock\MockClock;

/**
 * The parts of {@see WebhookEventPruner} that need no database: the cutoff
 * (the clock's now minus the retention, in PHP's default time zone, cut to
 * whole seconds), the default and the range of the retention, the dry run's
 * one COUNT with the cutoff bound as `datetimetz_immutable`, and the message
 * handler. The batches and the deletion run against the database in
 * `tests/Integration/Retention/WebhookEventPrunerDatabaseTest.php`.
 */
final class WebhookEventPrunerTest extends TestCase
{
    private const string NOW = '2026-11-27 10:00:00.654321 UTC';

    public function testTheCutoffIsTheClocksNowMinusTheRetentionInWholeSeconds(): void
    {
        $pruner = self::pruner($this->createStub(Connection::class));

        $cutoff = $pruner->cutoff(30);

        self::assertSame('2026-10-28T10:00:00.000000+00:00', $cutoff->format('Y-m-d\TH:i:s.uP'));
        self::assertSame('2026-08-29T10:00:00+00:00', $pruner->cutoff()->format(\DATE_ATOM), 'the default retention');
        self::assertSame('2026-11-26T10:00:00+00:00', $pruner->cutoff(1)->format(\DATE_ATOM));
    }

    public function testTheCutoffIsInPhpsDefaultTimeZoneAsTheIntakeWritesReceivedAt(): void
    {
        $zone = date_default_timezone_get();
        date_default_timezone_set('Europe/Berlin');
        try {
            $cutoff = self::pruner($this->createStub(Connection::class))->cutoff(30);
        } finally {
            date_default_timezone_set($zone);
        }

        self::assertSame('Europe/Berlin', $cutoff->getTimezone()->getName());
        // 10:00 UTC is 11:00 in Berlin (CET); 30 days earlier is still CET.
        self::assertSame('2026-10-28T11:00:00+01:00', $cutoff->format(\DATE_ATOM));
    }

    public function testWithoutAClockTheSystemTimeIsUsed(): void
    {
        $pruner = new WebhookEventPruner($this->createStub(Connection::class), new NullLogger());

        $expected = time() - 7 * 86400;
        self::assertEqualsWithDelta($expected, $pruner->cutoff(7)->getTimestamp(), 5);
        self::assertSame(WebhookEventPruner::DEFAULT_DAYS, $pruner->defaultDays());
    }

    public function testTheDefaultRetentionAndTheBatchSize(): void
    {
        self::assertSame(90, WebhookEventPruner::DEFAULT_DAYS);
        self::assertSame(36500, WebhookEventPruner::MAX_DAYS);
        self::assertSame(100, WebhookEventPruner::BATCH_SIZE);
        self::assertSame(14, self::pruner($this->createStub(Connection::class), 14)->defaultDays());
    }

    /**
     * @return iterable<string, array{int}>
     */
    public static function invalidRetentions(): iterable
    {
        yield 'zero' => [0];
        yield 'negative' => [-1];
        yield 'beyond the maximum' => [WebhookEventPruner::MAX_DAYS + 1];
    }

    #[DataProvider('invalidRetentions')]
    public function testARetentionOutOfRangeIsRejectedBeforeAnyQuery(int $days): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->expects(self::never())->method(self::anything());
        $pruner = self::pruner($connection);

        foreach ([static fn () => $pruner->prune($days), static fn () => $pruner->prune($days, true), static fn () => $pruner->cutoff($days)] as $call) {
            try {
                $call();
                self::fail('A retention of '.$days.' days was accepted.');
            } catch (\InvalidArgumentException $e) {
                self::assertSame('The retention must be 1 to 36500 days.', $e->getMessage());
            }
        }
    }

    #[DataProvider('invalidRetentions')]
    public function testAnInvalidDefaultRetentionIsRejected(int $days): void
    {
        $this->expectException(\InvalidArgumentException::class);

        self::pruner($this->createStub(Connection::class), $days);
    }

    public function testABatchSizeBelowOneIsRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new WebhookEventPruner($this->createStub(Connection::class), new NullLogger(), new MockClock(self::NOW), 90, 0);
    }

    public function testTheDryRunCountsWithTheCutoffAndDeletesNothing(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->expects(self::once())
            ->method('fetchOne')
            ->with(
                'SELECT COUNT(*) FROM webhook_event WHERE received_at < :before',
                self::callback(static fn (array $parameters): bool => $parameters['before'] instanceof \DateTimeImmutable
                    && '2026-10-28T10:00:00+00:00' === $parameters['before']->format(\DATE_ATOM)),
                ['before' => Types::DATETIMETZ_IMMUTABLE],
            )
            ->willReturn('42');
        $connection->expects(self::never())->method('executeStatement');
        $connection->expects(self::never())->method('createQueryBuilder');

        $result = self::pruner($connection)->prune(30, true);

        self::assertSame(30, $result->days);
        self::assertSame('2026-10-28T10:00:00+00:00', $result->before->format(\DATE_ATOM));
        self::assertSame(42, $result->deleted);
        self::assertTrue($result->dryRun);
    }

    public function testTheMessageHandlerUsesTheMessagesRetentionOrTheDefault(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->method('createQueryBuilder')->willReturnCallback(static fn () => new QueryBuilder($connection));
        $connection->method('getDatabasePlatform')->willReturn(new PostgreSQLPlatform());
        $connection->method('executeQuery')->willReturnCallback(static fn (): Result => new Result(new ArrayResult([]), $connection));
        $connection->expects(self::never())->method('executeStatement');
        $handler = new PruneWebhookEventsHandler(self::pruner($connection, 14));

        $explicit = $handler(new PruneWebhookEvents(3));
        $default = $handler(new PruneWebhookEvents());

        self::assertSame(3, $explicit->days);
        self::assertSame('2026-11-24T10:00:00+00:00', $explicit->before->format(\DATE_ATOM));
        self::assertSame(0, $explicit->deleted);
        self::assertFalse($explicit->dryRun);
        self::assertSame(14, $default->days);
        self::assertSame('2026-11-13T10:00:00+00:00', $default->before->format(\DATE_ATOM));
    }

    private static function pruner(Connection $connection, int $defaultDays = WebhookEventPruner::DEFAULT_DAYS): WebhookEventPruner
    {
        return new WebhookEventPruner($connection, new NullLogger(), new MockClock(self::NOW), $defaultDays);
    }
}
