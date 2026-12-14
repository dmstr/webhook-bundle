<?php

// file generated with AI assistance: Claude Code - 2026-12-14 11:38:39 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\Mcp\Input;

use ApiPlatform\Metadata\ApiProperty;
use Dmstr\Webhook\Mcp\WebhookMcpTools;
use Symfony\Component\Serializer\Attribute\Groups;

/**
 * The argument of `webhook_endpoint_get`, for its input schema: the id of
 * the endpoint. Read by {@see \Dmstr\Webhook\Mcp\WebhookEndpointToolProvider};
 * never mapped onto an endpoint.
 */
final class EndpointGetInput
{
    public const array ARGUMENTS = ['id'];

    #[ApiProperty(required: true, schema: ['description' => 'Id (UUID) of the endpoint, as `webhook_endpoint_list` returns it.', 'type' => 'string', 'format' => 'uuid'])]
    #[Groups([WebhookMcpTools::GROUP_INPUT])]
    public string $id = '';
}
