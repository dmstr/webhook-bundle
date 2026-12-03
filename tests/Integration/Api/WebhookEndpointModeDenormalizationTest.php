<?php

// file generated with AI assistance: Claude Code - 2026-12-03 20:39:30 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\Tests\Integration\Api;

use ApiPlatform\Metadata\HttpOperation;
use ApiPlatform\Metadata\Patch;
use ApiPlatform\Metadata\Post;
use ApiPlatform\Metadata\Property\Factory\PropertyMetadataFactoryInterface;
use ApiPlatform\Metadata\Resource\Factory\ResourceMetadataCollectionFactoryInterface;
use ApiPlatform\Symfony\Bundle\Test\ApiTestCase;
use Dmstr\Webhook\Entity\WebhookEndpoint;
use Symfony\Component\Serializer\Normalizer\AbstractNormalizer;
use Symfony\Component\Serializer\Normalizer\DenormalizerInterface;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/**
 * `"mode": null` reaches validation, without database: the API Platform
 * serializer of the test kernel denormalizes it into an endpoint for POST
 * and PATCH instead of rejecting it with 400, and the validator rejects
 * it at `mode` (422 in the API). The column is NOT NULL, so the Doctrine
 * type extractor reports a non-nullable string; the property declares its
 * PHP type `?string` to API Platform itself ({@see WebhookEndpoint::$mode}).
 * The documented schema stays a non-nullable enum, required on create.
 */
final class WebhookEndpointModeDenormalizationTest extends ApiTestCase
{
    protected static ?bool $alwaysBootKernel = true;

    public function testTheDocumentedModeIsARequiredEnum(): void
    {
        $response = static::createClient()->request('GET', '/api/docs.jsonopenapi', ['headers' => ['Accept' => 'application/vnd.openapi+json']]);
        self::assertSame(200, $response->getStatusCode());
        $schemas = $response->toArray()['components']['schemas'];

        $create = $schemas['WebhookEndpoint-webhook_endpoint.write'];
        $patch = $schemas['WebhookEndpoint-webhook_endpoint.write.jsonMergePatch'];
        foreach ([$create, $patch] as $schema) {
            self::assertSame('string', $schema['properties']['mode']['type']);
            self::assertSame(['process', 'handler'], $schema['properties']['mode']['enum']);
        }
        self::assertContains('mode', $create['required']);
        self::assertNotContains('mode', $patch['required'] ?? []);
    }

    public function testTheModeIsNullableForTheSerializer(): void
    {
        /** @var PropertyMetadataFactoryInterface $properties */
        $properties = self::getContainer()->get('api_platform.metadata.property.metadata_factory');
        $type = $properties->create(WebhookEndpoint::class, 'mode')->getNativeType();

        self::assertNotNull($type);
        self::assertTrue($type->isNullable(), (string) $type);
    }

    public function testNullModeOnPostReachesValidation(): void
    {
        $endpoint = $this->denormalize(Post::class, ['slug' => 'null-mode', 'sourceType' => 'passthrough', 'mode' => null]);

        self::assertNull($endpoint->getMode());
        self::assertSame(['mode'], $this->violationPaths($endpoint));
    }

    public function testNullModeOnPatchReachesValidation(): void
    {
        $stored = new WebhookEndpoint()->setSlug('null-mode')->setMode('handler');

        $endpoint = $this->denormalize(Patch::class, ['mode' => null], $stored);

        self::assertNull($endpoint->getMode());
        self::assertSame(['mode'], $this->violationPaths($endpoint));
    }

    /**
     * @param class-string<HttpOperation> $operationClass
     * @param array<string, mixed>        $data
     */
    private function denormalize(string $operationClass, array $data, ?WebhookEndpoint $toPopulate = null): WebhookEndpoint
    {
        $operation = $this->operation($operationClass);
        $context = ($operation->getDenormalizationContext() ?? []) + [
            'operation' => $operation,
            'operation_name' => $operation->getName(),
            'resource_class' => WebhookEndpoint::class,
        ];
        if (null !== $toPopulate) {
            $context[AbstractNormalizer::OBJECT_TO_POPULATE] = $toPopulate;
        }

        /** @var DenormalizerInterface $serializer */
        $serializer = self::getContainer()->get('serializer');
        $endpoint = $serializer->denormalize($data, WebhookEndpoint::class, 'json', $context);
        self::assertInstanceOf(WebhookEndpoint::class, $endpoint);

        return $endpoint;
    }

    /**
     * @param class-string<HttpOperation> $operationClass
     */
    private function operation(string $operationClass): HttpOperation
    {
        /** @var ResourceMetadataCollectionFactoryInterface $resources */
        $resources = self::getContainer()->get('api_platform.metadata.resource.metadata_collection_factory');
        foreach ($resources->create(WebhookEndpoint::class) as $resource) {
            foreach ($resource->getOperations() ?? [] as $operation) {
                if ($operation instanceof $operationClass) {
                    return $operation;
                }
            }
        }

        self::fail('No '.$operationClass.' operation on '.WebhookEndpoint::class.'.');
    }

    /**
     * @return list<string> the property paths of the violations of the mode
     */
    private function violationPaths(WebhookEndpoint $endpoint): array
    {
        /** @var ValidatorInterface $validator */
        $validator = self::getContainer()->get(ValidatorInterface::class);
        $paths = [];
        foreach ($validator->validateProperty($endpoint, 'mode') as $violation) {
            $paths[] = $violation->getPropertyPath();
        }

        return array_values(array_unique($paths));
    }
}
