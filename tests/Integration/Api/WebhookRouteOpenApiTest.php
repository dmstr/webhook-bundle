<?php

// file generated with AI assistance: Claude Code - 2026-12-03 18:42:09 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\Tests\Integration\Api;

use ApiPlatform\Symfony\Bundle\Test\ApiTestCase;

/**
 * The route resource in the OpenAPI document, without database: the five
 * operations under the bundle's tag, the filters of the collection, the
 * endpoint writable on create only, and the description of `variables`
 * stating that they are static (nothing of an event flows into them).
 */
final class WebhookRouteOpenApiTest extends ApiTestCase
{
    protected static ?bool $alwaysBootKernel = true;

    public function testTheRouteResourceIsDocumented(): void
    {
        $response = static::createClient()->request('GET', '/api/docs.jsonopenapi', ['headers' => ['Accept' => 'application/vnd.openapi+json']]);
        self::assertSame(200, $response->getStatusCode());
        $document = $response->toArray();

        $collection = $document['paths']['/api/admin/webhook_routes'] ?? [];
        $item = $document['paths']['/api/admin/webhook_routes/{id}'] ?? [];
        self::assertSame(['get', 'post'], array_values(array_intersect(array_keys($collection), ['get', 'post', 'patch', 'delete'])));
        self::assertSame(['get', 'delete', 'patch'], array_values(array_intersect(array_keys($item), ['get', 'delete', 'patch'])));
        foreach ([$collection['get'], $collection['post'], $item['get'], $item['patch'], $item['delete']] as $operation) {
            self::assertSame(['Webhooks'], $operation['tags']);
        }
        $parameters = array_column($collection['get']['parameters'], 'name');
        foreach (['endpoint', 'name', 'eventType', 'active'] as $filter) {
            self::assertContains($filter, $parameters);
        }

        $schemas = $document['components']['schemas'];
        $create = self::schema($collection['post']['requestBody']['content']['application/ld+json']['schema'], $schemas);
        $patch = self::schema($item['patch']['requestBody']['content']['application/merge-patch+json']['schema'], $schemas);
        self::assertArrayHasKey('endpoint', $create['properties']);
        self::assertArrayNotHasKey('endpoint', $patch['properties']);
        foreach (['name', 'eventType', 'filters', 'processDefinitionKey', 'variables', 'agent', 'priority', 'active'] as $field) {
            self::assertArrayHasKey($field, $create['properties'], $field);
            self::assertArrayHasKey($field, $patch['properties'], $field);
        }
        self::assertStringContainsString('nothing from an event\'s payload or note text ever flows into them', $create['properties']['variables']['description']);
        self::assertSame(['string', 'integer', 'boolean'], $create['properties']['filters']['additionalProperties']['type']);
    }

    /**
     * The schema a `$ref` points to.
     *
     * @param array<string, mixed>                $schema
     * @param array<string, array<string, mixed>> $schemas
     *
     * @return array<string, mixed>
     */
    private static function schema(array $schema, array $schemas): array
    {
        $reference = $schema['$ref'] ?? null;
        self::assertIsString($reference);

        return $schemas[substr($reference, \strlen('#/components/schemas/'))];
    }
}

// - revised 2026-12-03 (internal rule marker removed from the docblock)
