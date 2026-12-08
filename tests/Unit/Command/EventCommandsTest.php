<?php

// file generated with AI assistance: Claude Code - 2026-11-30 21:46:11 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\Tests\Unit\Command;

use Dmstr\Webhook\Command\EventListCommand;
use Dmstr\Webhook\Command\EventPayloadCommand;
use Dmstr\Webhook\Command\EventPruneCommand;
use Dmstr\Webhook\Command\EventShowCommand;
use Dmstr\Webhook\Entity\WebhookEndpoint;
use Dmstr\Webhook\Entity\WebhookEvent;
use Dmstr\Webhook\Retention\PruneWebhookEvents;
use Dmstr\Webhook\Retention\WebhookEventPruner;
use Dmstr\Webhook\Tests\Support\InMemoryWebhookStore;
use Dmstr\Webhook\Tests\Support\RecordingMessageBus;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Uid\Uuid;

/**
 * Kernel- and database-free: `webhook:event:list` and `webhook:event:show`
 * against {@see InMemoryWebhookStore}. Newest first, the filters of the
 * API, the CloudEvents fields, the route origin, the filter attributes
 * (show only), and never the payload. `webhook:event:payload`
 * is the explicit opt-in that prints it, raw and alone. `webhook:event:prune`:
 * the validation of `--days`, `--async` (dispatches
 * {@see PruneWebhookEvents}, deletes nothing here) and the dry run's report
 * over a stubbed connection; the deletion itself runs against the database
 * in `tests/Integration/Retention/`.
 */
final class EventCommandsTest extends TestCase
{
    private const string PAYLOAD = '{"marker":"payload-must-not-be-shown"}';

    private InMemoryWebhookStore $store;

    protected function setUp(): void
    {
        $this->store = new InMemoryWebhookStore();
    }

    public function testListShowsTheEventsNewestFirstWithoutPayload(): void
    {
        $endpoint = $this->store->stored('events', 'event-secret-0123456789abcdefghijklmnop');
        $this->event($endpoint, 'older', '2026-11-01 10:00:00');
        $this->event($endpoint, 'newer', '2026-11-02 10:00:00');
        $tester = $this->tester(EventListCommand::class);

        self::assertSame(Command::SUCCESS, $tester->execute([]));

        $display = $tester->getDisplay();
        self::assertLessThan(strpos($display, 'older'), strpos($display, 'newer'));
        self::assertStringContainsString('webhook.passthrough', $display);
        self::assertStringContainsString('/webhook/events', $display);
        self::assertStringContainsString('2 row(s).', $display);
        self::assertStringNotContainsString('payload-must-not-be-shown', $display);
    }

    public function testListFilters(): void
    {
        $first = $this->store->stored('first', 'event-secret-0123456789abcdefghijklmnop');
        $second = $this->store->stored('second', 'event-secret-0123456789abcdefghijklmnop');
        $this->event($first, 'first-key');
        $this->event($second, 'second-key')->setStatus(WebhookEvent::STATUS_IGNORED, 'not routed');
        $tester = $this->tester(EventListCommand::class);

        self::assertSame(Command::SUCCESS, $tester->execute(['--endpoint' => 'first']));
        self::assertStringContainsString('first-key', $tester->getDisplay());
        self::assertStringNotContainsString('second-key', $tester->getDisplay());

        self::assertSame(Command::SUCCESS, $tester->execute(['--endpoint' => (string) $second->getId()]));
        self::assertStringContainsString('second-key', $tester->getDisplay());
        self::assertStringNotContainsString('first-key', $tester->getDisplay());

        self::assertSame(Command::SUCCESS, $tester->execute(['--status' => 'ignored']));
        self::assertStringContainsString('second-key', $tester->getDisplay());
        self::assertStringNotContainsString('first-key', $tester->getDisplay());

        self::assertSame(Command::SUCCESS, $tester->execute(['--dedupe-key' => 'first-key']));
        self::assertStringContainsString('1 row(s).', $tester->getDisplay());

        self::assertSame(Command::SUCCESS, $tester->execute(['--type' => 'gitlab.note']));
        self::assertStringContainsString('No webhook events found.', $tester->getDisplay());

        self::assertSame(Command::FAILURE, $tester->execute(['--status' => 'unknown']));
        self::assertSame(Command::FAILURE, $tester->execute(['--endpoint' => 'missing']));
        self::assertSame(Command::FAILURE, $tester->execute(['--limit' => 'x']));
    }

    public function testShowPrintsTheFieldsWithoutPayload(): void
    {
        $endpoint = $this->store->stored('shown', 'event-secret-0123456789abcdefghijklmnop');
        $event = $this->event($endpoint, 'delivery-1', '2026-11-03 12:00:00', new \DateTimeImmutable('2026-11-03 11:59:00+00:00'))
            ->setStatus(WebhookEvent::STATUS_FAILED, 'adapter error')
            ->setError('boom');
        $tester = $this->tester(EventShowCommand::class);

        self::assertSame(Command::SUCCESS, $tester->execute(['id' => (string) $event->getId()]));

        $display = $tester->getDisplay();
        foreach (['id', 'endpoint', 'source', 'type', 'time', 'status', 'reason', 'dedupeKey', 'route', 'routeOrigin', 'processInstanceId', 'replyReference', 'attributes', 'error', 'receivedAt'] as $field) {
            self::assertStringContainsString($field, $display);
        }
        self::assertStringContainsString('shown ('.$endpoint->getId().')', $display);
        self::assertStringContainsString('2026-11-03T11:59:00+00:00', $display);
        self::assertStringContainsString('adapter error', $display);
        self::assertStringContainsString('delivery-1', $display);
        self::assertStringNotContainsString('payload', $display);
        self::assertStringNotContainsString('payload-must-not-be-shown', $display);
    }

    /**
     * @return iterable<string, array{?string, ?string, string}>
     */
    public static function routeOrigins(): iterable
    {
        yield 'rule' => ['answer-mention', WebhookEvent::ROUTE_ORIGIN_RULE, 'rule'];
        yield 'classifier' => ['answer-mention', WebhookEvent::ROUTE_ORIGIN_CLASSIFIER, 'classifier'];
        yield 'no route' => [null, null, '-'];
    }

    #[DataProvider('routeOrigins')]
    public function testShowPrintsTheRouteOrigin(?string $route, ?string $origin, string $shown): void
    {
        $endpoint = $this->store->stored('origins', 'event-secret-0123456789abcdefghijklmnop');
        $event = $this->event($endpoint, 'delivery-origin')->setRoute($route);
        self::set($event, 'routeOrigin', $origin);
        $tester = $this->tester(EventShowCommand::class);

        self::assertSame(Command::SUCCESS, $tester->execute(['id' => (string) $event->getId()]));

        $display = $tester->getDisplay();
        self::assertMatchesRegularExpression('/^\s*route\s+'.preg_quote($route ?? '-', '/').'\s*$/m', $display);
        self::assertMatchesRegularExpression('/^\s*routeOrigin\s+'.preg_quote($shown, '/').'\s*$/m', $display);
    }

    public function testShowPrintsTheAttributesAsOneJsonLine(): void
    {
        $endpoint = $this->store->stored('attributes', 'event-secret-0123456789abcdefghijklmnop');
        $event = $this->event($endpoint, 'delivery-attributes');
        self::set($event, 'attributes', ['noteable_type' => 'MergeRequest', 'project_id' => 42, 'confidential' => false, 'path' => 'group/project']);
        $tester = $this->tester(EventShowCommand::class);

        self::assertSame(Command::SUCCESS, $tester->execute(['id' => (string) $event->getId()]));

        self::assertMatchesRegularExpression(
            '/^\s*attributes\s+'.preg_quote('{"noteable_type":"MergeRequest","project_id":42,"confidential":false,"path":"group/project"}', '/').'\s*$/m',
            $tester->getDisplay(),
        );
        self::assertStringNotContainsString('payload-must-not-be-shown', $tester->getDisplay());
    }

    public function testShowPrintsADashWithoutAttributesAndAnEmptyObjectForNone(): void
    {
        $endpoint = $this->store->stored('no-attributes', 'event-secret-0123456789abcdefghijklmnop');
        $without = $this->event($endpoint, 'delivery-without');
        $empty = $this->event($endpoint, 'delivery-empty');
        self::set($empty, 'attributes', []);
        $tester = $this->tester(EventShowCommand::class);

        self::assertSame(Command::SUCCESS, $tester->execute(['id' => (string) $without->getId()]));
        self::assertMatchesRegularExpression('/^\s*attributes\s+-\s*$/m', $tester->getDisplay());

        self::assertSame(Command::SUCCESS, $tester->execute(['id' => (string) $empty->getId()]));
        self::assertMatchesRegularExpression('/^\s*attributes\s+\{\}\s*$/m', $tester->getDisplay());
    }

    public function testListNeverShowsTheAttributes(): void
    {
        $endpoint = $this->store->stored('listed', 'event-secret-0123456789abcdefghijklmnop');
        $event = $this->event($endpoint, 'delivery-listed');
        self::set($event, 'attributes', ['marker' => 'attribute-must-not-be-listed']);
        $tester = $this->tester(EventListCommand::class);

        self::assertSame(Command::SUCCESS, $tester->execute([]));

        $display = $tester->getDisplay();
        self::assertStringContainsString('delivery-listed', $display);
        self::assertStringNotContainsString('attribute-must-not-be-listed', $display);
        self::assertStringNotContainsString('marker', $display);
        self::assertStringNotContainsString('payload-must-not-be-shown', $display);
    }

    public function testListFiltersByTheStatusClassifying(): void
    {
        $endpoint = $this->store->stored('classified', 'event-secret-0123456789abcdefghijklmnop');
        $this->event($endpoint, 'classifying-key')->setStatus(WebhookEvent::STATUS_CLASSIFYING);
        $this->event($endpoint, 'received-key');
        $tester = $this->tester(EventListCommand::class);

        self::assertSame(Command::SUCCESS, $tester->execute(['--status' => 'classifying']), $tester->getDisplay());

        $display = $tester->getDisplay();
        self::assertStringContainsString('classifying-key', $display);
        self::assertStringNotContainsString('received-key', $display);
        self::assertStringContainsString('1 row(s).', $display);
    }

    public function testShowOfAnUnknownEventFails(): void
    {
        $tester = $this->tester(EventShowCommand::class);

        self::assertSame(Command::FAILURE, $tester->execute(['id' => Uuid::v7()->toRfc4122()]));
        self::assertSame(Command::FAILURE, $tester->execute(['id' => 'not-a-uuid']));
        self::assertStringContainsString('not found', $tester->getDisplay());
    }

    public function testPayloadPrintsTheRawPayloadAlone(): void
    {
        $endpoint = $this->store->stored('payload', 'event-secret-0123456789abcdefghijklmnop');
        $event = $this->event($endpoint, 'delivery-1');
        $raw = new WebhookEvent($endpoint, 'delivery-2', "<info>not a tag</info>\nsecond line", '/webhook/payload', 'webhook.passthrough');
        $this->store->events[] = $raw;
        $tester = $this->tester(EventPayloadCommand::class);

        self::assertSame(Command::SUCCESS, $tester->execute(['id' => (string) $event->getId()]));
        self::assertSame(self::PAYLOAD.\PHP_EOL, $tester->getDisplay());

        // Unformatted: console tags in a payload are printed as they are.
        self::assertSame(Command::SUCCESS, $tester->execute(['id' => (string) $raw->getId()], ['decorated' => true]));
        self::assertSame("<info>not a tag</info>\nsecond line".\PHP_EOL, $tester->getDisplay());
    }

    public function testPayloadOfAnUnknownEventFailsWithoutPayload(): void
    {
        $this->event($this->store->stored('payload-unknown', 'event-secret-0123456789abcdefghijklmnop'), 'delivery-1');
        $tester = $this->tester(EventPayloadCommand::class);

        foreach ([Uuid::v7()->toRfc4122(), 'not-a-uuid'] as $id) {
            self::assertSame(Command::FAILURE, $tester->execute(['id' => $id], ['capture_stderr_separately' => true]));
            self::assertSame('', $tester->getDisplay());
            self::assertStringContainsString('not found', $tester->getErrorOutput());
            self::assertStringNotContainsString('payload-must-not-be-shown', $tester->getErrorOutput());
        }
    }

    /** @return iterable<string, array{string}> */
    public static function invalidDays(): iterable
    {
        yield 'zero' => ['0'];
        yield 'negative' => ['-1'];
        yield 'beyond the maximum' => [(string) (WebhookEventPruner::MAX_DAYS + 1)];
        yield 'not a number' => ['thirty'];
        yield 'a fraction' => ['1.5'];
        yield 'empty' => [''];
    }

    #[DataProvider('invalidDays')]
    public function testPruneRejectsInvalidDaysBeforeAnything(string $days): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->expects(self::never())->method(self::anything());
        $bus = new RecordingMessageBus();
        $tester = new CommandTester(new EventPruneCommand(self::pruner($connection), $bus));

        self::assertSame(Command::FAILURE, $tester->execute(['--days' => $days]));
        self::assertSame(Command::FAILURE, $tester->execute(['--days' => $days, '--async' => true]));
        self::assertStringContainsString('--days must be an integer from 1 to 36500.', $tester->getDisplay());
        self::assertSame(0, $bus->attempts);
    }

    public function testPruneAsyncDispatchesTheMessageAndDeletesNothingHere(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->expects(self::never())->method(self::anything());
        $bus = new RecordingMessageBus();
        $tester = new CommandTester(new EventPruneCommand(self::pruner($connection), $bus));

        self::assertSame(Command::SUCCESS, $tester->execute(['--async' => true, '--days' => '30']));
        self::assertStringContainsString('beyond 30 days', $tester->getDisplay());
        self::assertSame(Command::SUCCESS, $tester->execute(['--async' => true]));
        self::assertStringContainsString('beyond 90 days', $tester->getDisplay());

        self::assertEquals([new PruneWebhookEvents(30), new PruneWebhookEvents(null)], $bus->messages);

        // A dry run reports here; it cannot be dispatched.
        self::assertSame(Command::FAILURE, $tester->execute(['--async' => true, '--dry-run' => true]));
        self::assertStringContainsString('--async and --dry-run cannot be combined', $tester->getDisplay());
        self::assertCount(2, $bus->messages);
    }

    public function testPruneDryRunReportsTheCountAndTheCutoff(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->expects(self::once())->method('fetchOne')->willReturn('3');
        $connection->expects(self::never())->method('executeStatement');
        $bus = new RecordingMessageBus();
        $tester = new CommandTester(new EventPruneCommand(self::pruner($connection), $bus));

        self::assertSame(Command::SUCCESS, $tester->execute(['--dry-run' => true, '--days' => '30']));

        $display = $tester->getDisplay();
        self::assertStringContainsString('Dry run: 3 webhook event(s) received before 2026-10-28T10:00:00+00:00', $display);
        self::assertStringContainsString('(retention 30 days) would be deleted; nothing was deleted.', $display);
        self::assertSame(0, $bus->attempts);
    }

    private static function pruner(Connection $connection): WebhookEventPruner
    {
        return new WebhookEventPruner($connection, new NullLogger(), new MockClock('2026-11-27 10:00:00 UTC'));
    }

    private function event(WebhookEndpoint $endpoint, string $dedupeKey, string $receivedAt = '2026-11-01 00:00:00', ?\DateTimeImmutable $time = null): WebhookEvent
    {
        $event = new WebhookEvent($endpoint, $dedupeKey, self::PAYLOAD, '/webhook/'.$endpoint->getSlug(), 'webhook.passthrough', $time, new \DateTimeImmutable($receivedAt));
        $this->store->events[] = $event;

        return $event;
    }

    /** Sets a field the intake writes through DBAL (no setter on the entity). */
    private static function set(WebhookEvent $event, string $property, mixed $value): void
    {
        new \ReflectionProperty(WebhookEvent::class, $property)->setValue($event, $value);
    }

    /**
     * @param class-string<EventListCommand|EventShowCommand|EventPayloadCommand> $class
     */
    private function tester(string $class): CommandTester
    {
        return new CommandTester(new $class($this->store->entityManager($this)));
    }
}

// - revised 2026-12-08 (webhook:event:payload and webhook:event:prune)
// - revised 2026-12-08 (route origin, attributes, status classifying)
