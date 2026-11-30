<?php

// file generated with AI assistance: Claude Code - 2026-11-30 21:46:11 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\Tests\Integration\Api;

use ApiPlatform\Symfony\Bundle\Test\ApiTestCase;
use Dmstr\Webhook\Entity\WebhookEndpoint;
use Dmstr\Webhook\Entity\WebhookEvent;
use Dmstr\Webhook\Tests\Kernel\TestDatabase;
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
 * payload, the CloudEvents-aligned fields, and the permission gate.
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

        self::assertSame(1, (int) self::dbal()->fetchOne('SELECT count(*) FROM webhook_event WHERE endpoint_id = ?', [$first]));
    }

    public function testDeletingTheEndpointDeletesItsEvents(): void
    {
        $endpointId = self::endpoint('cascade');
        self::insertEvent($endpointId, 'delivery-1');

        self::assertSame(204, self::request('DELETE', '/api/admin/webhook_endpoints/'.$endpointId)->getStatusCode());

        self::assertSame(0, (int) self::dbal()->fetchOne('SELECT count(*) FROM webhook_event WHERE endpoint_id = ?', [$endpointId]));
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

    /** An endpoint created through the API; its id. */
    private static function endpoint(string $slug): string
    {
        $response = self::request('POST', '/api/admin/webhook_endpoints', [
            'slug' => self::PREFIX.$slug,
            'sourceType' => 'passthrough',
            'secret' => 'event-test-secret-0123456789abcdefghijkl',
        ]);
        self::assertSame(201, $response->getStatusCode(), $response->getContent(false));

        return (string) $response->toArray()['id'];
    }

    /** One event row inserted through DBAL, as the intake does; its id. */
    private static function insertEvent(string $endpointId, string $dedupeKey): string
    {
        $id = Uuid::v7();
        self::dbal()->insert(WebhookEvent::TABLE, [
            'id' => $id,
            'endpoint_id' => Uuid::fromString($endpointId),
            'source' => '/webhook/'.$endpointId,
            'type' => 'webhook.passthrough',
            'event_time' => null,
            'status' => WebhookEvent::STATUS_RECEIVED,
            'dedupe_key' => $dedupeKey,
            'payload' => self::PAYLOAD,
            'received_at' => new \DateTimeImmutable(),
        ], [
            'id' => 'uuid',
            'endpoint_id' => 'uuid',
            'event_time' => Types::DATETIMETZ_IMMUTABLE,
            'received_at' => Types::DATETIMETZ_IMMUTABLE,
        ]);

        return $id->toRfc4122();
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
        $database = self::dbal();
        $database->executeStatement(
            'DELETE FROM dmstr_log_entries WHERE object_class = ? AND object_id IN (SELECT id::text FROM webhook_endpoint WHERE slug LIKE ?)',
            [WebhookEndpoint::class, self::PREFIX.'%'],
        );
        // Events go with their endpoint (ON DELETE CASCADE).
        $database->executeStatement('DELETE FROM webhook_endpoint WHERE slug LIKE ?', [self::PREFIX.'%']);
        $database->executeStatement(
            'DELETE FROM dmstr_log_entries WHERE object_class = ? AND object_id NOT IN (SELECT id::text FROM webhook_endpoint)',
            [WebhookEndpoint::class],
        );
        static::ensureKernelShutdown();
    }
}
