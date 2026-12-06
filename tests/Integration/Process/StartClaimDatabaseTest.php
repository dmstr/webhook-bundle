<?php

// file generated with AI assistance: Claude Code - 2026-12-06 00:10:00 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\Tests\Integration\Process;

use Dmstr\Webhook\Entity\WebhookEvent;
use Dmstr\Webhook\Intake\EventStore;
use Dmstr\Webhook\Tests\Kernel\TestDatabase;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Uid\Uuid;

/**
 * The conditional updates of the process start in
 * {@see EventStore} against the database (group `database`, CI only, on
 * PostgreSQL and MySQL): the claim with its lease (one claim per lease, the
 * same second never claims twice, an expired lease is claimed again, the
 * time zone of the caller does not matter), the release of the own claim
 * only, and the record of the instance only from `routed` without
 * instance. Two claims are issued one after the other in one process, as
 * two workers would race: the conditional UPDATE decides, not the caller.
 *
 * Endpoints carry the slug prefix {@see self::PREFIX} and are removed by SQL
 * with their events ({@see TestDatabase::removeEndpoints()}).
 */
#[Group('database')]
final class StartClaimDatabaseTest extends KernelTestCase
{
    private const string PREFIX = 'test-start-claim-';
    private const string SECRET = 'claim-secret-0123456789abcdefghijklmnopq';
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

    public function testOneClaimPerLease(): void
    {
        $event = $this->routedEvent();
        $now = new \DateTimeImmutable(self::NOW);

        self::assertTrue($this->events->claimStart($event, $now, self::LEASE), 'first claim');
        self::assertFalse($this->events->claimStart($event, $now, self::LEASE), 'second claim in the same second');
        self::assertFalse($this->events->claimStart($event, $now->modify('+1 second'), self::LEASE));
        self::assertFalse($this->events->claimStart($event, $now->modify('+'.(self::LEASE - 1).' seconds'), self::LEASE));
        self::assertFalse($this->events->claimStart($event, $now->modify('+'.self::LEASE.' seconds'), self::LEASE), 'not older than the lease');
        self::assertTrue($this->events->claimStart($event, $now->modify('+'.(self::LEASE + 1).' seconds'), self::LEASE), 'expired lease');
        self::assertFalse($this->events->claimStart($event, $now->modify('+'.(self::LEASE + 1).' seconds'), self::LEASE), 'the new claim holds');
        self::assertSame(WebhookEvent::STATUS_ROUTED, $this->row($event)['status']);
    }

    public function testTheTimeZoneOfTheCallerDoesNotMatter(): void
    {
        $event = $this->routedEvent();
        $now = new \DateTimeImmutable(self::NOW);

        // The same instant in another zone.
        self::assertTrue($this->events->claimStart($event, $now->setTimezone(new \DateTimeZone('America/New_York')), self::LEASE));
        self::assertFalse($this->events->claimStart($event, $now->setTimezone(new \DateTimeZone('Asia/Tokyo'))->modify('+'.(self::LEASE - 1).' seconds'), self::LEASE));
        self::assertTrue($this->events->claimStart($event, $now->setTimezone(new \DateTimeZone('Asia/Tokyo'))->modify('+'.(self::LEASE + 1).' seconds'), self::LEASE));
    }

    public function testOnlyARoutedEventWithoutInstanceIsClaimed(): void
    {
        $now = new \DateTimeImmutable(self::NOW);
        $received = Uuid::fromString(TestDatabase::insertEvent($this->dbal(), $this->endpointId, 'received-'.bin2hex(random_bytes(4))));
        self::assertFalse($this->events->claimStart($received, $now, self::LEASE));

        $started = $this->routedEvent();
        self::assertTrue($this->events->recordStart($started, 'instance-1'));
        self::assertFalse($this->events->claimStart($started, $now, self::LEASE));

        self::assertFalse($this->events->claimStart(Uuid::v7(), $now, self::LEASE), 'unknown event');
    }

    public function testAReleaseGivesUpOnlyTheOwnClaim(): void
    {
        $event = $this->routedEvent();
        $first = new \DateTimeImmutable(self::NOW);
        $second = $first->modify('+'.(self::LEASE + 1).' seconds');

        self::assertTrue($this->events->claimStart($event, $first, self::LEASE));
        self::assertTrue($this->events->claimStart($event, $second, self::LEASE), 'a later attempt after the lease');
        // The first attempt fails late: its release must not free the second claim.
        self::assertFalse($this->events->releaseStart($event, $first));
        self::assertFalse($this->events->claimStart($event, $second->modify('+1 second'), self::LEASE));

        self::assertTrue($this->events->releaseStart($event, $second));
        self::assertNull($this->row($event)['start_claimed_at']);
        self::assertTrue($this->events->claimStart($event, $second, self::LEASE), 'claimed again at once');
    }

    public function testTheInstanceIsRecordedOnceAndOnlyFromRouted(): void
    {
        $event = $this->routedEvent();
        self::assertTrue($this->events->claimStart($event, new \DateTimeImmutable(self::NOW), self::LEASE));

        self::assertTrue($this->events->recordStart($event, 'instance-1'));
        self::assertFalse($this->events->recordStart($event, 'instance-2'));
        self::assertFalse($this->events->failStart($event, 'engine_error'));
        self::assertFalse($this->events->releaseStart($event, new \DateTimeImmutable(self::NOW)));

        $row = $this->row($event);
        self::assertSame(WebhookEvent::STATUS_STARTED, $row['status']);
        self::assertSame('instance-1', $row['process_instance_id']);
        self::assertNull($row['reason']);
        self::assertNotNull($row['start_claimed_at'], 'the claim stays as a trace');

        $received = Uuid::fromString(TestDatabase::insertEvent($this->dbal(), $this->endpointId, 'received-'.bin2hex(random_bytes(4))));
        self::assertFalse($this->events->recordStart($received, 'instance-3'));
        self::assertSame(WebhookEvent::STATUS_RECEIVED, $this->row($received)['status']);
    }

    public function testGivingUpFailsARoutedEventWithTheCategory(): void
    {
        $event = $this->routedEvent();

        self::assertTrue($this->events->failStart($event, 'definition_not_deployed'));
        self::assertFalse($this->events->failStart($event, 'engine_error'));
        self::assertFalse($this->events->recordStart($event, 'instance-1'));

        $row = $this->row($event);
        self::assertSame(WebhookEvent::STATUS_FAILED, $row['status']);
        self::assertSame('definition_not_deployed', $row['reason']);
        self::assertNull($row['process_instance_id']);
    }

    public function testTheArgumentsAreChecked(): void
    {
        $event = $this->routedEvent();

        foreach ([
            static fn (EventStore $events) => $events->claimStart($event, new \DateTimeImmutable(self::NOW), 0),
            static fn (EventStore $events) => $events->recordStart($event, ''),
            static fn (EventStore $events) => $events->recordStart($event, str_repeat('i', WebhookEvent::MAX_REFERENCE_LENGTH + 1)),
        ] as $index => $call) {
            try {
                $call($this->events);
                self::fail('No exception for call '.$index);
            } catch (\InvalidArgumentException) {
            }
        }
        self::assertSame(WebhookEvent::STATUS_ROUTED, $this->row($event)['status']);
        self::assertNull($this->row($event)['start_claimed_at']);
        self::assertTrue($this->events->recordStart($event, str_repeat('i', WebhookEvent::MAX_REFERENCE_LENGTH)));
    }

    /** A new event of the endpoint in the status `routed`, inserted through DBAL. */
    private function routedEvent(): Uuid
    {
        $id = TestDatabase::insertEvent($this->dbal(), $this->endpointId, 'routed-'.bin2hex(random_bytes(4)));
        $this->dbal()->update(WebhookEvent::TABLE, ['status' => WebhookEvent::STATUS_ROUTED], ['id' => Uuid::fromString($id)], ['id' => 'uuid']);

        return Uuid::fromString($id);
    }

    /**
     * @return array{status: string, reason: ?string, process_instance_id: ?string, start_claimed_at: mixed}
     */
    private function row(Uuid $eventId): array
    {
        $row = $this->dbal()->fetchAssociative(
            'SELECT status, reason, process_instance_id, start_claimed_at FROM webhook_event WHERE id = ?',
            [$eventId],
            ['uuid'],
        );
        self::assertIsArray($row);

        /** @var array{status: string, reason: ?string, process_instance_id: ?string, start_claimed_at: mixed} $row */
        return $row;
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
