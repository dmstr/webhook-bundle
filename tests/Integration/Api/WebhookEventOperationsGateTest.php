<?php

// file generated with AI assistance: Claude Code - 2026-12-08 09:32:22 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\Tests\Integration\Api;

use ApiPlatform\Symfony\Bundle\Test\ApiTestCase;
use Dmstr\Webhook\Tests\Kernel\TestRoles;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Uid\Uuid;
use Symfony\Contracts\HttpClient\ResponseInterface;

/**
 * The payload operation (`GET /api/admin/webhook_events/{id}/payload`) and
 * the prune operation (`POST /api/admin/webhook_events/prune`) without
 * database: everything that is decided before the provider or processor
 * reads or deletes anything.
 *
 * - Each operation has its own permission, checked before the read: a user
 *   with `webhook:event:read` only ({@see TestRoles::EVENT_READER}) gets
 *   403, a user without it 403, an anonymous call 401.
 * - The prune input is validated before the processor runs: `days` 0, a
 *   negative or too large value is 422, an unknown key or a value of the
 *   wrong type is 400.
 * - The OpenAPI document lists both operations under their names, and the
 *   schema of the event (list and detail) still has no `payload`.
 *
 * What needs rows (the payload itself, 404, the prune result) is in
 * {@see WebhookEventApiTest} (group `database`).
 */
final class WebhookEventOperationsGateTest extends ApiTestCase
{
    protected static ?bool $alwaysBootKernel = true;

    private const string EVENTS = '/api/admin/webhook_events';

    /**
     * @return iterable<string, array{array<string, string>, int}>
     */
    public static function deniedCallers(): iterable
    {
        yield 'anonymous' => [['X-Test-Auth' => 'anonymous'], 401];
        yield 'user' => [['X-Test-Roles' => TestRoles::USER], 403];
        yield 'developer' => [['X-Test-Roles' => TestRoles::DEVELOPER], 403];
        yield 'event reader' => [['X-Test-Roles' => TestRoles::EVENT_READER], 403];
    }

    /**
     * @param array<string, string> $headers
     */
    #[DataProvider('deniedCallers')]
    public function testThePayloadNeedsItsOwnPermission(array $headers, int $expected): void
    {
        $response = self::request('GET', self::EVENTS.'/'.Uuid::v7()->toRfc4122().'/payload', null, $headers);

        self::assertSame($expected, $response->getStatusCode(), $response->getContent(false));
        self::assertStringNotContainsString('"payload"', $response->getContent(false));
    }

    /**
     * @param array<string, string> $headers
     */
    #[DataProvider('deniedCallers')]
    public function testThePruneNeedsItsOwnPermission(array $headers, int $expected): void
    {
        $response = self::request('POST', self::EVENTS.'/prune', ['dryRun' => true], $headers);

        self::assertSame($expected, $response->getStatusCode(), $response->getContent(false));
    }

    /**
     * @return iterable<string, array{array<string, mixed>, int}>
     */
    public static function invalidPruneInputs(): iterable
    {
        yield 'days 0' => [['days' => 0], 422];
        yield 'negative days' => [['days' => -1], 422];
        yield 'days beyond the maximum' => [['days' => 36501], 422];
        yield 'unknown key' => [['days' => 30, 'status' => 'failed'], 400];
        yield 'unknown key only' => [['olderThan' => 30], 400];
        yield 'days as a string' => [['days' => 'thirty'], 400];
        yield 'days as a float' => [['days' => 1.5], 400];
        yield 'dryRun as a string' => [['dryRun' => 'yes'], 400];
    }

    /**
     * @param array<string, mixed> $input
     */
    #[DataProvider('invalidPruneInputs')]
    public function testAnInvalidPruneInputIsRejectedBeforeAnythingIsDeleted(array $input, int $expected): void
    {
        $response = self::request('POST', self::EVENTS.'/prune', $input);

        self::assertSame($expected, $response->getStatusCode(), $response->getContent(false));
    }

    public function testTheOperationsAreDocumentedAndTheEventSchemaHasNoPayload(): void
    {
        $response = static::createClient()->request('GET', '/api/docs.jsonopenapi', ['headers' => ['Accept' => 'application/vnd.openapi+json']]);
        self::assertSame(200, $response->getStatusCode());
        $document = $response->toArray();

        $payload = $document['paths'][self::EVENTS.'/{id}/payload']['get'] ?? null;
        self::assertIsArray($payload);
        self::assertSame('webhook_event_payload', $payload['operationId']);
        self::assertSame(['Webhooks'], $payload['tags']);
        $prune = $document['paths'][self::EVENTS.'/prune']['post'] ?? null;
        self::assertIsArray($prune);
        self::assertSame('webhook_event_prune', $prune['operationId']);
        self::assertSame(['Webhooks'], $prune['tags']);
        self::assertArrayHasKey('200', $prune['responses']);

        // The list and the detail keep their schema without the payload.
        foreach ([self::EVENTS => 'get', self::EVENTS.'/{id}' => 'get'] as $path => $method) {
            $encoded = json_encode($document['paths'][$path][$method], \JSON_THROW_ON_ERROR);
            self::assertStringContainsString('WebhookEvent', $encoded, $path);
        }
        foreach ($document['components']['schemas'] as $name => $schema) {
            if (str_starts_with((string) $name, 'WebhookEvent') && !str_contains((string) $name, 'Payload') && !str_contains((string) $name, 'Prune')) {
                self::assertArrayNotHasKey('payload', $schema['properties'] ?? [], (string) $name);
            }
        }
    }

    /**
     * One request with a fresh client, by default as `test-admin` (ROLE_ADMIN).
     *
     * @param array<string, mixed>|null $json
     * @param array<string, string>     $headers
     */
    private static function request(string $method, string $uri, ?array $json = null, array $headers = []): ResponseInterface
    {
        $options = ['headers' => ['Accept' => 'application/ld+json'] + $headers];
        if (null !== $json) {
            $options['headers']['Content-Type'] = 'application/ld+json';
            $options['body'] = json_encode($json, \JSON_THROW_ON_ERROR);
        }

        return static::createClient()->request($method, $uri, $options);
    }
}
