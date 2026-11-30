<?php

// file generated with AI assistance: Claude Code - 2026-11-30 21:46:11 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\Tests\Unit\Command;

use Dmstr\Webhook\Command\EventListCommand;
use Dmstr\Webhook\Command\EventShowCommand;
use Dmstr\Webhook\Entity\WebhookEvent;
use Dmstr\Webhook\Tests\Support\InMemoryWebhookStore;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Uid\Uuid;

/**
 * Kernel- and database-free: `webhook:event:list` and `webhook:event:show`
 * against {@see InMemoryWebhookStore}. Newest first, the filters of the
 * API, the CloudEvents fields, and never the payload.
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
        foreach (['id', 'endpoint', 'source', 'type', 'time', 'status', 'reason', 'dedupeKey', 'route', 'processInstanceId', 'replyReference', 'error', 'receivedAt'] as $field) {
            self::assertStringContainsString($field, $display);
        }
        self::assertStringContainsString('shown ('.$endpoint->getId().')', $display);
        self::assertStringContainsString('2026-11-03T11:59:00+00:00', $display);
        self::assertStringContainsString('adapter error', $display);
        self::assertStringContainsString('delivery-1', $display);
        self::assertStringNotContainsString('payload', $display);
        self::assertStringNotContainsString('payload-must-not-be-shown', $display);
    }

    public function testShowOfAnUnknownEventFails(): void
    {
        $tester = $this->tester(EventShowCommand::class);

        self::assertSame(Command::FAILURE, $tester->execute(['id' => Uuid::v7()->toRfc4122()]));
        self::assertSame(Command::FAILURE, $tester->execute(['id' => 'not-a-uuid']));
        self::assertStringContainsString('not found', $tester->getDisplay());
    }

    private function event(\Dmstr\Webhook\Entity\WebhookEndpoint $endpoint, string $dedupeKey, string $receivedAt = '2026-11-01 00:00:00', ?\DateTimeImmutable $time = null): WebhookEvent
    {
        $event = new WebhookEvent($endpoint, $dedupeKey, self::PAYLOAD, '/webhook/'.$endpoint->getSlug(), 'webhook.passthrough', $time, new \DateTimeImmutable($receivedAt));
        $this->store->events[] = $event;

        return $event;
    }

    /**
     * @param class-string<EventListCommand|EventShowCommand> $class
     */
    private function tester(string $class): CommandTester
    {
        return new CommandTester(new $class($this->store->entityManager($this)));
    }
}
