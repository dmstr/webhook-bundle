<?php

// file generated with AI assistance: Claude Code - 2026-12-14 11:38:39 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\Tests\Unit\Mcp;

use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\McpTool;
use Dmstr\ApiPlatformUtils\Metadata\CustomAction;
use Dmstr\Webhook\Entity\WebhookEndpoint;
use Dmstr\Webhook\Entity\WebhookEvent;
use Dmstr\Webhook\Mcp\Output\EndpointList;
use Dmstr\Webhook\Mcp\Output\EndpointView;
use Dmstr\Webhook\Mcp\Output\EventList;
use Dmstr\Webhook\Mcp\Output\EventView;
use Dmstr\Webhook\Mcp\ReadOnlyToolProcessor;
use Dmstr\Webhook\Mcp\WebhookEndpointToolProvider;
use Dmstr\Webhook\Mcp\WebhookEventToolProvider;
use Dmstr\Webhook\Mcp\WebhookMcpTools;
use Dmstr\Webhook\Security\WebhookPermissions;
use PHPUnit\Framework\TestCase;

/**
 * Guard of the MCP tool declarations of the bundle, read from the
 * `#[ApiResource]` attributes without a kernel.
 *
 * Exactly the four tools of {@see WebhookMcpTools::ALL} are declared, each
 * an `ApiPlatform\Metadata\McpTool` in the `mcp` list of its resource (never
 * an HTTP operation), with `readOnlyHint: true`, its own provider, the
 * non-persisting {@see ReadOnlyToolProcessor}, `webhook:mcp:read` as its
 * only security, plain JSON in and out, its own input and output objects
 * and no custom action marker. The output objects have no field for the
 * secret, the allowlists, an embedded connection or the payload.
 */
final class McpToolDeclarationTest extends TestCase
{
    /** Tool => [resource, provider, output]. */
    private const array TOOLS = [
        WebhookMcpTools::ENDPOINT_LIST => [WebhookEndpoint::class, WebhookEndpointToolProvider::class, EndpointList::class],
        WebhookMcpTools::ENDPOINT_GET => [WebhookEndpoint::class, WebhookEndpointToolProvider::class, EndpointView::class],
        WebhookMcpTools::EVENT_LIST => [WebhookEvent::class, WebhookEventToolProvider::class, EventList::class],
        WebhookMcpTools::EVENT_GET => [WebhookEvent::class, WebhookEventToolProvider::class, EventView::class],
    ];

    public function testExactlyTheFourToolsAreDeclaredAsReadOnlyMcpTools(): void
    {
        $declared = [];
        foreach ([WebhookEndpoint::class, WebhookEvent::class, \Dmstr\Webhook\Entity\WebhookRoute::class] as $class) {
            foreach ((new \ReflectionClass($class))->getAttributes(ApiResource::class) as $attribute) {
                $resource = $attribute->newInstance();
                foreach ($resource->getOperations() ?? [] as $operation) {
                    self::assertNotInstanceOf(McpTool::class, $operation, $class.': a tool is no HTTP operation');
                }
                foreach ($resource->getMcp() ?? [] as $key => $tool) {
                    self::assertInstanceOf(McpTool::class, $tool);
                    self::assertSame($key, $tool->getName());
                    $declared[(string) $tool->getName()] = [$class, $tool];
                }
            }
        }

        ksort($declared);
        $expected = WebhookMcpTools::ALL;
        sort($expected);
        self::assertSame($expected, array_keys($declared));

        foreach ($declared as $name => [$class, $tool]) {
            [$resource, $provider, $output] = self::TOOLS[$name];
            self::assertSame($resource, $class, $name);
            self::assertSame(WebhookMcpTools::ANNOTATIONS, $tool->getAnnotations(), $name);
            self::assertTrue($tool->getAnnotations()['readOnlyHint'], $name);
            self::assertSame($provider, $tool->getProvider(), $name);
            self::assertSame(ReadOnlyToolProcessor::class, $tool->getProcessor(), $name);
            self::assertSame("is_granted('".WebhookPermissions::MCP_READ."')", $tool->getSecurity(), $name);
            foreach ([$tool->getSecurityPostDenormalize(), $tool->getSecurityPostValidation()] as $other) {
                self::assertNull($other, $name);
            }
            self::assertSame(WebhookMcpTools::FORMATS, $tool->getInputFormats(), $name);
            self::assertSame(WebhookMcpTools::FORMATS, $tool->getOutputFormats(), $name);
            self::assertSame($output, $tool->getOutput(), $name);
            self::assertStringStartsWith('Dmstr\\Webhook\\Mcp\\Input\\', (string) $tool->getInput(), $name);
            self::assertArrayNotHasKey(CustomAction::MARKER, $tool->getExtraProperties() ?? [], $name);
            self::assertFalse($tool->getNormalizationContext()['skip_null_values'] ?? null, $name);
            self::assertStringContainsString('Read-only.', (string) $tool->getDescription(), $name);
        }
    }

    public function testTheOutputObjectsHaveNoFieldForASecretOrThePayload(): void
    {
        foreach ([EndpointList::class, EndpointView::class, EventList::class, EventView::class] as $class) {
            $fields = array_map(static fn (\ReflectionProperty $property): string => $property->getName(), (new \ReflectionClass($class))->getProperties());
            foreach (['secret', 'secretCiphertext', 'ipAllowlist', 'allowedActorIds', 'flowableConnection', 'replyConnection', 'payload', 'question', 'noteText'] as $forbidden) {
                self::assertNotContains($forbidden, $fields, $class);
            }
        }
    }
}
