<?php

// file generated with AI assistance: Claude Code - 2026-12-14 11:38:39 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\Mcp\Input;

use ApiPlatform\Metadata\ApiProperty;
use Dmstr\Webhook\Entity\WebhookEndpoint;
use Dmstr\Webhook\Mcp\WebhookMcpTools;
use Symfony\Component\Serializer\Attribute\Groups;

/**
 * The arguments of `webhook_endpoint_list`, for its input schema: the
 * filters of `GET /api/admin/webhook_endpoints` (`slug` and `sourceType`
 * exact, `active`) and the page. Read by
 * {@see \Dmstr\Webhook\Mcp\WebhookEndpointToolProvider}; never mapped onto
 * an endpoint.
 */
final class EndpointListInput
{
    public const array ARGUMENTS = ['slug', 'sourceType', 'active', 'page'];

    #[ApiProperty(schema: ['description' => 'Only the endpoint with exactly this slug.', 'type' => 'string', 'minLength' => 1, 'maxLength' => WebhookEndpoint::MAX_SLUG_LENGTH])]
    #[Groups([WebhookMcpTools::GROUP_INPUT])]
    public ?string $slug = null;

    #[ApiProperty(schema: ['description' => 'Only endpoints of exactly this source type, e.g. `gitlab`.', 'type' => 'string', 'minLength' => 1, 'maxLength' => WebhookEndpoint::MAX_SOURCE_TYPE_LENGTH])]
    #[Groups([WebhookMcpTools::GROUP_INPUT])]
    public ?string $sourceType = null;

    #[ApiProperty(schema: ['description' => 'Only active (true) or only inactive (false) endpoints.', 'type' => 'boolean'])]
    #[Groups([WebhookMcpTools::GROUP_INPUT])]
    public ?bool $active = null;

    #[ApiProperty(schema: ['description' => 'Page of the result, from 1 (the default); a page holds at most 15 endpoints, sorted by slug.', 'type' => 'integer', 'minimum' => 1, 'maximum' => 100000])]
    #[Groups([WebhookMcpTools::GROUP_INPUT])]
    public ?int $page = null;
}
