<?php

// file generated with AI assistance: Claude Code - 2026-12-07 12:00:00 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\Tests\Integration\Answer;

use Dmstr\Webhook\Entity\WebhookEvent;
use Dmstr\Webhook\Intake\EventStore;
use Dmstr\Webhook\Tests\Kernel\TestDatabase;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Types\Types;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Uid\Uuid;

/**
 * The conditional updates of the answer of a started event in
 * {@see EventStore} against the database (group `database`, CI only, on
 * PostgreSQL and MySQL): the claim with its lease and attempt counter (one
 * claim per lease, an expired lease is claimed again and counts, only a
 * started event without posted answer is claimed), the release of the own
 * claim only (the counter stays, the category goes to `error`), the record
 * of the answer only from `started` with the own claim, and the end of the
 * answer path only from `started`. Two claims are issued one after the
 * other in one process, as two workers would race: the conditional UPDATE
 * decides, not the caller.
 *
 * Endpoints carry the slug prefix {@see self::PREFIX} and are removed by SQL
 * with their events ({@see TestDatabase::removeEndpoints()}).
 */
#[Group('database')]
final class AnswerClaimDatabaseTest extends KernelTestCase
{
    private const string PREFIX = 'test-answer-claim-';
    private const string SECRET = 'answer-secret-0123456789abcdefghijklmnop';
    private const int LEASE = 600;
    private const string NOW = '2026-11-27 10:00:00 UTC';

    private EventStore $events;
    private string $endpointId;

    protected function setUp(): void
    {
        self::cleanUp();
        $kernel = self::bootKernel();
        $events = self::getContainer()->get(EventStore::class);
        self::assertInstanceOf(EventStore::class, $events);
        $this->events = $events;

        $create = new CommandTester(new Application($kernel)->find('webhook:endpoint:create'));
        $create->execute(['slug' => self::PREFIX.'endpoint', '--mode' => 'process', '--secret' => self::SECRET], ['interactive' => false]);
        self::assertSame(Command::SUCCESS, $create->getStatusCode(), $create->getDisplay());
        $this->endpointId = TestDatabase::endpointId($this->dbal(), self::PREFIX.'endpoint');
    }

    protected function tearDown(): void
    {
        self::cleanUp();
        parent::tearDown();
    }

    public function testANewEventHasNoAnswerClaimAndNoAttempt(): void
    {
        $row = $this->row($this->startedEvent());

        self::assertNull($row['answer_claimed_at']);
        self::assertSame(0, (int) $row['answer_attempts']);
    }

    public function testTwoClaimsYieldOne(): void
    {
        $event = $this->startedEvent();
        $now = new \DateTimeImmutable(self::NOW);

        self::assertSame(1, $this->events->claimAnswer($event, $now, self::LEASE), 'first claim');
        self::assertNull($this->events->claimAnswer($event, $now, self::LEASE), 'second claim in the same second');
        self::assertNull($this->events->claimAnswer($event, $now->modify('+1 second'), self::LEASE));
        self::assertNull($this->events->claimAnswer($event, $now->modify('+'.self::LEASE.' seconds'), self::LEASE), 'not older than the lease');

        $row = $this->row($event);
        self::assertSame(WebhookEvent::STATUS_STARTED, $row['status']);
        self::assertSame(1, (int) $row['answer_attempts'], 'a refused claim does not count');
        self::assertNotNull($row['answer_claimed_at']);
    }

    public function testAClaimAfterTheLeaseSucceedsAndCountsTwo(): void
    {
        $event = $this->startedEvent();
        $now = new \DateTimeImmutable(self::NOW);
        $later = $now->modify('+'.(self::LEASE + 1).' seconds');

        self::assertSame(1, $this->events->claimAnswer($event, $now, self::LEASE));
        self::assertSame(2, $this->events->claimAnswer($event, $later, self::LEASE), 'expired lease');
        self::assertNull($this->events->claimAnswer($event, $later, self::LEASE), 'the new claim holds');
        self::assertSame(2, (int) $this->row($event)['answer_attempts']);
    }

    public function testTheTimeZoneOfTheCallerDoesNotMatter(): void
    {
        $event = $this->startedEvent();
        $now = new \DateTimeImmutable(self::NOW);

        // The same instant in another zone.
        self::assertSame(1, $this->events->claimAnswer($event, $now->setTimezone(new \DateTimeZone('America/New_York')), self::LEASE));
        self::assertNull($this->events->claimAnswer($event, $now->setTimezone(new \DateTimeZone('Asia/Tokyo'))->modify('+'.(self::LEASE - 1).' seconds'), self::LEASE));
        self::assertTrue($this->events->releaseAnswer($event, $now->setTimezone(new \DateTimeZone('Asia/Tokyo'))));
    }

    public function testOnlyAStartedEventWithoutAnswerIsClaimed(): void
    {
        $now = new \DateTimeImmutable(self::NOW);

        $received = $this->event(WebhookEvent::STATUS_RECEIVED);
        $routed = $this->event(WebhookEvent::STATUS_ROUTED);
        $completed = $this->event(WebhookEvent::STATUS_COMPLETED);
        $answered = $this->startedEvent();
        $this->dbal()->update(WebhookEvent::TABLE, ['reply_reference' => 'note-1'], ['id' => $answered], ['id' => 'uuid']);

        foreach (['received' => $received, 'routed' => $routed, 'completed' => $completed, 'with reply reference' => $answered] as $name => $event) {
            self::assertNull($this->events->claimAnswer($event, $now, self::LEASE), $name);
            $row = $this->row($event);
            self::assertNull($row['answer_claimed_at'], $name);
            self::assertSame(0, (int) $row['answer_attempts'], $name);
        }

        self::assertNull($this->events->claimAnswer(Uuid::v7(), $now, self::LEASE), 'unknown event');
    }

    public function testAReleaseGivesUpOnlyTheOwnClaimAndKeepsTheCounter(): void
    {
        $event = $this->startedEvent();
        $first = new \DateTimeImmutable(self::NOW);
        $second = $first->modify('+'.(self::LEASE + 1).' seconds');

        self::assertSame(1, $this->events->claimAnswer($event, $first, self::LEASE));
        self::assertSame(2, $this->events->claimAnswer($event, $second, self::LEASE), 'a later attempt after the lease');
        // The first attempt fails late: its release must not free the second claim.
        self::assertFalse($this->events->releaseAnswer($event, $first, 'agent_error'));
        self::assertNull($this->row($event)['error']);
        self::assertNull($this->events->claimAnswer($event, $second->modify('+1 second'), self::LEASE));

        self::assertTrue($this->events->releaseAnswer($event, $second));
        $row = $this->row($event);
        self::assertNull($row['answer_claimed_at']);
        self::assertNull($row['error'], 'no category, no error');
        self::assertSame(2, (int) $row['answer_attempts'], 'the counter stays');
        self::assertSame(WebhookEvent::STATUS_STARTED, $row['status']);

        self::assertSame(3, $this->events->claimAnswer($event, $second, self::LEASE), 'claimed again at once');
    }

    public function testAReleaseWithACategoryWritesTheError(): void
    {
        $event = $this->startedEvent();
        $now = new \DateTimeImmutable(self::NOW);

        self::assertSame(1, $this->events->claimAnswer($event, $now, self::LEASE));
        self::assertTrue($this->events->releaseAnswer($event, $now, 'reply_error'));
        self::assertFalse($this->events->releaseAnswer($event, $now, 'agent_error'), 'released already');

        $row = $this->row($event);
        self::assertSame(WebhookEvent::STATUS_STARTED, $row['status']);
        self::assertSame('reply_error', $row['error']);
        self::assertNull($row['reason']);
        self::assertNull($row['answer_claimed_at']);
        self::assertSame(1, (int) $row['answer_attempts']);
    }

    public function testTheAnswerIsRecordedOnlyFromStartedWithTheOwnClaim(): void
    {
        $event = $this->startedEvent();
        $first = new \DateTimeImmutable(self::NOW);
        $second = $first->modify('+'.(self::LEASE + 1).' seconds');

        self::assertFalse($this->events->recordAnswer($event, $first, 'note-1'), 'no claim');
        self::assertSame(1, $this->events->claimAnswer($event, $first, self::LEASE));
        self::assertTrue($this->events->releaseAnswer($event, $first, 'reply_error'));
        self::assertSame(2, $this->events->claimAnswer($event, $second, self::LEASE));
        self::assertFalse($this->events->recordAnswer($event, $first, 'note-1'), 'a claim of another attempt');

        self::assertTrue($this->events->recordAnswer($event, $second, 'note-2'));
        self::assertFalse($this->events->recordAnswer($event, $second, 'note-3'), 'completed already');
        self::assertFalse($this->events->failAnswer($event, 'agent_error'));
        self::assertNull($this->events->claimAnswer($event, $second->modify('+'.(self::LEASE + 1).' seconds'), self::LEASE));

        $row = $this->row($event);
        self::assertSame(WebhookEvent::STATUS_COMPLETED, $row['status']);
        self::assertSame('note-2', $row['reply_reference']);
        self::assertNull($row['reason']);
        self::assertNull($row['error'], 'the error of the released attempt is cleared');
        self::assertNull($row['answer_claimed_at']);
        self::assertSame(2, (int) $row['answer_attempts']);

        $routed = $this->event(WebhookEvent::STATUS_ROUTED);
        $this->dbal()->update(WebhookEvent::TABLE, ['answer_claimed_at' => self::utc($first)], ['id' => $routed], ['id' => 'uuid', 'answer_claimed_at' => Types::DATETIMETZ_IMMUTABLE]);
        self::assertFalse($this->events->recordAnswer($routed, $first, 'note-4'), 'not started');
        self::assertSame(WebhookEvent::STATUS_ROUTED, $this->row($routed)['status']);
    }

    public function testGivingUpFailsAStartedEventWithTheCategory(): void
    {
        $event = $this->startedEvent();
        $now = new \DateTimeImmutable(self::NOW);
        self::assertSame(1, $this->events->claimAnswer($event, $now, self::LEASE));

        self::assertTrue($this->events->failAnswer($event, 'attempts_exhausted', 'note-error-1'));
        self::assertFalse($this->events->failAnswer($event, 'agent_error'));
        self::assertFalse($this->events->recordAnswer($event, $now, 'note-1'));

        $row = $this->row($event);
        self::assertSame(WebhookEvent::STATUS_FAILED, $row['status']);
        self::assertSame('attempts_exhausted', $row['reason']);
        self::assertSame('attempts_exhausted', $row['error']);
        self::assertSame('note-error-1', $row['reply_reference']);
        self::assertNull($row['answer_claimed_at']);
        self::assertSame(1, (int) $row['answer_attempts']);
    }

    public function testGivingUpNeedsNoClaimAndNoReference(): void
    {
        $event = $this->startedEvent();

        self::assertTrue($this->events->failAnswer($event, 'agent_error'));

        $row = $this->row($event);
        self::assertSame(WebhookEvent::STATUS_FAILED, $row['status']);
        self::assertSame('agent_error', $row['reason']);
        self::assertSame('agent_error', $row['error']);
        self::assertNull($row['reply_reference']);
        self::assertSame(0, (int) $row['answer_attempts']);

        foreach ([WebhookEvent::STATUS_RECEIVED, WebhookEvent::STATUS_ROUTED] as $status) {
            $other = $this->event($status);
            self::assertFalse($this->events->failAnswer($other, 'agent_error'), $status);
            self::assertSame($status, $this->row($other)['status']);
        }
    }

    public function testACategoryIsClippedToTheReasonLength(): void
    {
        $event = $this->startedEvent();

        self::assertTrue($this->events->failAnswer($event, str_repeat('c', WebhookEvent::MAX_REASON_LENGTH + 10)));

        $row = $this->row($event);
        self::assertSame(str_repeat('c', WebhookEvent::MAX_REASON_LENGTH), $row['reason']);
        self::assertSame(str_repeat('c', WebhookEvent::MAX_REASON_LENGTH), $row['error']);
    }

    public function testTheArgumentsAreChecked(): void
    {
        $event = $this->startedEvent();
        $now = new \DateTimeImmutable(self::NOW);
        $tooLong = str_repeat('r', WebhookEvent::MAX_REFERENCE_LENGTH + 1);

        foreach ([
            static fn (EventStore $events) => $events->claimAnswer($event, $now, 0),
            static fn (EventStore $events) => $events->releaseAnswer($event, $now, ''),
            static fn (EventStore $events) => $events->recordAnswer($event, $now, ''),
            static fn (EventStore $events) => $events->recordAnswer($event, $now, $tooLong),
            static fn (EventStore $events) => $events->failAnswer($event, ''),
            static fn (EventStore $events) => $events->failAnswer($event, 'agent_error', ''),
            static fn (EventStore $events) => $events->failAnswer($event, 'agent_error', $tooLong),
        ] as $index => $call) {
            try {
                $call($this->events);
                self::fail('No exception for call '.$index);
            } catch (\InvalidArgumentException) {
            }
        }

        $row = $this->row($event);
        self::assertSame(WebhookEvent::STATUS_STARTED, $row['status']);
        self::assertNull($row['answer_claimed_at']);
        self::assertSame(0, (int) $row['answer_attempts']);

        self::assertSame(1, $this->events->claimAnswer($event, $now, 1));
        self::assertTrue($this->events->recordAnswer($event, $now, str_repeat('r', WebhookEvent::MAX_REFERENCE_LENGTH)));
    }

    /** A new started event of the endpoint with a process instance, inserted through DBAL. */
    private function startedEvent(): Uuid
    {
        $id = $this->event(WebhookEvent::STATUS_STARTED);
        $this->dbal()->update(WebhookEvent::TABLE, ['process_instance_id' => 'instance-'.bin2hex(random_bytes(4))], ['id' => $id], ['id' => 'uuid']);

        return $id;
    }

    /** A new event of the endpoint in $status, inserted through DBAL. */
    private function event(string $status): Uuid
    {
        $id = Uuid::fromString(TestDatabase::insertEvent($this->dbal(), $this->endpointId, $status.'-'.bin2hex(random_bytes(4))));
        if (WebhookEvent::STATUS_RECEIVED !== $status) {
            $this->dbal()->update(WebhookEvent::TABLE, ['status' => $status], ['id' => $id], ['id' => 'uuid']);
        }

        return $id;
    }

    /**
     * @return array{status: string, reason: ?string, error: ?string, reply_reference: ?string, answer_claimed_at: mixed, answer_attempts: int|string}
     */
    private function row(Uuid $eventId): array
    {
        $row = $this->dbal()->fetchAssociative(
            'SELECT status, reason, error, reply_reference, answer_claimed_at, answer_attempts FROM webhook_event WHERE id = ?',
            [$eventId],
            ['uuid'],
        );
        self::assertIsArray($row);

        /** @var array{status: string, reason: ?string, error: ?string, reply_reference: ?string, answer_claimed_at: mixed, answer_attempts: int|string} $row */
        return $row;
    }

    private static function utc(\DateTimeImmutable $time): \DateTimeImmutable
    {
        return $time->setTimezone(new \DateTimeZone('UTC'));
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
