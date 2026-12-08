<?php

// file generated with AI assistance: Claude Code - 2026-12-08 09:35:07 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\Tests\Integration\Intake;

use Dmstr\Webhook\Entity\WebhookEndpoint;
use Dmstr\Webhook\Entity\WebhookEvent;
use Dmstr\Webhook\Intake\EventStore;
use Dmstr\Webhook\Model\IgnoreReason;
use Dmstr\Webhook\Tests\Kernel\TestDatabase;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\RemoteEvent\RemoteEvent;
use Symfony\Component\Uid\Uuid;

/**
 * The classifier fallback in {@see EventStore} against the database (group
 * `database`, CI only, on PostgreSQL and MySQL): the filter attributes of
 * the insert (JSON), the route origin `rule` of a rule-routed transition,
 * the step `received` → `classifying`, the classification claim with its
 * lease (a second claimant in the same second gets nothing, an expired
 * lease is claimed again, the time zone of the caller does not matter), the
 * release of the own claim only, the conditional ends `classifying` →
 * `routed` (origin `classifier`, then started like a rule-routed event) and
 * `classifying` → `ignored`, the latter also only without a live claim
 * (the failure listener's end), nothing from another status, and the two
 * catch-up selections. Two claims are issued one after the other in one
 * process, as two workers would race: the conditional UPDATE decides.
 *
 * The catch-up selections read the whole table, so the assertions look only
 * at the events of this test's endpoint. Endpoints carry the slug prefix
 * {@see self::PREFIX} and are removed by SQL with their events
 * ({@see TestDatabase::removeEndpoints()}).
 */
#[Group('database')]
final class ClassificationDatabaseTest extends KernelTestCase
{
    private const string PREFIX = 'test-classification-';
    private const string SECRET = 'classify-secret-0123456789abcdefghijklmn';
    private const int LEASE = 600;
    private const int MIN_AGE = 300;
    private const int MAX_AGE = 86400;
    private const string NOW = '2026-11-27 10:00:00 UTC';
    private const string ROUTE = '0193a1b2-0000-7000-8000-000000000001';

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

    public function testTheInsertStoresTheAttributesAsJsonAndTheEndpointHasTheDefaultClassifierRateLimit(): void
    {
        /** @var EntityManagerInterface $entityManager */
        $entityManager = self::getContainer()->get('doctrine.orm.entity_manager');
        $endpoint = $entityManager->find(WebhookEndpoint::class, Uuid::fromString($this->endpointId));
        self::assertInstanceOf(WebhookEndpoint::class, $endpoint);
        self::assertSame(20, $endpoint->getClassifierRateLimit());

        // Keys in the order MySQL keeps them in a JSON column (by length, then by name).
        $attributes = ['count' => 3, 'draft' => false, 'label' => 'bug'];
        $with = $this->events->insert($endpoint, new RemoteEvent('note', 'with-'.bin2hex(random_bytes(4)), []), '/webhook/x', '{}', attributes: $attributes);
        $without = $this->events->insert($endpoint, new RemoteEvent('note', 'without-'.bin2hex(random_bytes(4)), []), '/webhook/x', '{}');
        self::assertNotNull($with);
        self::assertNotNull($without);

        self::assertSame($attributes, $this->dbal()->convertToPHPValue($this->row($with)['attributes'], Types::JSON));
        self::assertNull($this->row($without)['attributes']);
        self::assertNull($this->row($with)['route_origin']);

        $entityManager->clear();
        $event = $entityManager->find(WebhookEvent::class, $with);
        self::assertInstanceOf(WebhookEvent::class, $event);
        self::assertSame($attributes, $event->getAttributes());
        self::assertNull($event->getRouteOrigin());
        self::assertNull($event->getClassifyClaimedAt());
    }

    public function testARuleRoutedEventRecordsTheOriginRule(): void
    {
        $routed = $this->event();
        $ignored = $this->event();

        self::assertTrue($this->events->transition($routed, WebhookEvent::STATUS_ROUTED, null, self::ROUTE));
        self::assertTrue($this->events->transition($ignored, WebhookEvent::STATUS_IGNORED, IgnoreReason::NoRoute->value));

        self::assertSame(WebhookEvent::ROUTE_ORIGIN_RULE, $this->row($routed)['route_origin']);
        self::assertSame(self::ROUTE, $this->row($routed)['route']);
        self::assertNull($this->row($ignored)['route_origin']);
        self::assertSame('no_route', $this->row($ignored)['reason']);
    }

    public function testOnlyAReceivedEventBecomesClassifyingOnce(): void
    {
        $event = $this->event();

        self::assertTrue($this->events->markClassifying($event));
        self::assertFalse($this->events->markClassifying($event));
        self::assertSame(WebhookEvent::STATUS_CLASSIFYING, $this->row($event)['status']);

        $routed = $this->event(WebhookEvent::STATUS_ROUTED);
        self::assertFalse($this->events->markClassifying($routed));
        self::assertSame(WebhookEvent::STATUS_ROUTED, $this->row($routed)['status']);
        self::assertFalse($this->events->markClassifying(Uuid::v7()), 'unknown event');
    }

    public function testOneClaimPerLeaseAndASecondClaimantGetsNone(): void
    {
        $event = $this->event(WebhookEvent::STATUS_CLASSIFYING);
        $now = new \DateTimeImmutable(self::NOW);

        self::assertTrue($this->events->claimClassification($event, $now, self::LEASE), 'first claim');
        self::assertFalse($this->events->claimClassification($event, $now, self::LEASE), 'a second claimant in the same second');
        self::assertFalse($this->events->claimClassification($event, $now->modify('+1 second'), self::LEASE));
        self::assertFalse($this->events->claimClassification($event, $now->modify('+'.self::LEASE.' seconds'), self::LEASE), 'not older than the lease');
        self::assertTrue($this->events->claimClassification($event, $now->modify('+'.(self::LEASE + 1).' seconds'), self::LEASE), 'expired lease');
        self::assertFalse($this->events->claimClassification($event, $now->modify('+'.(self::LEASE + 1).' seconds'), self::LEASE), 'the new claim holds');
        self::assertSame(WebhookEvent::STATUS_CLASSIFYING, $this->row($event)['status']);
        self::assertNotNull($this->row($event)['classify_claimed_at']);
    }

    public function testTheTimeZoneOfTheCallerDoesNotMatter(): void
    {
        $event = $this->event(WebhookEvent::STATUS_CLASSIFYING);
        $now = new \DateTimeImmutable(self::NOW);

        self::assertTrue($this->events->claimClassification($event, $now->setTimezone(new \DateTimeZone('America/New_York')), self::LEASE));
        self::assertFalse($this->events->claimClassification($event, $now->setTimezone(new \DateTimeZone('Asia/Tokyo'))->modify('+'.(self::LEASE - 1).' seconds'), self::LEASE));
        self::assertTrue($this->events->claimClassification($event, $now->setTimezone(new \DateTimeZone('Asia/Tokyo'))->modify('+'.(self::LEASE + 1).' seconds'), self::LEASE));
    }

    public function testOnlyAClassifyingEventIsClaimed(): void
    {
        $now = new \DateTimeImmutable(self::NOW);
        foreach ([WebhookEvent::STATUS_RECEIVED, WebhookEvent::STATUS_ROUTED, WebhookEvent::STATUS_IGNORED] as $status) {
            $event = $this->event($status);
            self::assertFalse($this->events->claimClassification($event, $now, self::LEASE), $status);
            self::assertNull($this->row($event)['classify_claimed_at'], $status);
        }
        self::assertFalse($this->events->claimClassification(Uuid::v7(), $now, self::LEASE), 'unknown event');
    }

    public function testAReleaseGivesUpOnlyTheOwnClaim(): void
    {
        $event = $this->event(WebhookEvent::STATUS_CLASSIFYING);
        $first = new \DateTimeImmutable(self::NOW);
        $second = $first->modify('+'.(self::LEASE + 1).' seconds');

        self::assertTrue($this->events->claimClassification($event, $first, self::LEASE));
        self::assertTrue($this->events->claimClassification($event, $second, self::LEASE), 'a later attempt after the lease');
        self::assertFalse($this->events->releaseClassification($event, $first), 'the first attempt fails late');
        self::assertFalse($this->events->claimClassification($event, $second->modify('+1 second'), self::LEASE));

        self::assertTrue($this->events->releaseClassification($event, $second));
        self::assertNull($this->row($event)['classify_claimed_at']);
        self::assertTrue($this->events->claimClassification($event, $second, self::LEASE), 'claimed again at once');
    }

    public function testAClassifiedRouteIsStartedLikeARuleRoutedEvent(): void
    {
        $event = $this->event(WebhookEvent::STATUS_CLASSIFYING);
        $now = new \DateTimeImmutable(self::NOW);
        self::assertTrue($this->events->claimClassification($event, $now, self::LEASE));

        self::assertFalse($this->events->routeClassified($event, self::ROUTE, $now->modify('+1 second')), 'not the own claim');
        self::assertTrue($this->events->routeClassified($event, self::ROUTE, $now));
        self::assertFalse($this->events->routeClassified($event, self::ROUTE, $now), 'only once');
        self::assertFalse($this->events->ignoreClassified($event, IgnoreReason::ClassifierExpired), 'no longer classifying');

        $row = $this->row($event);
        self::assertSame(WebhookEvent::STATUS_ROUTED, $row['status']);
        self::assertSame(self::ROUTE, $row['route']);
        self::assertSame(WebhookEvent::ROUTE_ORIGIN_CLASSIFIER, $row['route_origin']);
        self::assertNull($row['reason']);
        self::assertNull($row['process_instance_id']);
        self::assertNull($row['start_claimed_at']);

        self::assertTrue($this->events->claimStart($event, $now, self::LEASE));
        self::assertTrue($this->events->recordStart($event, 'instance-1'));
        self::assertSame(WebhookEvent::STATUS_STARTED, $this->row($event)['status']);
        self::assertSame(WebhookEvent::ROUTE_ORIGIN_CLASSIFIER, $this->row($event)['route_origin']);
    }

    public function testAnUnclaimedIgnoreLeavesAnEventWithALiveClaimUntouched(): void
    {
        $now = new \DateTimeImmutable(self::NOW);
        $unclaimed = $this->event(WebhookEvent::STATUS_CLASSIFYING);
        $live = $this->event(WebhookEvent::STATUS_CLASSIFYING);
        $atLease = $this->event(WebhookEvent::STATUS_CLASSIFYING);
        $expired = $this->event(WebhookEvent::STATUS_CLASSIFYING);
        $routed = $this->event(WebhookEvent::STATUS_ROUTED);
        self::assertTrue($this->events->claimClassification($live, $now->modify('-10 seconds'), self::LEASE));
        self::assertTrue($this->events->claimClassification($atLease, $now->modify('-'.self::LEASE.' seconds'), self::LEASE));
        self::assertTrue($this->events->claimClassification($expired, $now->modify('-'.(self::LEASE + 1).' seconds'), self::LEASE));

        // Every match changes the status, so it counts on MySQL as on PostgreSQL.
        self::assertTrue($this->events->ignoreUnclaimedClassification($unclaimed, IgnoreReason::ClassifierFailed, $now, self::LEASE), 'no claim');
        self::assertFalse($this->events->ignoreUnclaimedClassification($live, IgnoreReason::ClassifierFailed, $now, self::LEASE), 'a live claim');
        self::assertFalse($this->events->ignoreUnclaimedClassification($atLease, IgnoreReason::ClassifierFailed, $now->setTimezone(new \DateTimeZone('Asia/Tokyo')), self::LEASE), 'a claim exactly one lease old');
        self::assertTrue($this->events->ignoreUnclaimedClassification($expired, IgnoreReason::ClassifierFailed, $now->setTimezone(new \DateTimeZone('America/New_York')), self::LEASE), 'an expired claim');
        self::assertFalse($this->events->ignoreUnclaimedClassification($unclaimed, IgnoreReason::ClassifierFailed, $now, self::LEASE), 'only once');
        self::assertFalse($this->events->ignoreUnclaimedClassification($routed, IgnoreReason::ClassifierFailed, $now, self::LEASE), 'another status');

        foreach ([$unclaimed, $expired] as $eventId) {
            $row = $this->row($eventId);
            self::assertSame(WebhookEvent::STATUS_IGNORED, $row['status']);
            self::assertSame('classifier_failed', $row['reason']);
        }
        foreach ([$live, $atLease] as $eventId) {
            $row = $this->row($eventId);
            self::assertSame(WebhookEvent::STATUS_CLASSIFYING, $row['status']);
            self::assertNull($row['reason']);
            self::assertNotNull($row['classify_claimed_at']);
        }
        self::assertSame(WebhookEvent::STATUS_ROUTED, $this->row($routed)['status']);
        self::assertNull($this->row($routed)['reason']);

        // The attempt that holds the claim still ends the event.
        self::assertTrue($this->events->ignoreClassified($live, IgnoreReason::ClassifierNoRoute, $now->modify('-10 seconds')));
        self::assertSame('classifier_no_route', $this->row($live)['reason']);
    }

    public function testAClassificationIgnoresWithItsReasonOnceAndNothingFromAnotherStatus(): void
    {
        $event = $this->event(WebhookEvent::STATUS_CLASSIFYING);
        $now = new \DateTimeImmutable(self::NOW);
        self::assertTrue($this->events->claimClassification($event, $now, self::LEASE));

        self::assertTrue($this->events->ignoreClassified($event, IgnoreReason::ClassifierInvalidAnswer, $now));
        self::assertFalse($this->events->ignoreClassified($event, IgnoreReason::ClassifierFailed));
        self::assertFalse($this->events->routeClassified($event, self::ROUTE));
        $row = $this->row($event);
        self::assertSame(WebhookEvent::STATUS_IGNORED, $row['status']);
        self::assertSame('classifier_invalid_answer', $row['reason']);
        self::assertNull($row['route']);
        self::assertNull($row['route_origin']);

        foreach ([WebhookEvent::STATUS_RECEIVED, WebhookEvent::STATUS_ROUTED, WebhookEvent::STATUS_STARTED, WebhookEvent::STATUS_HANDLED] as $status) {
            $other = $this->event($status);
            self::assertFalse($this->events->routeClassified($other, self::ROUTE), $status);
            self::assertFalse($this->events->ignoreClassified($other, IgnoreReason::ClassifierNoRoute), $status);
            self::assertFalse($this->events->releaseClassification($other, $now), $status);
            $row = $this->row($other);
            self::assertSame($status, $row['status']);
            self::assertNull($row['reason'], $status);
            self::assertNull($row['route_origin'], $status);
        }
    }

    public function testTheCatchUpSelectsClassifyingEventsInTheWindowWithoutLiveClaim(): void
    {
        $now = new \DateTimeImmutable(self::NOW);
        $old = $this->event(WebhookEvent::STATUS_CLASSIFYING, self::MAX_AGE - 10);
        $inWindow = $this->event(WebhookEvent::STATUS_CLASSIFYING, self::MIN_AGE + 10);
        $atMinimum = $this->event(WebhookEvent::STATUS_CLASSIFYING, self::MIN_AGE);
        $atLimit = $this->event(WebhookEvent::STATUS_CLASSIFYING, self::MAX_AGE);
        $tooYoung = $this->event(WebhookEvent::STATUS_CLASSIFYING, self::MIN_AGE - 1);
        $tooOld = $this->event(WebhookEvent::STATUS_CLASSIFYING, self::MAX_AGE + 1);
        $held = $this->event(WebhookEvent::STATUS_CLASSIFYING, self::MIN_AGE + 20);
        $expiredClaim = $this->event(WebhookEvent::STATUS_CLASSIFYING, self::MIN_AGE + 30);
        $this->event(WebhookEvent::STATUS_ROUTED, self::MIN_AGE + 40);
        $this->event(WebhookEvent::STATUS_RECEIVED, self::MIN_AGE + 50);
        self::assertTrue($this->events->claimClassification($held, $now->modify('-10 seconds'), self::LEASE));
        self::assertTrue($this->events->claimClassification($expiredClaim, $now->modify('-'.(self::LEASE + 1).' seconds'), self::LEASE));

        $candidates = $this->own($this->events->classifyCatchUpCandidates($now, self::MIN_AGE, self::MAX_AGE, self::LEASE, 1000));

        self::assertSame(self::ids([$atLimit, $old, $expiredClaim, $inWindow, $atMinimum]), $candidates, 'oldest first');
        self::assertNotContains($tooYoung->toRfc4122(), $candidates);
        self::assertNotContains($tooOld->toRfc4122(), $candidates);
        self::assertNotContains($held->toRfc4122(), $candidates);
        self::assertCount(1, $this->events->classifyCatchUpCandidates($now, self::MIN_AGE, self::MAX_AGE, self::LEASE, 1), 'the limit');
    }

    public function testTheExpiredSelectionTakesTheClassifyingEventsBeyondTheWindow(): void
    {
        $now = new \DateTimeImmutable(self::NOW);
        $older = $this->event(WebhookEvent::STATUS_CLASSIFYING, self::MAX_AGE + 100);
        $tooOld = $this->event(WebhookEvent::STATUS_CLASSIFYING, self::MAX_AGE + 1);
        $atLimit = $this->event(WebhookEvent::STATUS_CLASSIFYING, self::MAX_AGE);
        $held = $this->event(WebhookEvent::STATUS_CLASSIFYING, self::MAX_AGE + 50);
        $this->event(WebhookEvent::STATUS_ROUTED, self::MAX_AGE + 10);
        self::assertTrue($this->events->claimClassification($held, $now, self::LEASE));

        $expired = $this->events->expiredClassifications($now, self::MAX_AGE, self::LEASE, 1000);
        self::assertSame(self::ids([$older, $tooOld]), $this->own($expired));
        self::assertNotContains($atLimit->toRfc4122(), self::ids($expired), 'still in the window');
        self::assertCount(1, $this->events->expiredClassifications($now, self::MAX_AGE, self::LEASE, 1), 'the limit');

        foreach ([$older, $tooOld] as $eventId) {
            self::assertTrue($this->events->ignoreClassified($eventId, IgnoreReason::ClassifierExpired));
            self::assertSame('classifier_expired', $this->row($eventId)['reason']);
        }
        self::assertSame([], $this->own($this->events->expiredClassifications($now, self::MAX_AGE, self::LEASE, 1000)));
    }

    public function testAClassifierRoutedEventIsACandidateOfTheStartCatchUpOnly(): void
    {
        $now = new \DateTimeImmutable(self::NOW);
        $event = $this->event(WebhookEvent::STATUS_CLASSIFYING, self::MIN_AGE + 10);
        self::assertTrue($this->events->routeClassified($event, self::ROUTE));

        self::assertSame(self::ids([$event]), $this->own($this->events->startCatchUpCandidates($now, self::MIN_AGE, self::MAX_AGE, self::LEASE, 1000)));
        self::assertSame([], $this->own($this->events->classifyCatchUpCandidates($now, self::MIN_AGE, self::MAX_AGE, self::LEASE, 1000)));
    }

    /**
     * A new event of the endpoint in $status, inserted through DBAL; with
     * $age, received $age seconds before {@see self::NOW} (in PHP's default
     * time zone, as the intake writes it).
     */
    private function event(string $status = WebhookEvent::STATUS_RECEIVED, ?int $age = null): Uuid
    {
        $id = Uuid::fromString(TestDatabase::insertEvent($this->dbal(), $this->endpointId, 'event-'.bin2hex(random_bytes(4))));
        $data = ['status' => $status];
        $types = ['id' => 'uuid'];
        if (null !== $age) {
            $data['received_at'] = new \DateTimeImmutable(self::NOW)
                ->setTimezone(new \DateTimeZone(date_default_timezone_get()))
                ->modify(\sprintf('-%d seconds', $age));
            $types['received_at'] = Types::DATETIMETZ_IMMUTABLE;
        }
        $this->dbal()->update(WebhookEvent::TABLE, $data, ['id' => $id], $types);

        return $id;
    }

    /**
     * @return array<string, mixed>
     */
    private function row(Uuid $eventId): array
    {
        $row = $this->dbal()->fetchAssociative(
            'SELECT status, reason, route, route_origin, attributes, classify_claimed_at, process_instance_id, start_claimed_at FROM webhook_event WHERE id = ?',
            [$eventId],
            ['uuid'],
        );
        self::assertIsArray($row);

        return $row;
    }

    /**
     * The ids of this test's endpoint among $ids, in their order.
     *
     * @param list<Uuid> $ids
     *
     * @return list<string>
     */
    private function own(array $ids): array
    {
        $own = array_map(
            fn ($id): string => TestDatabase::uuid($this->dbal(), $id),
            $this->dbal()->fetchFirstColumn('SELECT id FROM webhook_event WHERE endpoint_id = ?', [$this->endpointId], ['uuid']),
        );

        return array_values(array_intersect(self::ids($ids), $own));
    }

    /**
     * @param list<Uuid> $ids
     *
     * @return list<string>
     */
    private static function ids(array $ids): array
    {
        return array_map(static fn (Uuid $id): string => $id->toRfc4122(), $ids);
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

// - revised 2026-12-08 (end of a classification only without a live claim)
