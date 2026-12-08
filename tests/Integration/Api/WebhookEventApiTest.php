<?php

// file generated with AI assistance: Claude Code - 2026-11-30 21:46:11 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\Tests\Integration\Api;

use ApiPlatform\Symfony\Bundle\Test\ApiTestCase;
use Dmstr\Webhook\Entity\WebhookEvent;
use Dmstr\Webhook\Tests\Kernel\TestDatabase;
use Dmstr\Webhook\Tests\Kernel\TestKernel;
use Dmstr\Webhook\Tests\Kernel\TestRoles;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\DBAL\Types\Types;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\Uid\Uuid;
use Symfony\Contracts\HttpClient\ResponseInterface;

/**
 * The event table and its read-only admin API against the database (group `database`):
 * rows inserted through DBAL as the intake will insert them, the unique
 * index on (endpoint, dedupe key), the list and item responses without the
 * payload, the CloudEvents-aligned fields, the route origin in both and the
 * filter attributes in the item only, and the permission gate. The
 * payload operation delivers the raw payload with
 * `webhook:event:read_payload` only, 404 for an unknown event; the prune
 * operation deletes the events beyond the retention, or counts them in a
 * dry run. The gates and the input validation of both operations without
 * rows are in {@see WebhookEventOperationsGateTest}.
 *
 * The endpoint carries the slug prefix {@see PREFIX}; its events go with it
 * (ON DELETE CASCADE).
 */
#[Group('database')]
final class WebhookEventApiTest extends ApiTestCase
{
    protected static ?bool $alwaysBootKernel = true;

    private const string PREFIX = 'test-webhook-event-';
    private const string EVENTS = '/api/admin/webhook_events';
    private const string PAYLOAD = '{"marker":"payload-must-not-be-listed"}';

    protected function setUp(): void
    {
        self::cleanUp();
    }

    protected function tearDown(): void
    {
        self::cleanUp();
        parent::tearDown();
    }

    public function testListAndItemExcludeThePayload(): void
    {
        $endpointId = self::endpoint('list');
        $endpointIri = '/api/admin/webhook_endpoints/'.$endpointId;
        $eventId = self::insertEvent($endpointId, 'delivery-1');
        self::insertEvent($endpointId, 'delivery-2');

        $list = self::request('GET', self::EVENTS.'?endpoint='.$endpointIri);
        self::assertSame(200, $list->getStatusCode(), $list->getContent(false));
        $members = $list->toArray()['hydra:member'];
        self::assertCount(2, $members);
        self::assertStringNotContainsString('payload-must-not-be-listed', $list->getContent());
        foreach ($members as $member) {
            self::assertArrayNotHasKey('payload', $member);
            // `time` is null here and may be skipped by the serializer.
            foreach (['id', 'endpoint', 'source', 'type', 'status', 'dedupeKey', 'receivedAt'] as $field) {
                self::assertArrayHasKey($field, $member);
            }
            self::assertSame('received', $member['status']);
            // Collection responses embed to-one relations with their label
            // (`relation_labels` of dmstr/api-platform-utils-bundle, enabled
            // by the test kernel as a host enables it); the endpoint has no
            // `name`-like candidate, so its label is its first string
            // property, the slug. Exactly these two keys: no secret, no
            // ciphertext, no other endpoint field.
            self::assertSame(['@id' => $endpointIri, 'slug' => self::PREFIX.'list'], $member['endpoint']);
        }

        $item = self::request('GET', self::EVENTS.'/'.$eventId);
        self::assertSame(200, $item->getStatusCode(), $item->getContent(false));
        $event = $item->toArray();
        self::assertArrayNotHasKey('payload', $event);
        self::assertStringNotContainsString('payload-must-not-be-listed', $item->getContent());
        self::assertSame('delivery-1', $event['dedupeKey']);
        self::assertSame('webhook.passthrough', $event['type']);
        // Item responses keep the plain IRI (`relation_labels` is collection-only).
        self::assertSame($endpointIri, $event['endpoint']);
    }

    public function testTheRouteOriginIsListedAndTheAttributesAreInTheItemOnly(): void
    {
        $endpointId = self::endpoint('classified');
        $eventId = self::insertEvent($endpointId, 'delivery-1');
        // Keys in the order MySQL keeps them in a JSON column (by length, then by name).
        $attributes = ['count' => 3, 'draft' => false, 'label' => 'bug'];
        self::dbal()->update('webhook_event', [
            'status' => 'routed',
            'route' => 'route-id',
            'route_origin' => 'classifier',
            'attributes' => $attributes,
        ], ['id' => Uuid::fromString($eventId)], ['id' => 'uuid', 'attributes' => Types::JSON]);

        $list = self::request('GET', self::EVENTS.'?endpoint=/api/admin/webhook_endpoints/'.$endpointId);
        self::assertSame(200, $list->getStatusCode(), $list->getContent(false));
        $members = $list->toArray()['hydra:member'];
        self::assertCount(1, $members);
        self::assertSame('classifier', $members[0]['routeOrigin']);
        self::assertArrayNotHasKey('attributes', $members[0]);
        self::assertStringNotContainsString('"label"', $list->getContent());

        $item = self::request('GET', self::EVENTS.'/'.$eventId);
        self::assertSame(200, $item->getStatusCode(), $item->getContent(false));
        $event = $item->toArray();
        self::assertSame('classifier', $event['routeOrigin']);
        self::assertSame($attributes, $event['attributes']);
        self::assertArrayNotHasKey('payload', $event);
    }

    public function testTheEventsAreReadOnly(): void
    {
        $eventId = self::insertEvent(self::endpoint('read-only'), 'delivery-1');

        self::assertSame(405, self::request('POST', self::EVENTS, ['dedupeKey' => 'x'])->getStatusCode());
        self::assertSame(405, self::request('PATCH', self::EVENTS.'/'.$eventId, ['status' => 'failed'])->getStatusCode());
        self::assertSame(405, self::request('DELETE', self::EVENTS.'/'.$eventId)->getStatusCode());
    }

    public function testDedupeKeyIsUniquePerEndpoint(): void
    {
        $first = self::endpoint('dedupe-a');
        $second = self::endpoint('dedupe-b');
        self::insertEvent($first, 'same-key');
        // The same key on another endpoint is a different event.
        self::insertEvent($second, 'same-key');

        try {
            self::insertEvent($first, 'same-key');
            self::fail('A second event with the same endpoint and dedupe key was stored.');
        } catch (UniqueConstraintViolationException) {
        }

        self::assertSame(1, TestDatabase::eventCount(self::dbal(), $first));
    }

    /**
     * The unique index compares the dedupe key exactly, on PostgreSQL and on
     * MySQL (binary collation, see the migration Version20261201180000):
     * keys that differ in letter case, in an accent or in a trailing space
     * are different keys; only the identical key collides.
     */
    public function testDedupeKeysAreComparedExactly(): void
    {
        $endpointId = self::endpoint('exact');
        $keys = ['Delivery-1', 'delivery-1', 'delivery-1 ', 'délivery-1'];
        foreach ($keys as $key) {
            self::insertEvent($endpointId, $key);
        }
        self::assertSame(\count($keys), TestDatabase::eventCount(self::dbal(), $endpointId));

        $stored = self::dbal()->fetchFirstColumn('SELECT dedupe_key FROM webhook_event WHERE endpoint_id = ?', [$endpointId], ['uuid']);
        sort($stored);
        $expected = $keys;
        sort($expected);
        self::assertSame($expected, $stored);

        try {
            self::insertEvent($endpointId, 'delivery-1 ');
            self::fail('A second event with an identical dedupe key was stored.');
        } catch (UniqueConstraintViolationException) {
        }
        self::assertSame(\count($keys), TestDatabase::eventCount(self::dbal(), $endpointId));
    }

    public function testDeletingTheEndpointDeletesItsEvents(): void
    {
        $endpointId = self::endpoint('cascade');
        self::insertEvent($endpointId, 'delivery-1');

        self::assertSame(204, self::request('DELETE', '/api/admin/webhook_endpoints/'.$endpointId)->getStatusCode());

        self::assertSame(0, TestDatabase::eventCount(self::dbal(), $endpointId));
    }

    /**
     * @return iterable<string, array{array<string, string>, int}>
     */
    public static function gate(): iterable
    {
        yield 'anonymous' => [['X-Test-Auth' => 'anonymous'], 401];
        yield 'user' => [['X-Test-Roles' => 'ROLE_USER'], 403];
        yield 'developer' => [['X-Test-Roles' => 'ROLE_DEVELOPER'], 403];
        yield 'webhook admin' => [['X-Test-Roles' => 'ROLE_WEBHOOK_ADMIN'], 200];
        yield 'admin' => [[], 200];
    }

    /**
     * @param array<string, string> $headers
     */
    #[DataProvider('gate')]
    public function testPermissionGate(array $headers, int $expected): void
    {
        $eventId = self::insertEvent(self::endpoint('gate'), 'delivery-1');

        self::assertSame($expected, self::request('GET', self::EVENTS, null, $headers)->getStatusCode());
        self::assertSame($expected, self::request('GET', self::EVENTS.'/'.$eventId, null, $headers)->getStatusCode());
    }

    public function testThePayloadOperationDeliversTheRawPayload(): void
    {
        $endpointId = self::endpoint('payload');
        $raw = "not json: <b>&amp;</b>\nsecond line";
        $eventId = TestDatabase::insertEvent(self::dbal(), $endpointId, 'delivery-raw', $raw);
        $jsonId = self::insertEvent($endpointId, 'delivery-json');

        $response = self::request('GET', self::EVENTS.'/'.$eventId.'/payload');

        self::assertSame(200, $response->getStatusCode(), $response->getContent(false));
        $body = $response->toArray();
        self::assertSame($eventId, $body['id']);
        self::assertSame($raw, $body['payload']);
        // Only the id and the payload, no field of the event.
        self::assertSame([], array_diff(array_keys($body), ['@context', '@id', '@type', 'id', 'payload', 'hydra:operation']));

        // A JSON payload is a string as well, not decoded.
        $json = self::request('GET', self::EVENTS.'/'.$jsonId.'/payload', null, ['X-Test-Roles' => TestRoles::WEBHOOK_ADMIN])->toArray();
        self::assertSame(self::PAYLOAD, $json['payload']);

        // The list and the detail still never contain it.
        self::assertStringNotContainsString('payload-must-not-be-listed', self::request('GET', self::EVENTS.'?endpoint=/api/admin/webhook_endpoints/'.$endpointId)->getContent());
        self::assertStringNotContainsString('second line', self::request('GET', self::EVENTS.'/'.$eventId)->getContent());
    }

    /**
     * @return iterable<string, array{array<string, string>, int}>
     */
    public static function payloadGate(): iterable
    {
        yield 'anonymous' => [['X-Test-Auth' => 'anonymous'], 401];
        yield 'user' => [['X-Test-Roles' => TestRoles::USER], 403];
        yield 'event reader (webhook:event:read only)' => [['X-Test-Roles' => TestRoles::EVENT_READER], 403];
        yield 'webhook admin' => [['X-Test-Roles' => TestRoles::WEBHOOK_ADMIN], 200];
        yield 'admin' => [[], 200];
    }

    /**
     * @param array<string, string> $headers
     */
    #[DataProvider('payloadGate')]
    public function testThePayloadNeedsItsOwnPermission(array $headers, int $expected): void
    {
        $eventId = self::insertEvent(self::endpoint('payload-gate'), 'delivery-1');

        $response = self::request('GET', self::EVENTS.'/'.$eventId.'/payload', null, $headers);

        self::assertSame($expected, $response->getStatusCode(), $response->getContent(false));
        if (200 !== $expected) {
            self::assertStringNotContainsString('payload-must-not-be-listed', $response->getContent(false));
        }
        // The event reader still lists and reads the event, without payload.
        if (TestRoles::EVENT_READER === ($headers['X-Test-Roles'] ?? null)) {
            $item = self::request('GET', self::EVENTS.'/'.$eventId, null, $headers);
            self::assertSame(200, $item->getStatusCode());
            self::assertStringNotContainsString('payload-must-not-be-listed', $item->getContent());
        }
    }

    public function testThePayloadOfAnUnknownEventIs404WithoutPayloadText(): void
    {
        self::insertEvent(self::endpoint('payload-unknown'), 'delivery-1');

        foreach ([Uuid::v7()->toRfc4122(), 'not-a-uuid'] as $id) {
            $response = self::request('GET', self::EVENTS.'/'.$id.'/payload');

            self::assertSame(404, $response->getStatusCode(), $id);
            self::assertStringNotContainsString('payload-must-not-be-listed', $response->getContent(false));
        }
    }

    public function testThePruneOperationDryRunsAndDeletesBeyondTheRetention(): void
    {
        $endpointId = self::endpoint('prune');
        // Far before every other test's events (received at the real time)
        // and before the cutoff of 3650 days before the kernel's frozen clock.
        $old = [self::insertEvent($endpointId, 'old-1'), self::insertEvent($endpointId, 'old-2')];
        self::setEventStatus($old[1], WebhookEvent::STATUS_FAILED);
        foreach ($old as $index => $id) {
            self::setReceivedAt($id, new \DateTimeImmutable('2010-01-01 00:00:00 UTC')->modify('+'.$index.' days'));
        }
        $young = self::insertEvent($endpointId, 'young');
        $cutoff = new \DateTimeImmutable(TestKernel::FROZEN_NOW)->modify('-3650 days');

        $dryRun = self::request('POST', self::EVENTS.'/prune', ['days' => 3650, 'dryRun' => true]);

        self::assertSame(200, $dryRun->getStatusCode(), $dryRun->getContent(false));
        $result = $dryRun->toArray();
        self::assertSame(3650, $result['days']);
        self::assertSame($cutoff->getTimestamp(), new \DateTimeImmutable($result['before'])->getTimestamp());
        self::assertSame(2, $result['deleted']);
        self::assertTrue($result['dryRun']);
        self::assertSame(3, TestDatabase::eventCount(self::dbal(), $endpointId), 'the dry run deleted nothing');

        $run = self::request('POST', self::EVENTS.'/prune', ['days' => 3650]);

        self::assertSame(200, $run->getStatusCode(), $run->getContent(false));
        self::assertSame(2, $run->toArray()['deleted']);
        self::assertFalse($run->toArray()['dryRun']);
        self::assertSame(1, TestDatabase::eventCount(self::dbal(), $endpointId));
        self::assertSame(1, (int) self::dbal()->fetchOne('SELECT count(*) FROM webhook_event WHERE id = ?', [Uuid::fromString($young)], ['uuid']));
        self::assertStringNotContainsString('payload-must-not-be-listed', $run->getContent());

        // A second run has nothing left beyond the retention.
        self::assertSame(0, self::request('POST', self::EVENTS.'/prune', ['days' => 3650])->toArray()['deleted']);
    }

    /**
     * @return iterable<string, array{array<string, string>, int}>
     */
    public static function pruneGate(): iterable
    {
        yield 'anonymous' => [['X-Test-Auth' => 'anonymous'], 401];
        yield 'event reader' => [['X-Test-Roles' => TestRoles::EVENT_READER], 403];
        yield 'developer' => [['X-Test-Roles' => TestRoles::DEVELOPER], 403];
    }

    /**
     * @param array<string, string> $headers
     */
    #[DataProvider('pruneGate')]
    public function testThePruneNeedsItsPermissionAndValidInput(array $headers, int $expected): void
    {
        $endpointId = self::endpoint('prune-gate');
        $old = self::insertEvent($endpointId, 'old');
        self::setReceivedAt($old, new \DateTimeImmutable('2010-01-01 00:00:00 UTC'));

        self::assertSame($expected, self::request('POST', self::EVENTS.'/prune', ['days' => 3650], $headers)->getStatusCode());
        foreach ([['days' => 0], ['days' => -3650], ['days' => 3650, 'before' => '2020-01-01']] as $input) {
            self::assertContains(self::request('POST', self::EVENTS.'/prune', $input)->getStatusCode(), [400, 422], json_encode($input, \JSON_THROW_ON_ERROR));
        }

        self::assertSame(1, TestDatabase::eventCount(self::dbal(), $endpointId), 'nothing was deleted');
    }

    /** An endpoint created through the API; its id. */
    private static function endpoint(string $slug): string
    {
        $response = self::request('POST', '/api/admin/webhook_endpoints', [
            'slug' => self::PREFIX.$slug,
            'sourceType' => 'passthrough',
            'mode' => 'handler',
            'secret' => 'event-test-secret-0123456789abcdefghijkl',
        ]);
        self::assertSame(201, $response->getStatusCode(), $response->getContent(false));

        return (string) $response->toArray()['id'];
    }

    /** One event row inserted through DBAL, as the intake does; its id. */
    private static function insertEvent(string $endpointId, string $dedupeKey): string
    {
        return TestDatabase::insertEvent(self::dbal(), $endpointId, $dedupeKey, self::PAYLOAD);
    }

    private static function setEventStatus(string $eventId, string $status): void
    {
        self::dbal()->update(WebhookEvent::TABLE, ['status' => $status], ['id' => Uuid::fromString($eventId)], ['id' => 'uuid']);
    }

    /** Sets `received_at`, in PHP's default time zone as the intake writes it. */
    private static function setReceivedAt(string $eventId, \DateTimeImmutable $receivedAt): void
    {
        self::dbal()->update(
            WebhookEvent::TABLE,
            ['received_at' => $receivedAt->setTimezone(new \DateTimeZone(date_default_timezone_get()))],
            ['id' => Uuid::fromString($eventId)],
            ['id' => 'uuid', 'received_at' => Types::DATETIMETZ_IMMUTABLE],
        );
    }

    /**
     * One request with a fresh client, by default as `test-admin`
     * (ROLE_ADMIN); PATCH is sent as merge patch.
     *
     * @param array<string, mixed>|null $json
     * @param array<string, string>     $headers
     */
    private static function request(string $method, string $uri, ?array $json = null, array $headers = []): ResponseInterface
    {
        $options = ['headers' => ['Accept' => 'application/ld+json'] + $headers];
        if (null !== $json) {
            $options['headers']['Content-Type'] = 'PATCH' === $method ? 'application/merge-patch+json' : 'application/ld+json';
            $options['body'] = json_encode($json, \JSON_THROW_ON_ERROR);
        }

        return static::createClient()->request($method, $uri, $options);
    }

    private static function dbal(): Connection
    {
        if (null === static::$kernel) {
            static::bootKernel();
        }
        /** @var Connection $connection */
        $connection = static::getContainer()->get('doctrine.dbal.default_connection');

        return $connection;
    }

    private static function cleanUp(): void
    {
        TestDatabase::migrate(static::$kernel ?? static::bootKernel());
        // Events go with their endpoint (ON DELETE CASCADE).
        TestDatabase::removeEndpoints(self::dbal(), self::PREFIX);
        static::ensureKernelShutdown();
    }
}

// - revised 2026-12-03 (endpoints in mode handler)
// - revised 2026-12-08 (payload and prune operations)
// - revised 2026-12-08 (route origin in list and item, filter attributes in the item only)
