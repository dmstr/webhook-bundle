<?php

// file generated with AI assistance: Claude Code - 2026-12-08 12:25:36 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\Tests\Integration\Api;

use ApiPlatform\Symfony\Bundle\Test\ApiTestCase;
use Dmstr\Webhook\Mcp\WebhookMcpTools;
use Dmstr\Webhook\Tests\Kernel\TestKernel;
use Dmstr\Webhook\Tests\Kernel\TestRoles;

/**
 * The custom operations of the bundle in the discovery documents, without
 * database, with the per-caller filter of dmstr/api-platform-utils-bundle
 * (on by default, `hydra_prefix: true` in the test kernel).
 *
 * - The Hydra documentation shows exactly `webhook_event_payload` and
 *   `webhook_event_prune` as `schema:Action` (the marker
 *   `custom_action`), each under its name as `hydra:title`, for a caller
 *   with all webhook permissions; no CRUD operation of the bundle is one.
 * - A caller with `webhook:event:read` only sees the events but neither
 *   custom operation, in the Hydra documentation and in the OpenAPI
 *   document; calling them is decided by their permission, see
 *   {@see WebhookEventOperationsGateTest}.
 * - The MCP tools ({@see WebhookMcpTools}) are no HTTP operation: their
 *   names appear in neither document, and both documents are the same with
 *   and without symfony/mcp-bundle registered ({@see TestKernel::ENV_MCP}).
 */
final class CustomActionDiscoveryTest extends ApiTestCase
{
    protected static ?bool $alwaysBootKernel = true;

    private const array CUSTOM_ACTIONS = ['webhook_event_payload', 'webhook_event_prune'];

    public function testTheHydraDocumentationShowsExactlyTheMarkedOperationsAsActions(): void
    {
        $actions = self::actions(self::hydraDocumentation([]));

        self::assertSame(self::CUSTOM_ACTIONS, array_values(array_filter($actions, static fn (string $title): bool => str_starts_with($title, 'webhook_'))));
        foreach ($actions as $title) {
            self::assertStringStartsNotWith('webhook_endpoint', $title);
            self::assertStringStartsNotWith('webhook_route', $title);
        }
    }

    public function testAnEventReaderSeesNeitherCustomOperation(): void
    {
        $headers = ['X-Test-Roles' => TestRoles::EVENT_READER];

        $hydra = self::hydraDocumentation($headers);
        self::assertSame([], array_values(array_intersect(self::CUSTOM_ACTIONS, self::actions($hydra))));
        self::assertStringContainsString('WebhookEvent', json_encode($hydra, \JSON_THROW_ON_ERROR));

        $response = static::createClient()->request('GET', '/api/docs.jsonopenapi', ['headers' => ['Accept' => 'application/vnd.openapi+json'] + $headers]);
        self::assertSame(200, $response->getStatusCode());
        $paths = $response->toArray()['paths'];
        self::assertArrayHasKey('/api/admin/webhook_events', $paths);
        self::assertArrayHasKey('/api/admin/webhook_events/{id}', $paths);
        self::assertArrayNotHasKey('/api/admin/webhook_events/prune', $paths);
        self::assertArrayNotHasKey('/api/admin/webhook_events/{id}/payload', $paths);
        self::assertArrayNotHasKey('/api/admin/webhook_endpoints', $paths);
        self::assertArrayNotHasKey('/api/admin/webhook_routes', $paths);
    }

    public function testTheMcpToolsAreNoHttpOperations(): void
    {
        $documents = [];
        foreach ([TestKernel::ENV_WITH_VOTER, TestKernel::ENV_MCP] as $environment) {
            $hydra = json_encode(self::hydraDocumentation([], $environment), \JSON_THROW_ON_ERROR);
            $response = static::createClient(['environment' => $environment])->request('GET', '/api/docs.jsonopenapi', ['headers' => ['Accept' => 'application/vnd.openapi+json']]);
            self::assertSame(200, $response->getStatusCode());
            $openApi = $response->getContent();
            foreach (WebhookMcpTools::ALL as $tool) {
                self::assertStringNotContainsString($tool, $hydra, $environment);
                self::assertStringNotContainsString($tool, $openApi, $environment);
            }
            self::assertStringNotContainsString('/mcp', $openApi, $environment);
            $documents[$environment] = [$hydra, $openApi];
            static::ensureKernelShutdown();
        }

        self::assertSame($documents[TestKernel::ENV_WITH_VOTER], $documents[TestKernel::ENV_MCP]);
    }

    /**
     * @param array<string, string> $headers
     *
     * @return array<string, mixed>
     */
    private static function hydraDocumentation(array $headers, string $environment = TestKernel::ENV_WITH_VOTER): array
    {
        $response = static::createClient(['environment' => $environment])->request('GET', '/api/docs.jsonld', ['headers' => ['Accept' => 'application/ld+json'] + $headers]);
        self::assertSame(200, $response->getStatusCode());

        return $response->toArray();
    }

    /**
     * The sorted, distinct `hydra:title` of every entry typed
     * `schema:Action` anywhere in the document.
     *
     * @param array<mixed> $node
     *
     * @return list<string>
     */
    private static function actions(array $node): array
    {
        $titles = [];
        $walk = static function (array $node) use (&$walk, &$titles): void {
            $types = (array) ($node['@type'] ?? []);
            if (\in_array('schema:Action', $types, true) && \is_string($node['hydra:title'] ?? null)) {
                $titles[] = $node['hydra:title'];
            }
            foreach ($node as $child) {
                if (\is_array($child)) {
                    $walk($child);
                }
            }
        };
        $walk($node);
        $titles = array_values(array_unique($titles));
        sort($titles);

        return $titles;
    }
}
