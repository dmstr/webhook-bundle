<?php

// file generated with AI assistance: Claude Code - 2026-12-05 23:58:00 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\Tests\Unit\Intake;

use Dmstr\Webhook\Adapter\GitlabParser;
use Dmstr\Webhook\Command\WebhookDeliverCommand;
use Dmstr\Webhook\Entity\WebhookEndpoint;
use Dmstr\Webhook\Entity\WebhookEvent;
use Dmstr\Webhook\Intake\WebhookIntake;
use Dmstr\Webhook\Model\EndpointMode;
use Dmstr\Webhook\Process\Start\StartProcess;
use Dmstr\Webhook\Tests\Support\GitlabFixtures;
use Dmstr\Webhook\Tests\Support\IntakeHarness;
use Monolog\Level;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * The start message of the intake, without kernel and database
 * ({@see IntakeHarness} with its recording bus): exactly one
 * {@see StartProcess} with the event id for an event that became `routed`
 * in mode `process`; none for mode `handler`, an ignored event, a duplicate
 * and a resend with a new delivery UUID. A bus that throws does not fail the
 * delivery: 202, the event stays `routed`, one `warning` line without the
 * failure's message and without the payload.
 */
final class IntakeStartDispatchUnitTest extends TestCase
{
    private const string MARKER = 'dsn-secret-marker-5Hq8Zt';

    private IntakeHarness $harness;

    protected function setUp(): void
    {
        $this->harness = new IntakeHarness($this);
    }

    /** @return iterable<string, array{string}> */
    public static function mentions(): iterable
    {
        yield 'mention on a merge request' => ['note-merge-request-mention'];
        yield 'mention on an issue' => ['note-issue-mention'];
    }

    #[DataProvider('mentions')]
    public function testARoutedEventDispatchesOneStartMessageWithItsIdOnly(string $fixture): void
    {
        $this->gitlabEndpoint('start-routed', EndpointMode::Process);

        $outcome = $this->harness->deliver('start-routed', GitlabFixtures::headers($fixture), GitlabFixtures::body($fixture));

        self::assertSame(202, $outcome->statusCode());
        $eventId = $outcome->events[0]->eventId;
        self::assertNotNull($eventId);
        self::assertSame(WebhookEvent::STATUS_ROUTED, $this->harness->row($eventId)['status']);
        self::assertCount(1, $this->harness->bus->messages);
        $message = $this->harness->bus->messages[0];
        self::assertInstanceOf(StartProcess::class, $message);
        self::assertSame($eventId->toRfc4122(), $message->eventId);
        // The message carries the event id and nothing else.
        self::assertSame(['eventId' => $eventId->toRfc4122()], get_object_vars($message));
    }

    public function testTheConsoleTwinDispatchesTheSameStartMessage(): void
    {
        $endpoint = $this->gitlabEndpoint('start-console', EndpointMode::Process);
        $fixture = 'note-merge-request-mention';
        $file = tempnam(sys_get_temp_dir(), 'webhook');
        self::assertIsString($file);
        $headers = [];
        foreach (GitlabFixtures::headers($fixture) as $name => $value) {
            $headers[] = $name.': '.$value;
        }
        $command = new CommandTester(new WebhookDeliverCommand($this->harness->intake, $this->harness->handOff));

        try {
            file_put_contents($file, GitlabFixtures::body($fixture));
            self::assertSame(0, $command->execute(['slug' => 'start-console', 'file' => $file, '--header' => $headers]));
        } finally {
            unlink($file);
        }

        $rows = $this->harness->store->rowsOf($endpoint);
        self::assertCount(1, $rows);
        self::assertSame(WebhookEvent::STATUS_ROUTED, $rows[0]['status']);
        self::assertSame([(string) $rows[0]['id']], $this->harness->bus->startEventIds());
    }

    public function testModeHandlerDispatchesNothing(): void
    {
        $this->gitlabEndpoint('start-handler', EndpointMode::Handler);

        $outcome = $this->harness->deliver('start-handler', GitlabFixtures::headers('note-merge-request-mention'), GitlabFixtures::body('note-merge-request-mention'));

        self::assertSame(202, $outcome->statusCode());
        self::assertSame(0, $this->harness->bus->attempts);
    }

    public function testAnIgnoredEventDispatchesNothing(): void
    {
        $this->gitlabEndpoint('start-ignored', EndpointMode::Process, [GitlabFixtures::OTHER_ID]);

        $outcome = $this->harness->deliver('start-ignored', GitlabFixtures::headers('note-merge-request-mention'), GitlabFixtures::body('note-merge-request-mention'));

        self::assertSame(202, $outcome->statusCode());
        $eventId = $outcome->events[0]->eventId;
        self::assertNotNull($eventId);
        self::assertSame(WebhookEvent::STATUS_IGNORED, $this->harness->row($eventId)['status']);
        self::assertSame(0, $this->harness->bus->attempts);
    }

    public function testADuplicateAndAResendDispatchNoSecondMessage(): void
    {
        $this->gitlabEndpoint('start-duplicate', EndpointMode::Process);

        foreach (['note-merge-request-mention', 'note-merge-request-mention', 'note-merge-request-mention-resend'] as $fixture) {
            self::assertSame(202, $this->harness->deliver('start-duplicate', GitlabFixtures::headers($fixture), GitlabFixtures::body($fixture))->statusCode(), $fixture);
        }

        self::assertCount(1, $this->harness->bus->startEventIds());
        self::assertSame(1, $this->harness->bus->attempts);
    }

    public function testAFailedDispatchIsLoggedAndTheDeliveryIsAcceptedAllTheSame(): void
    {
        $this->gitlabEndpoint('start-bus-down', EndpointMode::Process);
        $this->harness->bus->failWith(new \RuntimeException('Transport down: '.self::MARKER));
        $fixture = 'note-merge-request-mention';

        $outcome = $this->harness->deliver('start-bus-down', GitlabFixtures::headers($fixture), GitlabFixtures::body($fixture));

        self::assertSame(202, $outcome->statusCode());
        self::assertSame('{"status":"accepted"}', $outcome->toResponse()->getContent());
        $eventId = $outcome->events[0]->eventId;
        self::assertNotNull($eventId);
        $row = $this->harness->row($eventId);
        self::assertSame(WebhookEvent::STATUS_ROUTED, $row['status']);
        self::assertNull($row['reason']);
        self::assertSame(1, $this->harness->bus->attempts);
        self::assertSame([], $this->harness->bus->messages);

        $warnings = array_values(array_filter(
            $this->harness->log->getRecords(),
            static fn ($record): bool => $record->level->isHigherThan(Level::Info),
        ));
        self::assertCount(1, $warnings);
        self::assertSame(Level::Warning, $warnings[0]->level);
        self::assertSame(WebhookIntake::START_NOT_QUEUED_MESSAGE, $warnings[0]->message);
        self::assertSame('start-bus-down', $warnings[0]->context['slug']);
        self::assertSame($eventId->toRfc4122(), $warnings[0]->context['event_id']);
        self::assertSame(\RuntimeException::class, $warnings[0]->context['exception_class']);

        $logged = '';
        foreach ($this->harness->log->getRecords() as $record) {
            $logged .= $record->message.json_encode($record->context, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE)."\n";
        }
        self::assertStringNotContainsString(self::MARKER, $logged);
        foreach (GitlabFixtures::texts(GitlabFixtures::payload($fixture)) as $text) {
            if (\strlen($text) >= 8) {
                self::assertStringNotContainsString($text, $logged);
            }
        }
    }

    public function testTheBusIsUsedAgainOnceItIsBack(): void
    {
        $this->gitlabEndpoint('start-bus-back', EndpointMode::Process);
        $this->harness->bus->failWith(new \RuntimeException('down'));
        $this->harness->deliver('start-bus-back', GitlabFixtures::headers('note-merge-request-mention'), GitlabFixtures::body('note-merge-request-mention'));
        $this->harness->bus->failWith(null);

        $outcome = $this->harness->deliver('start-bus-back', GitlabFixtures::headers('note-issue-mention'), GitlabFixtures::body('note-issue-mention'));

        $eventId = $outcome->events[0]->eventId;
        self::assertNotNull($eventId);
        self::assertSame([$eventId->toRfc4122()], $this->harness->bus->startEventIds());
    }

    /**
     * A GitLab endpoint as in the fixture matrix: the bot as own identity,
     * the author of the fixtures on the allowlist (unless $allowed says
     * otherwise), one catch-all route.
     *
     * @param list<string> $allowed
     */
    private function gitlabEndpoint(string $slug, EndpointMode $mode, array $allowed = [GitlabFixtures::ANN_ID]): WebhookEndpoint
    {
        $endpoint = $this->harness->endpoint($slug, GitlabParser::SOURCE, GitlabFixtures::TOKEN, $mode, [
            'actorId' => GitlabFixtures::BOT_ID,
            'actorHandle' => GitlabFixtures::BOT_HANDLE,
            'allowedActorIds' => $allowed,
        ]);
        $this->harness->store->route($endpoint, 'all');

        return $endpoint;
    }
}
