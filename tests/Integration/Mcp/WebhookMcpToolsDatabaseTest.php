<?php

// file generated with AI assistance: Claude Code - 2026-12-14 11:38:39 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\Tests\Integration\Mcp;

use Dmstr\ApiConfiguration\Entity\ApiConfiguration;
use Dmstr\Webhook\Entity\WebhookEvent;
use Dmstr\Webhook\Mcp\WebhookMcpTools;
use Dmstr\Webhook\Tests\Kernel\TestDatabase;
use Dmstr\Webhook\Tests\Kernel\TestHeaderAuthenticator;
use Dmstr\Webhook\Tests\Kernel\TestKernel;
use Dmstr\Webhook\Tests\Kernel\TestRoles;
use Dmstr\Webhook\Tests\Support\McpSession;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Uid\Uuid;

/**
 * The four MCP tools of the bundle ({@see WebhookMcpTools}) through the MCP
 * server of the test kernel ({@see TestKernel::ENV_MCP}), against the
 * database (group `database`): `tools/list` and `tools/call` over the
 * Streamable HTTP transport, as an MCP client calls them.
 *
 * Fixtures: one endpoint created through the REST API with a unique secret
 * marker (at least 32 characters) as its secret, unique markers in its IP
 * allowlist and allowed actor ids, and both connections set to an API
 * configuration whose name is a marker; its events carry a unique payload
 * marker and a note text marker in the raw payload. The complete JSON-RPC
 * response of every request, success and error alike, is scanned for every
 * marker, and the data of the fixtures (every column of the endpoints and
 * events, the row counts, the audit entries) is the same before and after
 * every call.
 *
 * The endpoints carry the slug prefix {@see self::PREFIX}; their events go
 * with them (ON DELETE CASCADE).
 */
#[Group('database')]
final class WebhookMcpToolsDatabaseTest extends WebTestCase
{
    private const string PREFIX = 'test-mcp-tools-';
    private const string ENDPOINTS = '/api/admin/webhook_endpoints';
    private const string EVENTS = '/api/admin/webhook_events';

    /** The argument names of each tool, as its input schema lists them. */
    private const array ARGUMENTS = [
        WebhookMcpTools::ENDPOINT_LIST => ['active', 'page', 'slug', 'sourceType'],
        WebhookMcpTools::ENDPOINT_GET => ['id'],
        WebhookMcpTools::EVENT_LIST => ['dedupeKey', 'endpoint', 'page', 'status', 'type'],
        WebhookMcpTools::EVENT_GET => ['id'],
    ];

    /** Every field of an endpoint in a tool result, in this order. */
    private const array ENDPOINT_FIELDS = ['id', 'slug', 'sourceType', 'mode', 'active', 'actorId', 'actorHandle', 'actorRateLimit', 'flowableConnectionId', 'replyConnectionId', 'classifierAgent', 'classifierRateLimit', 'bodyCap', 'rateLimit', 'secretChangedAt', 'createdAt', 'updatedAt'];

    /** Every field of an event in the list, in this order; the detail adds `attributes`. */
    private const array EVENT_FIELDS = ['id', 'endpointId', 'endpointSlug', 'source', 'type', 'time', 'status', 'reason', 'dedupeKey', 'route', 'routeOrigin', 'processInstanceId', 'replyReference', 'startClaimedAt', 'classifyClaimedAt', 'answerClaimedAt', 'answerAttempts', 'projectKind', 'projectId', 'targetKind', 'targetId', 'noteKind', 'noteId', 'discussionKind', 'discussionId', 'error', 'receivedAt'];

    private KernelBrowser $client;

    /** The secret of the endpoint: 16 + 32 characters, unique per test. */
    private string $secretMarker;

    /** In the raw payload of every event, unique per test. */
    private string $payloadMarker;

    /** The note text in the raw payload, unique per test. */
    private string $noteMarker;

    /** The entries of the endpoint's IP allowlist and allowed actor ids, and the connection name. */
    private string $ipMarker;
    private string $actorMarker;
    private string $connectionMarker;

    private string $endpointId;
    private string $connectionId;
    private string $routedEventId;
    private string $receivedEventId;

    protected function setUp(): void
    {
        $this->client = static::createClient(['environment' => TestKernel::ENV_MCP]);
        TestDatabase::migrate(self::$kernel);
        TestDatabase::removeEndpoints($this->dbal(), self::PREFIX);

        $this->secretMarker = 'mcpSecretMarker_'.bin2hex(random_bytes(16));
        $this->payloadMarker = 'mcp-payload-marker-'.bin2hex(random_bytes(8));
        $this->noteMarker = 'mcp-note-text-marker-'.bin2hex(random_bytes(8));
        // A documentation address (RFC 5737) with a random last octet.
        $this->ipMarker = '203.0.113.'.random_int(1, 254);
        $this->actorMarker = 'mcp-actor-marker-'.bin2hex(random_bytes(8));
        $this->connectionMarker = self::PREFIX.'connection-'.bin2hex(random_bytes(8));

        $connection = new ApiConfiguration()
            ->setName($this->connectionMarker)
            ->setConfigJson(['type' => 'gitlab', 'endpoint_type' => 'rest', 'base_url' => 'https://gitlab.example.com', 'token' => 'mcp-connection-token-'.bin2hex(random_bytes(8))])
            ->setActive(true);
        $entityManager = static::getContainer()->get('doctrine.orm.entity_manager');
        self::assertInstanceOf(EntityManagerInterface::class, $entityManager);
        $entityManager->persist($connection);
        $entityManager->flush();
        $this->connectionId = $connection->getId()->toRfc4122();

        $this->endpointId = $this->createEndpoint('main', [
            'actorId' => '4711',
            'actorHandle' => 'review-bot',
            'flowableConnection' => '/api/admin/api_configurations/'.$this->connectionId,
            'replyConnection' => '/api/admin/api_configurations/'.$this->connectionId,
            'classifierAgent' => 'triage',
            'bodyCap' => 65536,
            'rateLimit' => 30,
        ]);

        $payload = json_encode(['marker' => $this->payloadMarker, 'object_attributes' => ['note' => $this->noteMarker]], \JSON_THROW_ON_ERROR);
        $this->receivedEventId = TestDatabase::insertEvent($this->dbal(), $this->endpointId, 'delivery-received', $payload);
        $this->routedEventId = TestDatabase::insertEvent($this->dbal(), $this->endpointId, 'delivery-routed', $payload);
        $this->dbal()->update(WebhookEvent::TABLE, [
            'status' => WebhookEvent::STATUS_STARTED,
            'reason' => 'answer_pending',
            'route' => '0193b2a4-8a8e-7c39-9d3a-5f0c2b1e4d77',
            'route_origin' => WebhookEvent::ROUTE_ORIGIN_CLASSIFIER,
            'process_instance_id' => 'pi-1234',
            'reply_reference' => 'note:991',
            'answer_attempts' => 1,
            'project_kind' => 'project',
            'project_id' => '17',
            'target_kind' => 'merge_request',
            'target_id' => '5',
            'note_kind' => 'note',
            'note_id' => '991',
            'error' => 'reply_failed',
            'attributes' => ['label' => 'bug', 'draft' => false],
            // One second later, so the order of the list is defined.
            'received_at' => new \DateTimeImmutable('+1 second'),
        ], ['id' => Uuid::fromString($this->routedEventId)], ['id' => 'uuid', 'attributes' => Types::JSON, 'received_at' => Types::DATETIMETZ_IMMUTABLE]);
    }

    protected function tearDown(): void
    {
        TestDatabase::removeEndpoints($this->dbal(), self::PREFIX);
        $this->dbal()->executeStatement('DELETE FROM dmstr_api_configuration WHERE name LIKE ?', [self::PREFIX.'%']);
        parent::tearDown();
    }

    public function testToolsListShowsTheFourToolsAsReadOnly(): void
    {
        $session = McpSession::open($this->client, [TestRoles::MCP_READER]);
        $response = $session->listTools();
        $this->assertNoMarker($session->lastBody);

        $tools = [];
        foreach ($response['result']['tools'] ?? [] as $tool) {
            $tools[$tool['name']] = $tool;
        }
        ksort($tools);
        $expected = WebhookMcpTools::ALL;
        sort($expected);
        self::assertSame($expected, array_keys($tools), $session->lastBody);

        foreach ($tools as $name => $tool) {
            self::assertTrue($tool['annotations']['readOnlyHint'] ?? null, $name);
            self::assertFalse($tool['annotations']['destructiveHint'] ?? null, $name);
            self::assertTrue($tool['annotations']['idempotentHint'] ?? null, $name);
            $arguments = array_keys($tool['inputSchema']['properties'] ?? []);
            sort($arguments);
            self::assertSame(self::ARGUMENTS[$name], $arguments, $name);
            // No field for the secret, the allowlists or the payload in the
            // advertised result.
            $schema = json_encode($tool['outputSchema'] ?? [], \JSON_THROW_ON_ERROR);
            foreach (['"secret"', '"ipAllowlist"', '"allowedActorIds"', '"payload"', '"flowableConnection"', '"replyConnection"'] as $field) {
                self::assertStringNotContainsString($field, $schema, $name);
            }
        }
        self::assertSame(['id'], $tools[WebhookMcpTools::EVENT_GET]['inputSchema']['required'] ?? null);
        self::assertSame(['id'], $tools[WebhookMcpTools::ENDPOINT_GET]['inputSchema']['required'] ?? null);
    }

    /**
     * @return iterable<string, array{list<string>}>
     */
    public static function rolesWithoutTheToolPermission(): iterable
    {
        yield 'webhook:event:read only' => [[TestRoles::EVENT_READER]];
        yield 'webhook:endpoint:manage only' => [[TestRoles::ENDPOINT_MANAGER]];
        yield 'no webhook permission' => [[TestRoles::USER]];
    }

    /**
     * @param list<string> $roles
     */
    #[DataProvider('rolesWithoutTheToolPermission')]
    public function testWithoutThePermissionNoToolIsListedOrCallable(array $roles): void
    {
        $before = $this->snapshot();
        $session = McpSession::open($this->client, $roles);

        $listed = array_column($session->listTools()['result']['tools'] ?? [], 'name');
        self::assertSame([], array_values(array_intersect(WebhookMcpTools::ALL, $listed)), $session->lastBody);
        $this->assertNoMarker($session->lastBody);

        foreach ($this->validCalls() as $label => [$tool, $arguments]) {
            $response = $session->callTool($tool, $arguments);
            self::assertTrue(McpSession::failed($response), $label.': '.$session->lastBody);
            self::assertStringContainsString('Access Denied', $session->lastBody, $label);
            $this->assertNoMarker($session->lastBody);
        }
        self::assertSame($before, $this->snapshot());
    }

    public function testEveryToolSucceedsWithThePermissionAloneAndChangesNothing(): void
    {
        $before = $this->snapshot();
        $session = McpSession::open($this->client, [TestRoles::MCP_READER]);

        foreach ($this->validCalls() as $label => [$tool, $arguments]) {
            $response = $session->callTool($tool, $arguments);
            McpSession::structured($response);
            $this->assertNoMarker($session->lastBody);
            self::assertSame($before, $this->snapshot(), $label);
        }
    }

    public function testTheEndpointToolsOmitTheSecretTheAllowlistsAndTheConnections(): void
    {
        $session = McpSession::open($this->client, [TestRoles::MCP_READER]);

        $endpoint = McpSession::structured($session->callTool(WebhookMcpTools::ENDPOINT_GET, ['id' => $this->endpointId]));
        $this->assertNoMarker($session->lastBody);
        self::assertSame(self::ENDPOINT_FIELDS, array_keys($endpoint));
        self::assertSame($this->endpointId, $endpoint['id']);
        self::assertSame(self::PREFIX.'main', $endpoint['slug']);
        self::assertSame('passthrough', $endpoint['sourceType']);
        self::assertSame('process', $endpoint['mode']);
        self::assertTrue($endpoint['active']);
        self::assertSame('4711', $endpoint['actorId']);
        self::assertSame('review-bot', $endpoint['actorHandle']);
        self::assertSame($this->connectionId, $endpoint['flowableConnectionId']);
        self::assertSame($this->connectionId, $endpoint['replyConnectionId']);
        self::assertSame('triage', $endpoint['classifierAgent']);
        self::assertSame(65536, $endpoint['bodyCap']);
        self::assertSame(30, $endpoint['rateLimit']);
        self::assertNotNull($endpoint['secretChangedAt']);
        // Not even the mask.
        self::assertStringNotContainsString('********', $session->lastBody);

        $list = McpSession::structured($session->callTool(WebhookMcpTools::ENDPOINT_LIST, ['slug' => self::PREFIX.'main']));
        self::assertSame([$endpoint], $list['items']);
        self::assertSame(['items', 'page', 'itemsPerPage', 'hasMore'], array_keys($list));
        self::assertStringNotContainsString('********', $session->lastBody);
        $this->assertNoMarker($session->lastBody);
    }

    public function testTheEventToolsGiveTheReadFieldsAndTheAttributesInTheDetailOnly(): void
    {
        $session = McpSession::open($this->client, [TestRoles::MCP_READER]);

        $list = McpSession::structured($session->callTool(WebhookMcpTools::EVENT_LIST, ['endpoint' => $this->endpointId]));
        $this->assertNoMarker($session->lastBody);
        self::assertSame([$this->routedEventId, $this->receivedEventId], array_column($list['items'], 'id'));
        foreach ($list['items'] as $item) {
            self::assertSame(self::EVENT_FIELDS, array_keys($item));
        }

        $event = McpSession::structured($session->callTool(WebhookMcpTools::EVENT_GET, ['id' => $this->routedEventId]));
        $this->assertNoMarker($session->lastBody);
        self::assertSame([...self::EVENT_FIELDS, 'attributes'], array_keys($event));
        self::assertSame($list['items'][0], array_diff_key($event, ['attributes' => true]));
        self::assertSame($this->endpointId, $event['endpointId']);
        self::assertSame(self::PREFIX.'main', $event['endpointSlug']);
        self::assertSame('started', $event['status']);
        self::assertSame('answer_pending', $event['reason']);
        self::assertSame('0193b2a4-8a8e-7c39-9d3a-5f0c2b1e4d77', $event['route']);
        self::assertSame('classifier', $event['routeOrigin']);
        self::assertSame('pi-1234', $event['processInstanceId']);
        self::assertSame('note:991', $event['replyReference']);
        self::assertSame(1, $event['answerAttempts']);
        self::assertSame(['merge_request', '5'], [$event['targetKind'], $event['targetId']]);
        self::assertSame('reply_failed', $event['error']);
        self::assertSame('delivery-routed', $event['dedupeKey']);
        // MySQL returns the keys of a JSON column in its own order.
        $attributes = $event['attributes'];
        self::assertIsArray($attributes);
        ksort($attributes);
        self::assertSame(['draft' => false, 'label' => 'bug'], $attributes);

        $received = McpSession::structured($session->callTool(WebhookMcpTools::EVENT_GET, ['id' => $this->receivedEventId]));
        self::assertNull($received['attributes']);
        self::assertSame('received', $received['status']);
    }

    public function testTheListFiltersMeanWhatTheRestFiltersMean(): void
    {
        $other = $this->createEndpoint('other', []);
        TestDatabase::insertEvent($this->dbal(), $other, 'delivery-routed');
        $session = McpSession::open($this->client, [TestRoles::MCP_READER]);

        $cases = [
            'endpoint' => [['endpoint' => $this->endpointId], 'endpoint='.self::ENDPOINTS.'/'.$this->endpointId],
            'endpoint and status' => [['endpoint' => $this->endpointId, 'status' => 'started'], 'endpoint='.self::ENDPOINTS.'/'.$this->endpointId.'&status=started'],
            'dedupe key' => [['dedupeKey' => 'delivery-routed'], 'dedupeKey=delivery-routed'],
            'type and status' => [['type' => 'webhook.passthrough', 'status' => 'received', 'endpoint' => $other], 'type=webhook.passthrough&status=received&endpoint='.self::ENDPOINTS.'/'.$other],
        ];
        foreach ($cases as $label => [$arguments, $query]) {
            $tool = array_column(McpSession::structured($session->callTool(WebhookMcpTools::EVENT_LIST, $arguments))['items'], 'id');
            $rest = array_map(static fn (string $iri): string => basename($iri), array_column($this->rest(self::EVENTS.'?'.$query), '@id'));
            self::assertNotSame([], $tool, $label);
            self::assertSame($rest, $tool, $label);
        }

        $endpointCases = [
            'slug' => [['slug' => self::PREFIX.'other'], 'slug='.self::PREFIX.'other'],
            'source type and active' => [['sourceType' => 'passthrough', 'active' => true, 'slug' => self::PREFIX.'main'], 'sourceType=passthrough&active=true&slug='.self::PREFIX.'main'],
        ];
        foreach ($endpointCases as $label => [$arguments, $query]) {
            $tool = array_column(McpSession::structured($session->callTool(WebhookMcpTools::ENDPOINT_LIST, $arguments))['items'], 'id');
            $rest = array_column($this->rest(self::ENDPOINTS.'?'.$query), 'id');
            self::assertNotSame([], $tool, $label);
            self::assertSame($rest, $tool, $label);
        }
        $inactive = McpSession::structured($session->callTool(WebhookMcpTools::ENDPOINT_LIST, ['active' => false, 'slug' => self::PREFIX.'main']));
        self::assertSame([], $inactive['items']);
    }

    public function testEachListIsCappedAtFifteenPerPage(): void
    {
        $many = $this->createEndpoint('many', []);
        for ($i = 0; $i < 16; ++$i) {
            TestDatabase::insertEvent($this->dbal(), $many, 'delivery-'.$i);
        }
        for ($i = 0; $i < 15; ++$i) {
            $this->createEndpoint('page-'.str_pad((string) $i, 2, '0', \STR_PAD_LEFT), []);
        }
        $session = McpSession::open($this->client, [TestRoles::MCP_READER]);

        $first = McpSession::structured($session->callTool(WebhookMcpTools::EVENT_LIST, ['endpoint' => $many]));
        self::assertCount(WebhookMcpTools::EVENT_LIST_CAP, $first['items']);
        self::assertSame([1, 15, true], [$first['page'], $first['itemsPerPage'], $first['hasMore']]);
        $second = McpSession::structured($session->callTool(WebhookMcpTools::EVENT_LIST, ['endpoint' => $many, 'page' => 2]));
        self::assertCount(1, $second['items']);
        self::assertSame([2, false], [$second['page'], $second['hasMore']]);
        self::assertSame([], array_values(array_intersect(array_column($first['items'], 'id'), array_column($second['items'], 'id'))));

        // 18 endpoints with the prefix (main, many and 15 pages, sorted
        // before "test-mcp-tools-p..."): the first page holds 15.
        $endpoints = McpSession::structured($session->callTool(WebhookMcpTools::ENDPOINT_LIST, ['sourceType' => 'passthrough']));
        self::assertCount(WebhookMcpTools::ENDPOINT_LIST_CAP, $endpoints['items']);
        self::assertTrue($endpoints['hasMore']);
    }

    /**
     * @return iterable<string, array{string, array<string, mixed>}>
     */
    public static function invalidCalls(): iterable
    {
        yield 'event list: unknown status' => [WebhookMcpTools::EVENT_LIST, ['status' => '{payload}']];
        yield 'event list: endpoint not a UUID' => [WebhookMcpTools::EVENT_LIST, ['endpoint' => '{secret}']];
        yield 'event list: type not a string' => [WebhookMcpTools::EVENT_LIST, ['type' => ['{payload}']]];
        yield 'event list: page 0' => [WebhookMcpTools::EVENT_LIST, ['page' => 0]];
        yield 'event list: unknown argument named like the payload' => [WebhookMcpTools::EVENT_LIST, ['{payload}' => 1]];
        yield 'event get: no id' => [WebhookMcpTools::EVENT_GET, []];
        yield 'event get: id not a UUID' => [WebhookMcpTools::EVENT_GET, ['id' => '{payload}']];
        yield 'event get: unknown id' => [WebhookMcpTools::EVENT_GET, ['id' => '00000000-0000-4000-8000-000000000000']];
        yield 'endpoint list: active not a boolean' => [WebhookMcpTools::ENDPOINT_LIST, ['active' => '{secret}']];
        yield 'endpoint list: slug too long' => [WebhookMcpTools::ENDPOINT_LIST, ['slug' => str_repeat('a', 101)]];
        yield 'endpoint get: id not a UUID' => [WebhookMcpTools::ENDPOINT_GET, ['id' => '{secret}']];
        yield 'endpoint get: unknown id' => [WebhookMcpTools::ENDPOINT_GET, ['id' => '00000000-0000-4000-8000-000000000000']];
        yield 'unknown tool' => ['webhook_event_payload', ['id' => '{event}']];
    }

    /**
     * Argument values with `{payload}` and `{secret}` are replaced by the
     * markers and `{event}` by the id of an event: an error must not repeat
     * what the caller sent.
     *
     * @param array<string, mixed> $arguments
     */
    #[DataProvider('invalidCalls')]
    public function testAnInvalidCallFailsWithoutAMarker(string $tool, array $arguments): void
    {
        $before = $this->snapshot();
        $session = McpSession::open($this->client, [TestRoles::MCP_READER]);

        $response = $session->callTool($tool, $this->withMarkers($arguments));

        self::assertTrue(McpSession::failed($response), $session->lastBody);
        $this->assertNoMarker($session->lastBody);
        self::assertSame($before, $this->snapshot());
    }

    /**
     * @return iterable<string, array{string, array<string, mixed>}>
     */
    public static function writeAttempts(): iterable
    {
        yield 'event get with status and error' => [WebhookMcpTools::EVENT_GET, ['id' => '{event}', 'status' => 'failed', 'error' => 'overwritten', 'payload' => 'overwritten']];
        yield 'event list with a route' => [WebhookMcpTools::EVENT_LIST, ['endpoint' => '{endpoint}', 'route' => 'overwritten', 'processInstanceId' => 'overwritten']];
        yield 'endpoint get with a new secret' => [WebhookMcpTools::ENDPOINT_GET, ['id' => '{endpoint}', 'secret' => 'mcpSecretOverwrite_0123456789abcdef0123456789abcdef', 'active' => false]];
        yield 'endpoint list with an allowlist' => [WebhookMcpTools::ENDPOINT_LIST, ['slug' => 'overwritten', 'ipAllowlist' => [], 'allowedActorIds' => ['1']]];
    }

    /**
     * Arguments that would set fields of an endpoint or event are refused,
     * and nothing changes.
     *
     * @param array<string, mixed> $arguments
     */
    #[DataProvider('writeAttempts')]
    public function testAWriteAttemptChangesNothing(string $tool, array $arguments): void
    {
        $before = $this->snapshot();
        $session = McpSession::open($this->client, [TestRoles::WEBHOOK_ADMIN]);

        $response = $session->callTool($tool, $this->withMarkers($arguments));

        self::assertTrue(McpSession::failed($response), $session->lastBody);
        $this->assertNoMarker($session->lastBody);
        self::assertSame($before, $this->snapshot());
    }

    public function testAnAnonymousRequestIsRejected(): void
    {
        $this->client->request('POST', TestKernel::MCP_PATH, server: [
            'HTTP_ACCEPT' => 'application/json, text/event-stream',
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_TEST_AUTH' => TestHeaderAuthenticator::ANONYMOUS,
        ], content: json_encode(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list', 'params' => new \stdClass()], \JSON_THROW_ON_ERROR));

        self::assertSame(401, $this->client->getResponse()->getStatusCode());
        $this->assertNoMarker((string) $this->client->getResponse()->getContent());
    }

    /**
     * A successful call of every tool.
     *
     * @return array<string, array{string, array<string, mixed>}>
     */
    private function validCalls(): array
    {
        return [
            'endpoint list' => [WebhookMcpTools::ENDPOINT_LIST, []],
            'endpoint list filtered' => [WebhookMcpTools::ENDPOINT_LIST, ['slug' => self::PREFIX.'main', 'sourceType' => 'passthrough', 'active' => true, 'page' => 1]],
            'endpoint get' => [WebhookMcpTools::ENDPOINT_GET, ['id' => $this->endpointId]],
            'event list' => [WebhookMcpTools::EVENT_LIST, []],
            'event list filtered' => [WebhookMcpTools::EVENT_LIST, ['endpoint' => $this->endpointId, 'status' => 'started', 'type' => 'webhook.passthrough', 'dedupeKey' => 'delivery-routed', 'page' => 1]],
            'event get' => [WebhookMcpTools::EVENT_GET, ['id' => $this->routedEventId]],
            'event get without attributes' => [WebhookMcpTools::EVENT_GET, ['id' => $this->receivedEventId]],
        ];
    }

    /**
     * @param array<string, mixed> $arguments
     *
     * @return array<string, mixed>
     */
    private function withMarkers(array $arguments): array
    {
        $replace = ['{payload}' => $this->payloadMarker, '{secret}' => $this->secretMarker, '{event}' => $this->routedEventId, '{endpoint}' => $this->endpointId];
        $result = [];
        foreach ($arguments as $name => $value) {
            $value = \is_string($value) ? strtr($value, $replace) : (\is_array($value) ? array_map(static fn (mixed $entry): mixed => \is_string($entry) ? strtr($entry, $replace) : $entry, $value) : $value);
            $result[strtr((string) $name, $replace)] = $value;
        }

        return $result;
    }

    private function assertNoMarker(string $body): void
    {
        foreach ([$this->secretMarker, $this->payloadMarker, $this->noteMarker, $this->ipMarker, $this->actorMarker, $this->connectionMarker] as $marker) {
            self::assertStringNotContainsString($marker, $body);
        }
        // Also not JSON-escaped (a slash or a non-ASCII character would differ).
        self::assertStringNotContainsString('mcpSecretMarker_', $body);
        self::assertStringNotContainsString('mcp-payload-marker-', $body);
    }

    /**
     * Every column of the endpoints and events of the fixtures, the row
     * counts of the tables the tests write and the audit entries, so a
     * test sees any write.
     *
     * @return array<string, mixed>
     */
    private function snapshot(): array
    {
        $dbal = $this->dbal();
        $snapshot = [
            'endpoints' => $dbal->fetchAllAssociative('SELECT * FROM webhook_endpoint WHERE slug LIKE ? ORDER BY slug', [self::PREFIX.'%']),
            'events' => $dbal->fetchAllAssociative('SELECT e.* FROM webhook_event e JOIN webhook_endpoint ep ON ep.id = e.endpoint_id WHERE ep.slug LIKE ? ORDER BY e.dedupe_key, e.received_at', [self::PREFIX.'%']),
            'audit' => $dbal->fetchAllAssociative('SELECT * FROM dmstr_log_entries ORDER BY id'),
        ];
        foreach (TestDatabase::TABLES as $table) {
            $snapshot['count '.$table] = (int) $dbal->fetchOne('SELECT count(*) FROM '.$table);
        }
        return $snapshot;
    }

    /**
     * The members of a REST list as the admin.
     *
     * @return list<array<string, mixed>>
     */
    private function rest(string $uri): array
    {
        $this->client->request('GET', $uri, server: ['HTTP_ACCEPT' => 'application/ld+json']);
        $response = $this->client->getResponse();
        self::assertSame(200, $response->getStatusCode(), (string) $response->getContent());
        $data = json_decode((string) $response->getContent(), true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($data);

        return $data['hydra:member'];
    }

    /**
     * An endpoint created through the REST API as the admin, with the
     * markers as secret, IP allowlist and allowed actor ids; its id.
     *
     * @param array<string, mixed> $fields
     */
    private function createEndpoint(string $slug, array $fields): string
    {
        $this->client->request('POST', self::ENDPOINTS, server: [
            'HTTP_ACCEPT' => 'application/ld+json',
            'CONTENT_TYPE' => 'application/ld+json',
        ], content: json_encode([
            'slug' => self::PREFIX.$slug,
            'sourceType' => 'passthrough',
            'mode' => 'process',
            'secret' => $this->secretMarker,
            'ipAllowlist' => [$this->ipMarker],
            'allowedActorIds' => [$this->actorMarker],
        ] + $fields, \JSON_THROW_ON_ERROR));
        $response = $this->client->getResponse();
        self::assertSame(201, $response->getStatusCode(), (string) $response->getContent());
        $data = json_decode((string) $response->getContent(), true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($data);

        return (string) $data['id'];
    }

    private function dbal(): Connection
    {
        return TestDatabase::connection(self::$kernel ?? throw new \LogicException('No kernel.'));
    }
}
