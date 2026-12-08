<?php

// file generated with AI assistance: Claude Code - 2026-11-30 21:46:11 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\Tests\Integration\Api;

use ApiPlatform\Symfony\Bundle\Test\ApiTestCase;
use Dmstr\Webhook\Entity\WebhookEndpoint;
use Dmstr\Webhook\Secret\WebhookEndpointSecrets;
use Dmstr\Webhook\Tests\Kernel\TestDatabase;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Contracts\HttpClient\ResponseInterface;

/**
 * The admin API of the webhook endpoints against the database (group `database`):
 * CRUD, the permission gate, the secret masked in every response (item,
 * collection, POST and PATCH), keeping the secret when it is omitted or
 * masked, rejecting `null`, the rotation stamping `secretChangedAt`, the
 * audit entries carrying the actor and never the secret or its ciphertext,
 * the validation of secret format, IP allowlist, body cap and source type,
 * and the mode: required on POST (no default), readable, changeable with
 * PATCH, only `process` or `handler` (`null` included: 422, not 400).
 *
 * Endpoints carry the slug prefix {@see PREFIX} and are removed by SQL,
 * together with their audit entries ({@see TestDatabase::removeEndpoints()},
 * portable between PostgreSQL and MySQL).
 */
#[Group('database')]
final class WebhookEndpointApiTest extends ApiTestCase
{
    protected static ?bool $alwaysBootKernel = true;

    private const string PREFIX = 'test-webhook-endpoint-';
    private const string ENDPOINTS = '/api/admin/webhook_endpoints';
    private const string SECRET = 'first-secret-0123456789abcdefghijklmnopq';
    private const string ROTATED = 'second-secret-0123456789abcdefghijklmnop';

    protected function setUp(): void
    {
        self::cleanUp();
    }

    protected function tearDown(): void
    {
        self::cleanUp();
        parent::tearDown();
    }

    public function testCrudMasksTheSecretInEveryResponse(): void
    {
        $created = self::request('POST', self::ENDPOINTS, self::body('crud'));
        self::assertSame(201, $created->getStatusCode(), $created->getContent(false));
        $data = $created->toArray();
        self::assertSame(WebhookEndpoint::MASK, $data['secret']);
        self::assertSame('passthrough', $data['sourceType']);
        self::assertSame('process', $data['mode']);
        self::assertTrue($data['active']);
        self::assertSame(['192.0.2.0/24', '2001:db8::/32'], $data['ipAllowlist']);
        self::assertSame(['42'], $data['allowedActorIds']);
        self::assertSame(20, $data['actorRateLimit']);
        self::assertSame(20, $data['classifierRateLimit']);
        // Null values may be skipped by the serializer.
        self::assertNull($data['bodyCap'] ?? null);
        self::assertNull($data['rateLimit'] ?? null);
        self::assertNotNull($data['secretChangedAt'] ?? null);
        self::assertArrayNotHasKey('secretCiphertext', $data);
        self::assertSecretAbsent($created);
        $id = (string) $data['id'];

        $item = self::request('GET', self::ENDPOINTS.'/'.$id);
        self::assertSame(200, $item->getStatusCode());
        self::assertSame(WebhookEndpoint::MASK, $item->toArray()['secret']);
        self::assertSecretAbsent($item);

        $list = self::request('GET', self::ENDPOINTS.'?slug='.self::PREFIX.'crud');
        self::assertSame(200, $list->getStatusCode());
        $members = $list->toArray()['hydra:member'];
        self::assertCount(1, $members);
        self::assertSame(WebhookEndpoint::MASK, $members[0]['secret']);
        self::assertSecretAbsent($list);

        $patched = self::request('PATCH', self::ENDPOINTS.'/'.$id, ['active' => false, 'bodyCap' => 4096, 'rateLimit' => 5, 'classifierRateLimit' => 7]);
        self::assertSame(200, $patched->getStatusCode(), $patched->getContent(false));
        self::assertSame('process', $patched->toArray()['mode']);
        self::assertSame(WebhookEndpoint::MASK, $patched->toArray()['secret']);
        self::assertFalse($patched->toArray()['active']);
        self::assertSame(4096, $patched->toArray()['bodyCap']);
        self::assertSame(7, $patched->toArray()['classifierRateLimit']);
        self::assertSecretAbsent($patched);

        self::assertSame(204, self::request('DELETE', self::ENDPOINTS.'/'.$id)->getStatusCode());
        self::assertSame(404, self::request('GET', self::ENDPOINTS.'/'.$id)->getStatusCode());
    }

    public function testTheSecretIsStoredEncrypted(): void
    {
        $id = self::create('encrypted');

        $ciphertext = self::ciphertext($id);
        self::assertNotSame('', $ciphertext);
        self::assertStringNotContainsString(self::SECRET, $ciphertext);
        self::assertSame(self::SECRET, self::secretOf($id));
    }

    public function testOmittedOrMaskedSecretKeepsTheStoredOne(): void
    {
        $id = self::create('keep');
        $changedAt = self::request('GET', self::ENDPOINTS.'/'.$id)->toArray()['secretChangedAt'];
        $ciphertext = self::ciphertext($id);

        $omitted = self::request('PATCH', self::ENDPOINTS.'/'.$id, ['actorHandle' => 'bot']);
        self::assertSame(200, $omitted->getStatusCode(), $omitted->getContent(false));
        $masked = self::request('PATCH', self::ENDPOINTS.'/'.$id, ['secret' => WebhookEndpoint::MASK, 'actorId' => '7']);
        self::assertSame(200, $masked->getStatusCode(), $masked->getContent(false));

        self::assertSame($changedAt, $masked->toArray()['secretChangedAt']);
        self::assertSame($ciphertext, self::ciphertext($id));
        self::assertSame(self::SECRET, self::secretOf($id));
    }

    public function testNullIsRejectedAndKeepsTheSecret(): void
    {
        $id = self::create('null');

        $response = self::request('PATCH', self::ENDPOINTS.'/'.$id, ['secret' => null]);

        self::assertSame(422, $response->getStatusCode(), $response->getContent(false));
        self::assertArrayHasKey('secret', self::violations($response));
        self::assertSame(self::SECRET, self::secretOf($id));
    }

    public function testANewSecretRotatesAndStampsSecretChangedAt(): void
    {
        $id = self::create('rotate');
        $before = self::request('GET', self::ENDPOINTS.'/'.$id)->toArray()['secretChangedAt'];
        // secretChangedAt has second precision.
        sleep(1);

        $response = self::request('PATCH', self::ENDPOINTS.'/'.$id, ['secret' => self::ROTATED]);

        self::assertSame(200, $response->getStatusCode(), $response->getContent(false));
        self::assertSame(WebhookEndpoint::MASK, $response->toArray()['secret']);
        self::assertSecretAbsent($response, self::ROTATED);
        self::assertNotSame($before, $response->toArray()['secretChangedAt']);
        self::assertSame(self::ROTATED, self::secretOf($id));
    }

    public function testAuditEntriesCarryTheActorButNeverTheSecret(): void
    {
        $id = self::create('audit');
        $first = self::ciphertext($id);
        sleep(1);
        self::assertSame(200, self::request('PATCH', self::ENDPOINTS.'/'.$id, ['secret' => self::ROTATED, 'ipAllowlist' => ['198.51.100.7']])->getStatusCode());
        $second = self::ciphertext($id);

        $entries = self::dbal()->fetchAllAssociative(
            'SELECT action, username, data FROM dmstr_log_entries WHERE object_class = ? AND object_id = ? ORDER BY version',
            [WebhookEndpoint::class, $id],
        );

        self::assertSame(['create', 'update'], array_column($entries, 'action'));
        foreach ($entries as $entry) {
            self::assertSame('test-admin', $entry['username']);
            $data = (string) $entry['data'];
            self::assertStringContainsString('secretChangedAt', $data);
            foreach ([self::SECRET, self::ROTATED, $first, $second, 'secretCiphertext', 'secret_ciphertext'] as $forbidden) {
                self::assertStringNotContainsString($forbidden, $data);
            }
        }
        self::assertStringContainsString('198.51.100.7', (string) $entries[1]['data']);
        self::assertStringContainsString('mode', (string) $entries[0]['data']);
        self::assertStringContainsString('process', (string) $entries[0]['data']);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function modes(): iterable
    {
        yield 'process' => ['process'];
        yield 'handler' => ['handler'];
    }

    #[DataProvider('modes')]
    public function testEachModeCanBeCreatedAndIsReadBack(string $mode): void
    {
        $response = self::request('POST', self::ENDPOINTS, ['mode' => $mode] + self::body('mode-'.$mode));

        self::assertSame(201, $response->getStatusCode(), $response->getContent(false));
        self::assertSame($mode, $response->toArray()['mode']);
        $id = (string) $response->toArray()['id'];
        self::assertSame($mode, self::request('GET', self::ENDPOINTS.'/'.$id)->toArray()['mode']);
        self::assertSame($mode, self::dbal()->fetchOne('SELECT mode FROM webhook_endpoint WHERE id = ?', [$id], ['uuid']));
    }

    public function testPatchChangesTheModeAndRejectsInvalidValues(): void
    {
        $id = self::create('mode-patch');

        $handler = self::request('PATCH', self::ENDPOINTS.'/'.$id, ['mode' => 'handler']);
        self::assertSame(200, $handler->getStatusCode(), $handler->getContent(false));
        self::assertSame('handler', $handler->toArray()['mode']);

        foreach (['route', '', null] as $invalid) {
            $rejected = self::request('PATCH', self::ENDPOINTS.'/'.$id, ['mode' => $invalid]);
            self::assertSame(422, $rejected->getStatusCode(), $rejected->getContent(false));
            self::assertArrayHasKey('mode', self::violations($rejected));
        }

        self::assertSame('handler', self::request('GET', self::ENDPOINTS.'/'.$id)->toArray()['mode']);
        self::assertSame('handler', self::dbal()->fetchOne('SELECT mode FROM webhook_endpoint WHERE id = ?', [$id], ['uuid']));
    }

    /** `"mode": null` sent explicitly is a validation error, not a 400 of the serializer. */
    public function testPostWithNullModeIsRejectedByValidation(): void
    {
        $response = self::request('POST', self::ENDPOINTS, ['mode' => null] + self::body('null-mode'));

        self::assertSame(422, $response->getStatusCode(), $response->getContent(false));
        self::assertArrayHasKey('mode', self::violations($response), $response->getContent(false));
        self::assertSecretAbsent($response);
        self::assertFalse(self::dbal()->fetchOne('SELECT 1 FROM webhook_endpoint WHERE slug = ?', [self::PREFIX.'null-mode']));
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
        $id = self::create('gate');

        self::assertSame($expected, self::request('GET', self::ENDPOINTS, null, $headers)->getStatusCode());
        self::assertSame($expected, self::request('GET', self::ENDPOINTS.'/'.$id, null, $headers)->getStatusCode());
        if (200 !== $expected) {
            self::assertSame($expected, self::request('POST', self::ENDPOINTS, self::body('gate-post'), $headers)->getStatusCode());
            self::assertSame($expected, self::request('PATCH', self::ENDPOINTS.'/'.$id, ['active' => false], $headers)->getStatusCode());
            self::assertSame($expected, self::request('DELETE', self::ENDPOINTS.'/'.$id, null, $headers)->getStatusCode());
            self::assertTrue((bool) self::dbal()->fetchOne('SELECT active FROM webhook_endpoint WHERE id = ?', [$id], ['uuid']));
        }
    }

    /**
     * @return iterable<string, array{array<string, mixed>, string}>
     */
    public static function invalid(): iterable
    {
        yield 'missing secret' => [['secret' => null], 'secret'];
        yield 'missing mode' => [['mode' => null], 'mode'];
        yield 'empty mode' => [['mode' => ''], 'mode'];
        yield 'unknown mode' => [['mode' => 'route'], 'mode'];
        yield 'short secret' => [['secret' => 'short'], 'secret'];
        yield 'secret with invalid characters' => [['secret' => str_repeat('a', 32).'!'], 'secret'];
        yield 'invalid ipv4 cidr' => [['ipAllowlist' => ['192.0.2.0/33']], 'ipAllowlist[0]'];
        yield 'invalid ipv6 cidr' => [['ipAllowlist' => ['2001:db8::1', '2001:db8::/129']], 'ipAllowlist[1]'];
        yield 'hostname in the allowlist' => [['ipAllowlist' => ['gitlab.example.com']], 'ipAllowlist[0]'];
        yield 'body cap above 1 MiB' => [['bodyCap' => 1048577], 'bodyCap'];
        yield 'rate limit zero' => [['rateLimit' => 0], 'rateLimit'];
        yield 'disabled source type' => [['sourceType' => 'not_enabled'], 'sourceType'];
        yield 'invalid slug' => [['slug' => 'Not A Slug'], 'slug'];
    }

    /**
     * @param array<string, mixed> $override null leaves the field out
     */
    #[DataProvider('invalid')]
    public function testValidation(array $override, string $path): void
    {
        $body = array_filter($override + self::body('invalid'), static fn (mixed $value): bool => null !== $value);

        $response = self::request('POST', self::ENDPOINTS, $body);

        self::assertSame(422, $response->getStatusCode(), $response->getContent(false));
        self::assertArrayHasKey($path, self::violations($response), $response->getContent(false));
        self::assertSecretAbsent($response);
        self::assertFalse(self::dbal()->fetchOne('SELECT 1 FROM webhook_endpoint WHERE slug = ?', [self::PREFIX.'invalid']));
    }

    public function testAcceptedSecretFormatsAndIpAllowlists(): void
    {
        $response = self::request('POST', self::ENDPOINTS, ['secret' => 'whsec_MfKQ9r8GKYqrTwjUPD8ILPZIo2LaLaSw', 'ipAllowlist' => [], 'bodyCap' => 1048576] + self::body('formats'));

        self::assertSame(201, $response->getStatusCode(), $response->getContent(false));
        self::assertSame([], $response->toArray()['ipAllowlist']);
    }

    public function testDuplicateSlugIsRejected(): void
    {
        self::create('duplicate');

        $response = self::request('POST', self::ENDPOINTS, self::body('duplicate'));

        self::assertSame(422, $response->getStatusCode(), $response->getContent(false));
        self::assertArrayHasKey('slug', self::violations($response));
    }

    /**
     * @return array<string, mixed>
     */
    private static function body(string $slug): array
    {
        return [
            'slug' => self::PREFIX.$slug,
            'sourceType' => 'passthrough',
            'mode' => 'process',
            'secret' => self::SECRET,
            'ipAllowlist' => ['192.0.2.0/24', '2001:db8::/32'],
            'allowedActorIds' => ['42'],
        ];
    }

    /** An endpoint created through the API; its id. */
    private static function create(string $slug): string
    {
        $response = self::request('POST', self::ENDPOINTS, self::body($slug));
        self::assertSame(201, $response->getStatusCode(), $response->getContent(false));

        return (string) $response->toArray()['id'];
    }

    private static function secretOf(string $id): ?string
    {
        static::ensureKernelShutdown();
        static::bootKernel();
        /** @var EntityManagerInterface $entityManager */
        $entityManager = static::getContainer()->get('doctrine.orm.entity_manager');
        $endpoint = $entityManager->find(WebhookEndpoint::class, $id);
        self::assertInstanceOf(WebhookEndpoint::class, $endpoint);
        $secret = static::getContainer()->get(WebhookEndpointSecrets::class)->secret($endpoint);
        static::ensureKernelShutdown();

        return $secret;
    }

    private static function assertSecretAbsent(ResponseInterface $response, string ...$secrets): void
    {
        $content = $response->getContent(false);
        foreach ([self::SECRET, ...$secrets] as $secret) {
            self::assertStringNotContainsString($secret, $content);
        }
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

    /** The stored ciphertext of the endpoint's secret. */
    private static function ciphertext(string $id): string
    {
        return (string) self::dbal()->fetchOne('SELECT secret_ciphertext FROM webhook_endpoint WHERE id = ?', [$id], ['uuid']);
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
        // Also the audit entries of endpoints deleted through the API.
        TestDatabase::removeEndpoints(self::dbal(), self::PREFIX);
        static::ensureKernelShutdown();
    }
}

// - revised 2026-12-03 (endpoint mode: required on POST, PATCH, validation, audit)
// - revised 2026-12-03 (POST with explicit null mode: 422)
// - revised 2026-12-03 (a source that is never enabled for the disabled-adapter case, gitlab is a shipped adapter now)
// - revised 2026-12-08 (classifier rate limit: default and update)
