<?php

// file generated with AI assistance: Claude Code - 2026-12-03 20:20:45 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\Tests\Integration\Intake;

use ApiPlatform\Symfony\Bundle\Test\ApiTestCase;
use ApiPlatform\Symfony\Bundle\Test\Client;
use Dmstr\Webhook\Classifier\ClassifyEvent;
use Dmstr\Webhook\Intake\WebhookIntake;
use Dmstr\Webhook\Model\EndpointMode;
use Dmstr\Webhook\Tests\Kernel\TestDatabase;
use Dmstr\Webhook\Tests\Kernel\TestKernel;
use Dmstr\Webhook\Tests\Support\IntakeCase;
use Dmstr\Webhook\Tests\Support\IntakeHarness;
use Dmstr\Webhook\Tests\Support\RecordingDeliveryHandler;
use Dmstr\Webhook\Tests\Support\TransportDrain;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Types\Types;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;
use Symfony\Component\Uid\Uuid;

/**
 * Base of the intake matrix tests against the database (CI only; a
 * subclass carries `#[Group('database')]`): {@see self::check()} runs one
 * {@see IntakeCase} in one mode through the real kernel. The endpoint and
 * its routes are created through the admin API, the request goes to
 * `POST /webhook/{slug}[/{secret}]` (the test client terminates the kernel,
 * so the hand-off runs), and the event row is read with plain DBAL; the
 * hand-over is read from the test kernel's {@see RecordingDeliveryHandler}.
 *
 * A source with fixtures extends this class with its own data provider
 * and calls {@see self::check()} per row and mode; its adapter must be
 * enabled in {@see \Dmstr\Webhook\Tests\Kernel\TestKernel::ADAPTERS}.
 * With {@see \Dmstr\Webhook\Tests\Support\FixtureSequenceTests} it also
 * runs the source's sequences through the three steps of this class.
 *
 * Endpoints carry the slug prefix {@see self::PREFIX}; their events and
 * routes go with them (ON DELETE CASCADE, {@see TestDatabase::removeEndpoints()}).
 * Every query binds ids with the `uuid` type or joins on them, portable
 * between PostgreSQL and MySQL.
 *
 * A case of an endpoint with a classifier agent runs only when the
 * kernel's intake has a classifier available exactly when the case says so
 * ({@see IntakeCase::$classifierAvailable}); otherwise it is skipped with
 * that reason (the bundle wires the availability, the test kernel decides
 * whether there is a classifier).
 */
abstract class IntakeMatrixDatabaseTestCase extends ApiTestCase
{
    protected static ?bool $alwaysBootKernel = true;

    protected const string PREFIX = 'test-webhook-matrix-';
    protected const string ENDPOINTS = '/api/admin/webhook_endpoints';
    protected const string ROUTES = '/api/admin/webhook_routes';

    protected Client $client;

    protected function setUp(): void
    {
        self::cleanUp();
        RecordingDeliveryHandler::reset();
        $this->client = static::createClient();
    }

    protected function tearDown(): void
    {
        RecordingDeliveryHandler::reset();
        self::cleanUp();
        parent::tearDown();
    }

    /**
     * Runs the case in the mode on a fresh endpoint and asserts the HTTP
     * status, the one event row (status, reason, route, raw payload) or
     * none, the hand-over exactly once with the payload unchanged or none;
     * then the same request again, which must be a duplicate.
     */
    protected function check(IntakeCase $case, EndpointMode $mode, string $label = ''): void
    {
        $label = '' === $label ? $mode->value : $label.' ['.$mode->value.']';
        $expected = $case->expectation($mode);
        // The classifier availability is the kernel's; it matters only to an
        // endpoint with a classifier agent.
        if (null !== ($case->endpoint['classifierAgent'] ?? null) && $case->classifierAvailable !== $this->kernelHasClassifier()) {
            self::markTestSkipped($case->classifierAvailable ? 'The intake of the test kernel has no classifier available.' : 'The intake of the test kernel has a classifier available.');
        }
        [$slug, $routes] = $this->endpointFor($case, $mode);

        $response = $this->deliver($slug, $case->headers, $case->body, $case->pathSecret);

        self::assertSame($expected->httpStatus, $response->getStatusCode(), $label.': '.$response->getContent());
        $rows = $this->eventRows($slug);
        $delivered = RecordingDeliveryHandler::deliveriesOf($slug);
        $queued = $this->queuedStarts();
        $classifications = $this->queuedClassifications();
        if (null === $expected->status) {
            self::assertSame([], $rows, $label.': no event row');
            self::assertSame([], $delivered, $label.': nothing handed over');
            self::assertSame([], $queued, $label.': no start message');
            self::assertSame([], $classifications, $label.': no classify message');

            return;
        }

        self::assertCount(1, $rows, $label.': one event row');
        $row = $rows[0];
        self::assertSame($expected->status, $row['status'], $label.': status');
        self::assertSame($expected->reason, $row['reason'], $label.': reason');
        self::assertSame(null === $expected->route ? null : ($routes[$expected->route] ?? 'unknown route '.$expected->route), $row['route'], $label.': route');
        self::assertSame($case->body, $row['payload'], $label.': raw payload');
        // One start message on the transport `webhook` for a routed event,
        // none otherwise; nothing consumes it here.
        self::assertSame('routed' === $expected->status ? [TestDatabase::uuid($this->dbal(), $row['id'])] : [], $queued, $label.': start message');
        // One classify message for a classifying event, none otherwise.
        self::assertSame('classifying' === $expected->status ? [TestDatabase::uuid($this->dbal(), $row['id'])] : [], $classifications, $label.': classify message');
        // The origin of a route chosen here is always a rule; the filter
        // attributes are stored in mode `process` only (compared decoded,
        // regardless of key order: MySQL re-sorts the keys of a JSON value).
        [$origin, $attributes] = $this->classifierColumns($row['id']);
        self::assertSame(null === $expected->route ? null : 'rule', $origin, $label.': route origin');
        if (EndpointMode::Handler === $mode) {
            self::assertNull($attributes, $label.': no attributes in mode handler');
        } elseif (null !== $expected->attributes) {
            self::assertIsArray($attributes, $label.': stored attributes');
            self::assertSame(IntakeHarness::sorted($expected->attributes), IntakeHarness::sorted($attributes), $label.': stored attributes');
        }

        if ($expected->handedOver) {
            self::assertCount(1, $delivered, $label.': handed over once');
            self::assertSame(TestDatabase::uuid($this->dbal(), $row['id']), $delivered[0]->eventId->toRfc4122(), $label);
            self::assertSame(IntakeHarness::decoded($case->body), $delivered[0]->event->getPayload(), $label.': payload unchanged');
        } else {
            self::assertSame([], $delivered, $label.': nothing handed over');
        }

        $again = $this->deliver($slug, $case->headers, $case->body, $case->pathSecret);
        self::assertSame(202, $again->getStatusCode(), $label.': duplicate');
        self::assertSame([$row], $this->eventRows($slug), $label.': duplicate, row unchanged');
        self::assertCount($expected->handedOver ? 1 : 0, RecordingDeliveryHandler::deliveriesOf($slug), $label.': duplicate, no second hand-over');
    }

    /**
     * The event ids of the start messages the last request sent to the
     * transport `webhook` (in memory; the test client resets it before the
     * next request).
     *
     * @return list<string>
     */
    protected function queuedStarts(): array
    {
        $transport = $this->client->getContainer()->get(TestKernel::TRANSPORT_SERVICE);
        self::assertInstanceOf(InMemoryTransport::class, $transport);

        return TransportDrain::eventIds($transport->getSent());
    }

    /**
     * The event ids of the classify messages the last request sent to the
     * transport `webhook` (in memory, as {@see self::queuedStarts()}).
     *
     * @return list<string>
     */
    protected function queuedClassifications(): array
    {
        $transport = $this->client->getContainer()->get(TestKernel::TRANSPORT_SERVICE);
        self::assertInstanceOf(InMemoryTransport::class, $transport);

        $ids = [];
        foreach ($transport->getSent() as $envelope) {
            $message = $envelope->getMessage();
            if ($message instanceof ClassifyEvent) {
                $ids[] = $message->eventId;
            }
        }

        return $ids;
    }

    /** Whether the intake of the test kernel runs with a classifier available. */
    protected function kernelHasClassifier(): bool
    {
        $intake = $this->client->getContainer()->get(WebhookIntake::class);
        self::assertInstanceOf(WebhookIntake::class, $intake);

        return true === new \ReflectionProperty(WebhookIntake::class, 'classifierAvailable')->getValue($intake);
    }

    /**
     * `route_origin` and the decoded `attributes` of an event row.
     *
     * @param mixed $id the id as fetched by {@see self::eventRows()}
     *
     * @return array{string|null, array<mixed>|null}
     */
    protected function classifierColumns(mixed $id): array
    {
        $row = $this->dbal()->fetchAssociative('SELECT route_origin, attributes FROM webhook_event WHERE id = ?', [Uuid::fromString(TestDatabase::uuid($this->dbal(), $id))], ['uuid']);
        self::assertIsArray($row);
        $attributes = $this->dbal()->convertToPHPValue($row['attributes'], Types::JSON);

        return [null === $row['route_origin'] ? null : (string) $row['route_origin'], \is_array($attributes) ? $attributes : null];
    }

    /**
     * The endpoint and routes of a case, created through the admin API; its
     * slug and the route ids by name.
     *
     * @return array{string, array<string, string>}
     */
    protected function endpointFor(IntakeCase $case, EndpointMode $mode): array
    {
        $slug = static::PREFIX.$mode->value.'-'.bin2hex(random_bytes(4));
        $response = $this->api('POST', self::ENDPOINTS, [
            'slug' => $slug,
            'sourceType' => $case->sourceType(),
            'mode' => $mode->value,
            'secret' => $case->secret(),
        ] + $case->endpointFields());
        self::assertSame(201, $response->getStatusCode(), (string) $response->getContent());
        $endpoint = json_decode((string) $response->getContent(), true, 512, \JSON_THROW_ON_ERROR);

        $routes = [];
        foreach ($case->routes() as $route) {
            $created = $this->api('POST', self::ROUTES, [
                'endpoint' => $endpoint['@id'],
                'name' => $route['name'],
                'eventType' => $route['eventType'],
                'filters' => (object) $route['filters'],
                'processDefinitionKey' => 'process-'.$route['name'],
                'priority' => $route['priority'],
                'active' => $route['active'],
            ]);
            self::assertSame(201, $created->getStatusCode(), (string) $created->getContent());
            $routes[$route['name']] = (string) json_decode((string) $created->getContent(), true, 512, \JSON_THROW_ON_ERROR)['id'];
        }

        return [$slug, $routes];
    }

    /**
     * An admin API request as `test-admin` (ROLE_ADMIN); PATCH as merge patch.
     *
     * @param array<string, mixed> $json
     */
    protected function api(string $method, string $uri, array $json): Response
    {
        $this->client->getKernelBrowser()->request($method, $uri, server: [
            'HTTP_ACCEPT' => 'application/ld+json',
            'CONTENT_TYPE' => 'PATCH' === $method ? 'application/merge-patch+json' : 'application/ld+json',
        ], content: json_encode($json, \JSON_THROW_ON_ERROR));

        return $this->client->getKernelBrowser()->getResponse();
    }

    /**
     * One delivery `POST /webhook/{slug}[/{secret}]` from 127.0.0.1.
     *
     * @param array<string, string> $headers
     */
    protected function deliver(string $slug, array $headers, string $body, ?string $pathSecret = null): Response
    {
        $server = ['REMOTE_ADDR' => '127.0.0.1'];
        foreach ($headers as $name => $value) {
            $key = strtoupper(str_replace('-', '_', $name));
            $server[\in_array($key, ['CONTENT_TYPE', 'CONTENT_LENGTH'], true) ? $key : 'HTTP_'.$key] = $value;
        }
        $this->client->getKernelBrowser()->request('POST', '/webhook/'.$slug.(null !== $pathSecret ? '/'.$pathSecret : ''), server: $server, content: $body);

        return $this->client->getKernelBrowser()->getResponse();
    }

    /**
     * The event rows of the endpoint, oldest first (ids are UUID v7, ordered
     * by their bytes on both platforms: native UUID on PostgreSQL,
     * BINARY(16) on MySQL): id (as fetched), status, reason, route, payload.
     *
     * @return list<array<string, mixed>>
     */
    protected function eventRows(string $slug): array
    {
        /** @var list<array<string, mixed>> $rows */
        $rows = $this->dbal()->fetchAllAssociative(
            'SELECT e.id, e.status, e.reason, e.route, e.payload FROM webhook_event e JOIN webhook_endpoint p ON p.id = e.endpoint_id WHERE p.slug = ? ORDER BY e.id',
            [$slug],
        );

        return $rows;
    }

    /**
     * The endpoint of a sequence ({@see \Dmstr\Webhook\Tests\Support\FixtureSequenceTests}); its slug.
     */
    protected function createSequenceEndpoint(IntakeCase $case, EndpointMode $mode): string
    {
        return $this->endpointFor($case, $mode)[0];
    }

    /**
     * One delivery of a sequence; the HTTP status.
     *
     * @param array<string, string> $headers
     */
    protected function deliverInSequence(string $slug, array $headers, string $body, ?string $pathSecret): int
    {
        return $this->deliver($slug, $headers, $body, $pathSecret)->getStatusCode();
    }

    /**
     * The event rows of a sequence as `[status, reason]`, oldest first.
     *
     * @return list<array{string, string|null}>
     */
    protected function sequenceEvents(string $slug): array
    {
        return array_map(static fn (array $row): array => [(string) $row['status'], null === $row['reason'] ? null : (string) $row['reason']], $this->eventRows($slug));
    }

    protected function dbal(): Connection
    {
        /** @var Connection $connection */
        $connection = $this->client->getContainer()->get('doctrine.dbal.default_connection');

        return $connection;
    }

    private static function cleanUp(): void
    {
        TestDatabase::migrate(static::$kernel ?? static::bootKernel());
        if (null === static::$kernel) {
            static::bootKernel();
        }
        /** @var Connection $database */
        $database = static::getContainer()->get('doctrine.dbal.default_connection');
        TestDatabase::removeEndpoints($database, static::PREFIX);
        static::ensureKernelShutdown();
    }
}

// - revised 2026-12-03 (steps of the shared sequence runner FixtureSequenceTests)
// - revised 2026-12-05 (one start message on the transport per routed event)
// - revised 2026-12-08 (classifier fallback: classify message, route origin and stored attributes per row; classifier rows only with a classifier in the kernel)
