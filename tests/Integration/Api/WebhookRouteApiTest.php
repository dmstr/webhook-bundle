<?php

// file generated with AI assistance: Claude Code - 2026-12-03 18:42:09 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\Tests\Integration\Api;

use ApiPlatform\Symfony\Bundle\Test\ApiTestCase;
use Dmstr\Webhook\Entity\WebhookRoute;
use Dmstr\Webhook\Tests\Kernel\FilterAttributesTestAdapter;
use Dmstr\Webhook\Tests\Kernel\TestDatabase;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Contracts\HttpClient\ResponseInterface;

/**
 * The admin API of the webhook routes against the database (group
 * `database`): CRUD, the endpoint given as IRI on create and not changeable
 * afterwards, the collection filtered by endpoint and ordered by priority,
 * the permission gate (`webhook:route:manage`), the validation of the
 * filters against the attributes the endpoint's adapter declares (the
 * test adapter `test_filters`: `confidential` boolean, `noteable_type`
 * string, `project_id` integer), the name unique per endpoint, the audit
 * entries, and the routes removed with their endpoint.
 *
 * Endpoints carry the slug prefix {@see PREFIX} and are removed by SQL,
 * their routes by cascade, together with the audit entries of both
 * ({@see TestDatabase::removeEndpoints()}, portable between PostgreSQL and
 * MySQL).
 */
#[Group('database')]
final class WebhookRouteApiTest extends ApiTestCase
{
    protected static ?bool $alwaysBootKernel = true;

    private const string PREFIX = 'test-webhook-route-';
    private const string ENDPOINTS = '/api/admin/webhook_endpoints';
    private const string ROUTES = '/api/admin/webhook_routes';
    private const string SECRET = 'route-secret-0123456789abcdefghijklmnopq';

    protected function setUp(): void
    {
        self::cleanUp();
    }

    protected function tearDown(): void
    {
        self::cleanUp();
        parent::tearDown();
    }

    public function testCrud(): void
    {
        $endpoint = self::endpoint('crud');

        $created = self::request('POST', self::ROUTES, self::body($endpoint, 'mention') + [
            'eventType' => 'note',
            'agent' => '/api/agents/reviewer',
            'priority' => -5,
        ]);
        self::assertSame(201, $created->getStatusCode(), $created->getContent(false));
        $data = $created->toArray();
        self::assertSame($endpoint, $data['endpoint']);
        self::assertSame('mention', $data['name']);
        self::assertSame('note', $data['eventType']);
        self::assertSameMap(['noteable_type' => 'MergeRequest', 'project_id' => 42, 'confidential' => false], $data['filters']);
        self::assertSame('answer-mention', $data['processDefinitionKey']);
        self::assertSameMap(['language' => 'en', 'depth' => 2, 'dryRun' => true], $data['variables']);
        self::assertSame('/api/agents/reviewer', $data['agent']);
        self::assertSame(-5, $data['priority']);
        self::assertTrue($data['active']);
        self::assertNotEmpty($data['createdAt']);
        self::assertNotEmpty($data['updatedAt']);
        $id = (string) $data['id'];
        $iri = self::ROUTES.'/'.$id;
        self::assertSame($iri, $data['@id']);

        $item = self::request('GET', $iri);
        self::assertSame(200, $item->getStatusCode());
        self::assertSame('mention', $item->toArray()['name']);

        $list = self::request('GET', self::ROUTES.'?endpoint='.urlencode($endpoint));
        self::assertSame(200, $list->getStatusCode());
        self::assertSame([$iri], array_column($list->toArray()['hydra:member'], '@id'));

        // Maps are replaced as a whole; the endpoint cannot be changed.
        $other = self::endpoint('crud-other');
        $patched = self::request('PATCH', $iri, ['name' => 'mention-mr', 'filters' => ['project_id' => 7], 'variables' => [], 'eventType' => null, 'active' => false, 'endpoint' => $other]);
        self::assertSame(200, $patched->getStatusCode(), $patched->getContent(false));
        $data = $patched->toArray();
        self::assertSame('mention-mr', $data['name']);
        self::assertSameMap(['project_id' => 7], $data['filters']);
        self::assertSameMap([], $data['variables']);
        self::assertNull($data['eventType'] ?? null);
        self::assertFalse($data['active']);
        self::assertSame($endpoint, $data['endpoint']);
        self::assertSame(TestDatabase::uuid(self::dbal(), self::dbal()->fetchOne('SELECT endpoint_id FROM webhook_route WHERE id = ?', [$id], ['uuid'])), basename($endpoint));

        self::assertSame(204, self::request('DELETE', $iri)->getStatusCode());
        self::assertSame(404, self::request('GET', $iri)->getStatusCode());
        self::assertFalse(self::dbal()->fetchOne('SELECT 1 FROM webhook_route WHERE id = ?', [$id], ['uuid']));
    }

    public function testTheCollectionIsOrderedByPriorityAndFilteredByEndpoint(): void
    {
        $first = self::endpoint('order-first');
        $second = self::endpoint('order-second');
        foreach ([['later', 10], ['earlier', -1], ['middle', 0]] as [$name, $priority]) {
            self::route($first, $name, ['priority' => $priority]);
        }
        self::route($second, 'other');

        $members = self::request('GET', self::ROUTES.'?endpoint='.urlencode($first))->toArray()['hydra:member'];
        self::assertSame(['earlier', 'middle', 'later'], array_column($members, 'name'));

        $members = self::request('GET', self::ROUTES.'?endpoint='.urlencode($second).'&active=true')->toArray()['hydra:member'];
        self::assertSame(['other'], array_column($members, 'name'));
    }

    /**
     * @return iterable<string, array{array<string, string>, int}>
     */
    public static function gate(): iterable
    {
        yield 'anonymous' => [['X-Test-Auth' => 'anonymous'], 401];
        yield 'user' => [['X-Test-Roles' => 'ROLE_USER'], 403];
        yield 'editor' => [['X-Test-Roles' => 'ROLE_EDITOR'], 403];
        yield 'developer' => [['X-Test-Roles' => 'ROLE_DEVELOPER'], 403];
        yield 'webhook admin' => [['X-Test-Roles' => 'ROLE_WEBHOOK_ADMIN'], 200];
    }

    /**
     * @param array<string, string> $headers
     */
    #[DataProvider('gate')]
    public function testPermissionGate(array $headers, int $expected): void
    {
        $endpoint = self::endpoint('gate');
        $id = self::route($endpoint, 'gated');

        self::assertSame($expected, self::request('GET', self::ROUTES, null, $headers)->getStatusCode());
        self::assertSame($expected, self::request('GET', self::ROUTES.'/'.$id, null, $headers)->getStatusCode());
        if (200 !== $expected) {
            self::assertSame($expected, self::request('POST', self::ROUTES, self::body($endpoint, 'gate-post'), $headers)->getStatusCode());
            self::assertSame($expected, self::request('PATCH', self::ROUTES.'/'.$id, ['active' => false], $headers)->getStatusCode());
            self::assertSame($expected, self::request('DELETE', self::ROUTES.'/'.$id, null, $headers)->getStatusCode());
            self::assertTrue((bool) self::dbal()->fetchOne('SELECT active FROM webhook_route WHERE id = ?', [$id], ['uuid']));
            self::assertFalse(self::dbal()->fetchOne('SELECT 1 FROM webhook_route WHERE name = ?', ['gate-post']));
        }
    }

    /**
     * @return iterable<string, array{array<string, mixed>, string, string|null}>
     */
    public static function invalid(): iterable
    {
        yield 'undeclared attribute' => [['filters' => ['noteable_type' => 'Issue', 'labels' => 'bug']], 'filters[labels]', 'declared: confidential, noteable_type, project_id'];
        yield 'integer given as string' => [['filters' => ['project_id' => '42']], 'filters[project_id]', 'expects a value of the kind integer, not string'];
        yield 'boolean given as string' => [['filters' => ['confidential' => 'false']], 'filters[confidential]', 'expects a value of the kind boolean, not string'];
        yield 'string given as integer' => [['filters' => ['noteable_type' => 1]], 'filters[noteable_type]', 'expects a value of the kind string, not integer'];
        yield 'filter name not snake case' => [['filters' => ['NoteableType' => 'Issue']], 'filters', null];
        yield 'variable name with a dash' => [['variables' => ['dry-run' => true]], 'variables', null];
        yield 'missing endpoint' => [['endpoint' => null], 'endpoint', null];
        yield 'missing name' => [['name' => null], 'name', null];
        yield 'missing process definition key' => [['processDefinitionKey' => null], 'processDefinitionKey', null];
        yield 'priority out of range' => [['priority' => WebhookRoute::MAX_PRIORITY + 1], 'priority', null];
    }

    /**
     * @param array<string, mixed> $override null leaves the field out
     */
    #[DataProvider('invalid')]
    public function testValidation(array $override, string $path, ?string $message): void
    {
        $endpoint = self::endpoint('invalid');
        $body = array_filter($override + self::body($endpoint, 'invalid'), static fn (mixed $value): bool => null !== $value);

        $response = self::request('POST', self::ROUTES, $body);

        self::assertSame(422, $response->getStatusCode(), $response->getContent(false));
        $violations = self::violations($response);
        self::assertArrayHasKey($path, $violations, $response->getContent(false));
        if (null !== $message) {
            self::assertStringContainsString($message, $violations[$path]);
        }
        self::assertSame(0, self::routeCount($endpoint));
    }

    public function testFiltersNeedAnAdapterThatDeclaresThem(): void
    {
        $passthrough = self::endpoint('passthrough', 'passthrough');

        $rejected = self::request('POST', self::ROUTES, self::body($passthrough, 'rule'));
        self::assertSame(422, $rejected->getStatusCode(), $rejected->getContent(false));
        $violations = self::violations($rejected);
        self::assertArrayHasKey('filters[project_id]', $violations);
        self::assertStringContainsString('declared: none', $violations['filters[project_id]']);

        $accepted = self::request('POST', self::ROUTES, ['filters' => []] + self::body($passthrough, 'rule'));
        self::assertSame(201, $accepted->getStatusCode(), $accepted->getContent(false));

        // An endpoint whose source type is no longer an enabled adapter.
        self::dbal()->executeStatement('UPDATE webhook_endpoint SET source_type = ? WHERE slug = ?', ['not_enabled', self::PREFIX.'passthrough']);
        $unknown = self::request('PATCH', self::ROUTES.'/'.$accepted->toArray()['id'], ['filters' => ['project_id' => 42]]);
        self::assertSame(422, $unknown->getStatusCode(), $unknown->getContent(false));
        self::assertStringContainsString('"not_enabled"', self::violations($unknown)['filters'] ?? '');
    }

    public function testARejectedPatchChangesNothing(): void
    {
        $endpoint = self::endpoint('patch');
        $id = self::route($endpoint, 'rule');

        $response = self::request('PATCH', self::ROUTES.'/'.$id, ['name' => 'renamed', 'filters' => ['labels' => 'bug']]);

        self::assertSame(422, $response->getStatusCode(), $response->getContent(false));
        self::assertArrayHasKey('filters[labels]', self::violations($response));
        $row = self::dbal()->fetchAssociative('SELECT name, filters FROM webhook_route WHERE id = ?', [$id], ['uuid']);
        self::assertIsArray($row);
        self::assertSame('rule', $row['name']);
        self::assertSameMap(['noteable_type' => 'MergeRequest', 'project_id' => 42, 'confidential' => false], json_decode((string) $row['filters'], true, 512, \JSON_THROW_ON_ERROR));
    }

    public function testTheNameIsUniquePerEndpoint(): void
    {
        $first = self::endpoint('unique-first');
        $second = self::endpoint('unique-second');
        self::route($first, 'mention');

        $duplicate = self::request('POST', self::ROUTES, self::body($first, 'mention'));
        self::assertSame(422, $duplicate->getStatusCode(), $duplicate->getContent(false));
        self::assertSame('The endpoint already has a route with this name.', self::violations($duplicate)['name'] ?? null);

        $elsewhere = self::request('POST', self::ROUTES, self::body($second, 'mention'));
        self::assertSame(201, $elsewhere->getStatusCode(), $elsewhere->getContent(false));
        self::assertSame(1, self::routeCount($first));
        self::assertSame(1, self::routeCount($second));
    }

    public function testChangesAreAudited(): void
    {
        $endpoint = self::endpoint('audit');
        $id = self::route($endpoint, 'audited');
        self::assertSame(200, self::request('PATCH', self::ROUTES.'/'.$id, ['name' => 'audited-renamed', 'variables' => ['language' => 'de']])->getStatusCode());
        self::assertSame(204, self::request('DELETE', self::ROUTES.'/'.$id)->getStatusCode());

        $entries = self::dbal()->fetchAllAssociative(
            'SELECT action, username, data FROM dmstr_log_entries WHERE object_class = ? AND object_id = ? ORDER BY version',
            [WebhookRoute::class, $id],
        );

        self::assertSame(['create', 'update', 'remove'], array_column($entries, 'action'));
        foreach ($entries as $entry) {
            self::assertSame('test-admin', $entry['username']);
        }
        $created = (string) $entries[0]['data'];
        foreach (['audited', 'noteable_type', 'MergeRequest', 'answer-mention', 'language'] as $expected) {
            self::assertStringContainsString($expected, $created);
        }
        self::assertStringContainsString('audited-renamed', (string) $entries[1]['data']);
        self::assertStringContainsString('"de"', (string) $entries[1]['data']);
    }

    public function testDeletingTheEndpointRemovesItsRoutes(): void
    {
        $endpoint = self::endpoint('cascade');
        $first = self::route($endpoint, 'first');
        self::route($endpoint, 'second');
        self::assertSame(2, self::routeCount($endpoint));

        self::assertSame(204, self::request('DELETE', $endpoint)->getStatusCode());

        self::assertSame(0, self::routeCount($endpoint));
        self::assertSame(404, self::request('GET', self::ROUTES.'/'.$first)->getStatusCode());
    }

    /**
     * A valid route body: filters on all three test attributes, variables
     * of all three kinds.
     *
     * @return array<string, mixed>
     */
    private static function body(string $endpoint, string $name): array
    {
        return [
            'endpoint' => $endpoint,
            'name' => $name,
            'filters' => ['noteable_type' => 'MergeRequest', 'project_id' => 42, 'confidential' => false],
            'processDefinitionKey' => 'answer-mention',
            'variables' => ['language' => 'en', 'depth' => 2, 'dryRun' => true],
        ];
    }

    /** An endpoint created through the API; its IRI. */
    private static function endpoint(string $slug, string $sourceType = FilterAttributesTestAdapter::SOURCE): string
    {
        $response = self::request('POST', self::ENDPOINTS, ['slug' => self::PREFIX.$slug, 'sourceType' => $sourceType, 'mode' => 'process', 'secret' => self::SECRET]);
        self::assertSame(201, $response->getStatusCode(), $response->getContent(false));

        return (string) $response->toArray()['@id'];
    }

    /**
     * A route created through the API; its id.
     *
     * @param array<string, mixed> $fields
     */
    private static function route(string $endpoint, string $name, array $fields = []): string
    {
        $response = self::request('POST', self::ROUTES, $fields + self::body($endpoint, $name));
        self::assertSame(201, $response->getStatusCode(), $response->getContent(false));

        return (string) $response->toArray()['id'];
    }

    /** The number of route rows of the endpoint with this IRI. */
    private static function routeCount(string $endpoint): int
    {
        return (int) self::dbal()->fetchOne('SELECT count(*) FROM webhook_route WHERE endpoint_id = ?', [basename($endpoint)], ['uuid']);
    }

    /**
     * The same entries with identical values (strict), in any key order:
     * MySQL stores a JSON object with its keys sorted (by length, then
     * bytes), and the response of a write is serialized from the entity
     * refreshed after the flush, so even POST answers in that order;
     * PostgreSQL `json` keeps the order sent. Key order of `filters` and
     * `variables` carries no meaning.
     *
     * @param array<string, mixed> $expected
     */
    private static function assertSameMap(array $expected, mixed $actual): void
    {
        self::assertIsArray($actual);
        ksort($expected);
        ksort($actual);
        self::assertSame($expected, $actual);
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

    /**
     * @return array<string, string> message by property path
     */
    private static function violations(ResponseInterface $response): array
    {
        return array_column($response->toArray(false)['violations'] ?? [], 'message', 'propertyPath');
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
        // Routes go with their endpoint (ON DELETE CASCADE); also the audit
        // entries of endpoints and routes deleted through the API.
        TestDatabase::removeEndpoints(self::dbal(), self::PREFIX);
        static::ensureKernelShutdown();
    }
}

// - revised 2026-12-03 (filters and variables compared independent of key order: MySQL JSON)
// - revised 2026-12-03 (a source that is never enabled for the disabled-adapter case, gitlab is a shipped adapter now)
