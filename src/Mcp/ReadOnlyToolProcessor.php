<?php

// file generated with AI assistance: Claude Code - 2026-12-14 11:38:39 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\Mcp;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use Dmstr\Webhook\Mcp\Output\EndpointList;
use Dmstr\Webhook\Mcp\Output\EndpointView;
use Dmstr\Webhook\Mcp\Output\EventList;
use Dmstr\Webhook\Mcp\Output\EventView;

/**
 * The processor of the bundle's four MCP tools ({@see WebhookMcpTools}):
 * hands the provider's result on unchanged and writes nothing.
 *
 * API Platform's MCP handler maps the tool arguments onto the resource
 * class when a tool names no provider, and runs the tool's processor after
 * the provider. Every tool of the bundle names its provider and this
 * processor explicitly, so neither the argument mapping onto an entity nor
 * a persisting processor (the default of a Doctrine resource's HTTP
 * operations) is ever on the path, whatever defaults a later API Platform
 * version or the application adds. It accepts only the bundle's output
 * objects, so an entity can never pass through it.
 *
 * @implements ProcessorInterface<EndpointList|EndpointView|EventList|EventView, EndpointList|EndpointView|EventList|EventView>
 */
final readonly class ReadOnlyToolProcessor implements ProcessorInterface
{
    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): EndpointList|EndpointView|EventList|EventView
    {
        if ($data instanceof EndpointList || $data instanceof EndpointView || $data instanceof EventList || $data instanceof EventView) {
            return $data;
        }

        throw new \LogicException(\sprintf('The MCP tool "%s" got a result that is not one of its output objects.', (string) $operation->getName()));
    }
}
