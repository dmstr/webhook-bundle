<?php

// file generated with AI assistance: Claude Code - 2026-12-08 09:35:07 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\Tests\Unit\Intake;

use Dmstr\Webhook\Entity\WebhookEndpoint;
use Dmstr\Webhook\Entity\WebhookEvent;
use Dmstr\Webhook\Model\EndpointMode;
use Dmstr\Webhook\Model\IgnoreReason;
use Dmstr\Webhook\Tests\Kernel\ContextTestAdapter;
use Dmstr\Webhook\Tests\Support\IntakeHarness;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\RemoteEvent\RemoteEvent;
use Symfony\Component\Uid\Uuid;

/**
 * The classifier fallback in {@see \Dmstr\Webhook\Intake\EventStore}
 * without kernel and database ({@see IntakeHarness} over the in-memory rows
 * of {@see \Dmstr\Webhook\Tests\Support\InMemoryWebhookStore}): the filter
 * attributes of the insert, the route origin of a transition, the step
 * `received` → `classifying`, the claim with its lease and a second
 * claimant, the release of the own claim only, the conditional ends
 * `classifying` → `routed` (origin `classifier`) and `classifying` →
 * `ignored`, both from the wrong status, the end `classifying` → `ignored`
 * only without a live claim, and the two catch-up selections.
 * The same against the database:
 * {@see \Dmstr\Webhook\Tests\Integration\Intake\ClassificationDatabaseTest}.
 */
final class EventStoreClassificationTest extends TestCase
{
    private const int LEASE = 600;
    private const int MIN_AGE = 300;
    private const int MAX_AGE = 86400;
    private const string NOW = '2026-11-27 10:00:00 UTC';
    private const string ROUTE = '0193a1b2-0000-7000-8000-000000000001';

    private IntakeHarness $harness;
    private WebhookEndpoint $endpoint;
    private int $sequence = 0;

    protected function setUp(): void
    {
        $this->harness = new IntakeHarness($this);
        $this->endpoint = $this->harness->endpoint('classifier-store', mode: EndpointMode::Process);
    }

    public function testTheInsertStoresTheAttributesOnceAndNoneByDefault(): void
    {
        $with = $this->harness->events->insert($this->endpoint, new RemoteEvent('note', 'with', []), ContextTestAdapter::SOURCE, '{}', attributes: ['count' => 3, 'draft' => false, 'label' => 'bug']);
        $without = $this->event(WebhookEvent::STATUS_RECEIVED);
        self::assertNotNull($with);

        self::assertSame(['count' => 3, 'draft' => false, 'label' => 'bug'], $this->harness->row($with)['attributes']);
        self::assertNull($this->harness->row($without)['attributes']);
        self::assertNull($this->harness->row($with)['route_origin'] ?? null, 'no origin without a route');

        // A later step never writes the attributes.
        self::assertTrue($this->harness->events->markClassifying($with));
        self::assertTrue($this->harness->events->routeClassified($with, self::ROUTE));
        self::assertSame(['count' => 3, 'draft' => false, 'label' => 'bug'], $this->harness->row($with)['attributes']);
    }

    public function testARouteOfATransitionRecordsItsOriginRuleByDefault(): void
    {
        $rule = $this->event(WebhookEvent::STATUS_RECEIVED);
        $ignored = $this->event(WebhookEvent::STATUS_RECEIVED);

        self::assertTrue($this->harness->events->transition($rule, WebhookEvent::STATUS_ROUTED, null, self::ROUTE));
        self::assertSame(WebhookEvent::ROUTE_ORIGIN_RULE, $this->harness->row($rule)['route_origin']);

        // Without a route the origin is not written.
        self::assertTrue($this->harness->events->transition($ignored, WebhookEvent::STATUS_IGNORED, IgnoreReason::NoRoute->value));
        self::assertArrayNotHasKey('route_origin', $this->harness->row($ignored));
        self::assertSame(IgnoreReason::NoRoute->value, $this->harness->row($ignored)['reason']);

        $classifier = $this->event(WebhookEvent::STATUS_CLASSIFYING);
        self::assertTrue($this->harness->events->transition($classifier, WebhookEvent::STATUS_ROUTED, null, self::ROUTE, WebhookEvent::STATUS_CLASSIFYING, WebhookEvent::ROUTE_ORIGIN_CLASSIFIER));
        self::assertSame(WebhookEvent::ROUTE_ORIGIN_CLASSIFIER, $this->harness->row($classifier)['route_origin']);
    }

    public function testAnUnknownRouteOriginIsRejectedAndWritesNothing(): void
    {
        $eventId = $this->event(WebhookEvent::STATUS_RECEIVED);

        try {
            $this->harness->events->transition($eventId, WebhookEvent::STATUS_ROUTED, null, self::ROUTE, routeOrigin: 'manual');
            self::fail('No exception for an unknown route origin');
        } catch (\InvalidArgumentException $exception) {
            self::assertSame('Unknown route origin "manual".', $exception->getMessage());
        }
        self::assertSame(['insert'], $this->harness->store->writesOf($eventId));
    }

    public function testOnlyAReceivedEventBecomesClassifying(): void
    {
        $received = $this->event(WebhookEvent::STATUS_RECEIVED);

        self::assertTrue($this->harness->events->markClassifying($received));
        self::assertSame(WebhookEvent::STATUS_CLASSIFYING, $this->harness->row($received)['status']);
        self::assertNull($this->harness->row($received)['reason']);
        self::assertFalse($this->harness->events->markClassifying($received), 'only once');

        foreach ([WebhookEvent::STATUS_IGNORED, WebhookEvent::STATUS_ROUTED, WebhookEvent::STATUS_STARTED, WebhookEvent::STATUS_HANDLED] as $status) {
            $other = $this->event($status);
            self::assertFalse($this->harness->events->markClassifying($other), $status);
            self::assertSame($status, $this->harness->row($other)['status']);
        }
        self::assertFalse($this->harness->events->markClassifying(Uuid::v7()), 'unknown event');
    }

    public function testThePublicTransitionLeavesAClassifyingEventUntouched(): void
    {
        $classifying = $this->event(WebhookEvent::STATUS_CLASSIFYING);
        $before = $this->harness->row($classifying);

        self::assertFalse($this->harness->transition->handled($classifying));
        self::assertFalse($this->harness->transition->ignored($classifying, 'x'));
        self::assertFalse($this->harness->transition->failed($classifying, 'x'));
        self::assertSame($before, $this->harness->row($classifying));
    }

    public function testOneClaimPerLeaseAndASecondClaimantGetsNone(): void
    {
        $event = $this->event(WebhookEvent::STATUS_CLASSIFYING);
        $now = new \DateTimeImmutable(self::NOW);

        self::assertTrue($this->harness->events->claimClassification($event, $now, self::LEASE), 'first claim');
        self::assertFalse($this->harness->events->claimClassification($event, $now, self::LEASE), 'a second claimant in the same second');
        self::assertFalse($this->harness->events->claimClassification($event, $now->modify('+'.self::LEASE.' seconds'), self::LEASE), 'not older than the lease');
        self::assertTrue($this->harness->events->claimClassification($event, $now->modify('+'.(self::LEASE + 1).' seconds'), self::LEASE), 'expired lease');
        self::assertFalse($this->harness->events->claimClassification($event, $now->modify('+'.(self::LEASE + 1).' seconds'), self::LEASE), 'the new claim holds');

        $row = $this->harness->row($event);
        self::assertSame(WebhookEvent::STATUS_CLASSIFYING, $row['status']);
        self::assertSame($now->modify('+'.(self::LEASE + 1).' seconds')->getTimestamp(), $row['classify_claimed_at']->getTimestamp());
        self::assertSame('UTC', $row['classify_claimed_at']->getTimezone()->getName());
    }

    public function testTheTimeZoneOfTheCallerDoesNotMatter(): void
    {
        $event = $this->event(WebhookEvent::STATUS_CLASSIFYING);
        $now = new \DateTimeImmutable(self::NOW);

        self::assertTrue($this->harness->events->claimClassification($event, $now->setTimezone(new \DateTimeZone('America/New_York')), self::LEASE));
        self::assertFalse($this->harness->events->claimClassification($event, $now->setTimezone(new \DateTimeZone('Asia/Tokyo'))->modify('+'.(self::LEASE - 1).' seconds'), self::LEASE));
        self::assertTrue($this->harness->events->claimClassification($event, $now->setTimezone(new \DateTimeZone('Asia/Tokyo'))->modify('+'.(self::LEASE + 1).' seconds'), self::LEASE));
    }

    public function testOnlyAClassifyingEventIsClaimed(): void
    {
        $now = new \DateTimeImmutable(self::NOW);
        foreach ([WebhookEvent::STATUS_RECEIVED, WebhookEvent::STATUS_ROUTED, WebhookEvent::STATUS_IGNORED] as $status) {
            $other = $this->event($status);
            self::assertFalse($this->harness->events->claimClassification($other, $now, self::LEASE), $status);
            self::assertSame(['insert'], $this->harness->store->writesOf($other), $status);
        }
        self::assertFalse($this->harness->events->claimClassification(Uuid::v7(), $now, self::LEASE), 'unknown event');
    }

    public function testAReleaseGivesUpOnlyTheOwnClaim(): void
    {
        $event = $this->event(WebhookEvent::STATUS_CLASSIFYING);
        $first = new \DateTimeImmutable(self::NOW);
        $second = $first->modify('+'.(self::LEASE + 1).' seconds');

        self::assertTrue($this->harness->events->claimClassification($event, $first, self::LEASE));
        self::assertTrue($this->harness->events->claimClassification($event, $second, self::LEASE), 'a later attempt after the lease');
        self::assertFalse($this->harness->events->releaseClassification($event, $first), 'the first attempt fails late');
        self::assertFalse($this->harness->events->claimClassification($event, $second->modify('+1 second'), self::LEASE));

        self::assertTrue($this->harness->events->releaseClassification($event, $second));
        self::assertNull($this->harness->row($event)['classify_claimed_at']);
        self::assertSame(WebhookEvent::STATUS_CLASSIFYING, $this->harness->row($event)['status']);
        self::assertTrue($this->harness->events->claimClassification($event, $second, self::LEASE), 'claimed again at once');
    }

    public function testAClassifiedRouteMakesARoutedEventTheProcessStartTakes(): void
    {
        $event = $this->event(WebhookEvent::STATUS_CLASSIFYING, 'stale');
        $now = new \DateTimeImmutable(self::NOW);
        self::assertTrue($this->harness->events->claimClassification($event, $now, self::LEASE));

        self::assertTrue($this->harness->events->routeClassified($event, self::ROUTE, $now));
        self::assertFalse($this->harness->events->routeClassified($event, self::ROUTE, $now), 'only once');
        self::assertFalse($this->harness->events->ignoreClassified($event, IgnoreReason::ClassifierExpired), 'no longer classifying');

        $row = $this->harness->row($event);
        self::assertSame(WebhookEvent::STATUS_ROUTED, $row['status']);
        self::assertSame(self::ROUTE, $row['route']);
        self::assertSame(WebhookEvent::ROUTE_ORIGIN_CLASSIFIER, $row['route_origin']);
        self::assertNull($row['reason']);
        self::assertNull($row['process_instance_id'] ?? null);
        self::assertNull($row['start_claimed_at'] ?? null);

        // The process start claims and records it as a rule-routed event.
        self::assertTrue($this->harness->events->claimStart($event, $now, self::LEASE));
        self::assertTrue($this->harness->events->recordStart($event, 'instance-1'));
        self::assertSame(WebhookEvent::STATUS_STARTED, $this->harness->row($event)['status']);
    }

    public function testAClassifiedRouteNeedsTheOwnClaimWhenItNamesOne(): void
    {
        $event = $this->event(WebhookEvent::STATUS_CLASSIFYING);
        $first = new \DateTimeImmutable(self::NOW);
        $second = $first->modify('+'.(self::LEASE + 1).' seconds');
        self::assertTrue($this->harness->events->claimClassification($event, $first, self::LEASE));
        self::assertTrue($this->harness->events->claimClassification($event, $second, self::LEASE));

        self::assertFalse($this->harness->events->routeClassified($event, self::ROUTE, $first), 'the claim was taken over');
        self::assertFalse($this->harness->events->ignoreClassified($event, IgnoreReason::ClassifierNoRoute, $first), 'the claim was taken over');
        self::assertSame(WebhookEvent::STATUS_CLASSIFYING, $this->harness->row($event)['status']);

        self::assertTrue($this->harness->events->ignoreClassified($event, IgnoreReason::ClassifierNoRoute, $second));
        $row = $this->harness->row($event);
        self::assertSame(WebhookEvent::STATUS_IGNORED, $row['status']);
        self::assertSame('classifier_no_route', $row['reason']);
        self::assertNull($row['route'] ?? null);
        self::assertNull($row['route_origin'] ?? null);
    }

    public function testAnUnclaimedIgnoreLeavesAnEventWithALiveClaimUntouched(): void
    {
        $now = new \DateTimeImmutable(self::NOW);
        $unclaimed = $this->event(WebhookEvent::STATUS_CLASSIFYING);
        $released = $this->event(WebhookEvent::STATUS_CLASSIFYING);
        $live = $this->event(WebhookEvent::STATUS_CLASSIFYING);
        $atLease = $this->event(WebhookEvent::STATUS_CLASSIFYING);
        $expired = $this->event(WebhookEvent::STATUS_CLASSIFYING);
        self::assertTrue($this->harness->events->claimClassification($released, $now->modify('-10 seconds'), self::LEASE));
        self::assertTrue($this->harness->events->releaseClassification($released, $now->modify('-10 seconds')));
        self::assertTrue($this->harness->events->claimClassification($live, $now->modify('-10 seconds'), self::LEASE));
        self::assertTrue($this->harness->events->claimClassification($atLease, $now->modify('-'.self::LEASE.' seconds'), self::LEASE));
        self::assertTrue($this->harness->events->claimClassification($expired, $now->modify('-'.(self::LEASE + 1).' seconds'), self::LEASE));
        $before = $this->harness->row($live);

        self::assertTrue($this->harness->events->ignoreUnclaimedClassification($unclaimed, IgnoreReason::ClassifierFailed, $now, self::LEASE), 'no claim');
        self::assertTrue($this->harness->events->ignoreUnclaimedClassification($released, IgnoreReason::ClassifierFailed, $now, self::LEASE), 'a released claim');
        self::assertFalse($this->harness->events->ignoreUnclaimedClassification($live, IgnoreReason::ClassifierFailed, $now, self::LEASE), 'a live claim');
        self::assertFalse($this->harness->events->ignoreUnclaimedClassification($atLease, IgnoreReason::ClassifierFailed, $now, self::LEASE), 'a claim exactly one lease old');
        self::assertTrue($this->harness->events->ignoreUnclaimedClassification($expired, IgnoreReason::ClassifierFailed, $now, self::LEASE), 'an expired claim');
        self::assertFalse($this->harness->events->ignoreUnclaimedClassification($unclaimed, IgnoreReason::ClassifierFailed, $now, self::LEASE), 'only once');

        foreach ([$unclaimed, $released, $expired] as $eventId) {
            $row = $this->harness->row($eventId);
            self::assertSame(WebhookEvent::STATUS_IGNORED, $row['status']);
            self::assertSame('classifier_failed', $row['reason']);
        }
        self::assertSame($before, $this->harness->row($live));
        self::assertSame(['insert', 'update'], $this->harness->store->writesOf($live), 'only the claim');

        // The time zone of the caller does not matter; the attempt itself still ends it.
        self::assertFalse($this->harness->events->ignoreUnclaimedClassification($live, IgnoreReason::ClassifierFailed, $now->setTimezone(new \DateTimeZone('Asia/Tokyo')), self::LEASE));
        self::assertTrue($this->harness->events->ignoreUnclaimedClassification($live, IgnoreReason::ClassifierFailed, $now->setTimezone(new \DateTimeZone('America/New_York'))->modify('+'.(self::LEASE - 9).' seconds'), self::LEASE), 'after the lease');
        self::assertSame(WebhookEvent::STATUS_IGNORED, $this->harness->row($live)['status']);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function notClassifying(): iterable
    {
        foreach (array_diff(WebhookEvent::STATUSES, [WebhookEvent::STATUS_CLASSIFYING]) as $status) {
            yield $status => [$status];
        }
    }

    #[DataProvider('notClassifying')]
    public function testTheEndsOfAClassificationLeaveAnEventInAnotherStatusUntouched(string $status): void
    {
        $eventId = $this->event($status, 'kept');
        $before = $this->harness->row($eventId);
        $now = new \DateTimeImmutable(self::NOW);

        self::assertFalse($this->harness->events->routeClassified($eventId, self::ROUTE));
        self::assertFalse($this->harness->events->ignoreClassified($eventId, IgnoreReason::ClassifierFailed));
        self::assertFalse($this->harness->events->ignoreUnclaimedClassification($eventId, IgnoreReason::ClassifierFailed, $now, self::LEASE));
        self::assertFalse($this->harness->events->claimClassification($eventId, $now, self::LEASE));
        self::assertFalse($this->harness->events->releaseClassification($eventId, $now));
        self::assertSame($before, $this->harness->row($eventId));
        self::assertSame(['insert'], $this->harness->store->writesOf($eventId));
    }

    public function testEveryClassifierReasonEndsAClassification(): void
    {
        foreach (IgnoreReason::cases() as $reason) {
            if (!str_starts_with($reason->value, 'classifier_')) {
                continue;
            }
            $event = $this->event(WebhookEvent::STATUS_CLASSIFYING);
            self::assertTrue($this->harness->events->ignoreClassified($event, $reason), $reason->value);
            self::assertSame($reason->value, $this->harness->row($event)['reason']);
            self::assertSame(WebhookEvent::STATUS_IGNORED, $this->harness->row($event)['status']);
        }
    }

    public function testTheCatchUpSelectsClassifyingEventsInTheWindowWithoutLiveClaim(): void
    {
        $now = new \DateTimeImmutable(self::NOW);
        $old = $this->event(WebhookEvent::STATUS_CLASSIFYING, age: self::MAX_AGE - 10);
        $inWindow = $this->event(WebhookEvent::STATUS_CLASSIFYING, age: self::MIN_AGE + 10);
        $atMinimum = $this->event(WebhookEvent::STATUS_CLASSIFYING, age: self::MIN_AGE);
        $atLimit = $this->event(WebhookEvent::STATUS_CLASSIFYING, age: self::MAX_AGE);
        $tooYoung = $this->event(WebhookEvent::STATUS_CLASSIFYING, age: self::MIN_AGE - 1);
        $tooOld = $this->event(WebhookEvent::STATUS_CLASSIFYING, age: self::MAX_AGE + 1);
        $held = $this->event(WebhookEvent::STATUS_CLASSIFYING, age: self::MIN_AGE + 20);
        $expiredClaim = $this->event(WebhookEvent::STATUS_CLASSIFYING, age: self::MIN_AGE + 30);
        $this->event(WebhookEvent::STATUS_ROUTED, age: self::MIN_AGE + 40);
        $this->event(WebhookEvent::STATUS_RECEIVED, age: self::MIN_AGE + 50);
        self::assertTrue($this->harness->events->claimClassification($held, $now->modify('-10 seconds'), self::LEASE));
        self::assertTrue($this->harness->events->claimClassification($expiredClaim, $now->modify('-'.(self::LEASE + 1).' seconds'), self::LEASE));

        $candidates = $this->harness->events->classifyCatchUpCandidates($now, self::MIN_AGE, self::MAX_AGE, self::LEASE, 100);

        self::assertSame(
            self::ids([$atLimit, $old, $expiredClaim, $inWindow, $atMinimum]),
            self::ids($candidates),
            'oldest first; neither too young, too old, held, nor another status',
        );
        self::assertNotContains($tooYoung->toRfc4122(), self::ids($candidates));
        self::assertNotContains($tooOld->toRfc4122(), self::ids($candidates));

        self::assertSame(self::ids([$atLimit, $old]), self::ids($this->harness->events->classifyCatchUpCandidates($now, self::MIN_AGE, self::MAX_AGE, self::LEASE, 2)), 'the limit');
    }

    public function testTheExpiredSelectionTakesTheClassifyingEventsBeyondTheWindow(): void
    {
        $now = new \DateTimeImmutable(self::NOW);
        $older = $this->event(WebhookEvent::STATUS_CLASSIFYING, age: self::MAX_AGE + 100);
        $tooOld = $this->event(WebhookEvent::STATUS_CLASSIFYING, age: self::MAX_AGE + 1);
        $atLimit = $this->event(WebhookEvent::STATUS_CLASSIFYING, age: self::MAX_AGE);
        $held = $this->event(WebhookEvent::STATUS_CLASSIFYING, age: self::MAX_AGE + 50);
        $this->event(WebhookEvent::STATUS_ROUTED, age: self::MAX_AGE + 10);
        $this->event(WebhookEvent::STATUS_RECEIVED, age: self::MAX_AGE + 10);
        self::assertTrue($this->harness->events->claimClassification($held, $now, self::LEASE));

        $expired = $this->harness->events->expiredClassifications($now, self::MAX_AGE, self::LEASE, 100);

        self::assertSame(self::ids([$older, $tooOld]), self::ids($expired));
        self::assertNotContains($atLimit->toRfc4122(), self::ids($expired), 'still in the window');
        self::assertSame(self::ids([$older]), self::ids($this->harness->events->expiredClassifications($now, self::MAX_AGE, self::LEASE, 1)), 'the limit');

        foreach ($expired as $eventId) {
            self::assertTrue($this->harness->events->ignoreClassified($eventId, IgnoreReason::ClassifierExpired));
        }
        self::assertSame([], $this->harness->events->expiredClassifications($now, self::MAX_AGE, self::LEASE, 100));
        self::assertSame('classifier_expired', $this->harness->row($older)['reason']);
    }

    public function testAClassifierRoutedEventIsACandidateOfTheStartCatchUp(): void
    {
        $now = new \DateTimeImmutable(self::NOW);
        $event = $this->event(WebhookEvent::STATUS_CLASSIFYING, age: self::MIN_AGE + 10);
        self::assertTrue($this->harness->events->routeClassified($event, self::ROUTE));

        self::assertSame(self::ids([$event]), self::ids($this->harness->events->startCatchUpCandidates($now, self::MIN_AGE, self::MAX_AGE, self::LEASE, 10)));
        self::assertSame([], $this->harness->events->classifyCatchUpCandidates($now, self::MIN_AGE, self::MAX_AGE, self::LEASE, 10));
    }

    /**
     * @return iterable<string, array{\Closure(\Dmstr\Webhook\Intake\EventStore, Uuid): mixed, string}>
     */
    public static function rejectedArguments(): iterable
    {
        $now = new \DateTimeImmutable(self::NOW);

        yield 'claim without lease' => [static fn ($events, Uuid $id) => $events->claimClassification($id, $now, 0), 'The lease of a classification claim must be at least one second.'];
        yield 'unclaimed ignore without lease' => [static fn ($events, Uuid $id) => $events->ignoreUnclaimedClassification($id, IgnoreReason::ClassifierFailed, $now, 0), 'The lease of a classification claim must be at least one second.'];
        yield 'empty route' => [static fn ($events, Uuid $id) => $events->routeClassified($id, ''), 'A route id must have 1 to 255 characters.'];
        yield 'long route' => [static fn ($events, Uuid $id) => $events->routeClassified($id, str_repeat('r', WebhookEvent::MAX_REFERENCE_LENGTH + 1)), 'A route id must have 1 to 255 characters.'];
        yield 'window without minimum' => [static fn ($events) => $events->classifyCatchUpCandidates($now, 0, 10, 1, 1), 'The minimum age must be at least one second and below the age limit.'];
        yield 'window upside down' => [static fn ($events) => $events->classifyCatchUpCandidates($now, 10, 10, 1, 1), 'The minimum age must be at least one second and below the age limit.'];
        yield 'catch-up without lease' => [static fn ($events) => $events->classifyCatchUpCandidates($now, 1, 10, 0, 1), 'The lease of a classification claim must be at least one second.'];
        yield 'catch-up without limit' => [static fn ($events) => $events->classifyCatchUpCandidates($now, 1, 10, 1, 0), 'The limit must be at least one.'];
        yield 'expiry without age limit' => [static fn ($events) => $events->expiredClassifications($now, 0, 1, 1), 'The age limit must be at least one second.'];
        yield 'expiry without lease' => [static fn ($events) => $events->expiredClassifications($now, 10, 0, 1), 'The lease of a classification claim must be at least one second.'];
        yield 'expiry without limit' => [static fn ($events) => $events->expiredClassifications($now, 10, 1, 0), 'The limit must be at least one.'];
    }

    /**
     * @param \Closure(\Dmstr\Webhook\Intake\EventStore, Uuid): mixed $call
     */
    #[DataProvider('rejectedArguments')]
    public function testRejectedArgumentsWriteNothing(\Closure $call, string $message): void
    {
        $eventId = $this->event(WebhookEvent::STATUS_CLASSIFYING);

        try {
            $call($this->harness->events, $eventId);
            self::fail('No exception');
        } catch (\InvalidArgumentException $exception) {
            self::assertSame($message, $exception->getMessage());
        }
        self::assertSame(['insert'], $this->harness->store->writesOf($eventId));
    }

    /**
     * A stored event of the endpoint in $status, received $age seconds
     * before {@see self::NOW} (in PHP's default time zone, as the insert
     * writes it).
     */
    private function event(string $status, ?string $reason = null, int $age = 0): Uuid
    {
        $id = 'event-'.++$this->sequence;
        $eventId = $this->harness->events->insert($this->endpoint, new RemoteEvent('note', $id, []), ContextTestAdapter::SOURCE, '{}', $status, $reason);
        self::assertNotNull($eventId);
        $this->harness->store->rows[$eventId->toRfc4122()]['received_at'] = new \DateTimeImmutable(self::NOW)
            ->setTimezone(new \DateTimeZone(date_default_timezone_get()))
            ->modify(\sprintf('-%d seconds', $age));

        return $eventId;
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
}

// - revised 2026-12-08 (end of a classification only without a live claim)
