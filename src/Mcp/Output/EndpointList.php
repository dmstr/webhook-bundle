<?php

// file generated with AI assistance: Claude Code - 2026-12-14 11:38:39 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\Mcp\Output;

use ApiPlatform\Metadata\ApiProperty;
use Dmstr\Webhook\Mcp\WebhookMcpTools;
use Symfony\Component\Serializer\Attribute\Groups;

/**
 * The result of `webhook_endpoint_list`: one page of at most
 * {@see WebhookMcpTools::ENDPOINT_LIST_CAP} endpoints, sorted by slug.
 */
final readonly class EndpointList
{
    /**
     * @param list<EndpointView> $items
     */
    public function __construct(
        #[ApiProperty(schema: ['type' => 'array', 'description' => 'The endpoints of the page, sorted by slug.', 'maxItems' => WebhookMcpTools::ENDPOINT_LIST_CAP, 'items' => ['type' => 'object', 'description' => 'One endpoint, with the fields of webhook_endpoint_get.']])]
        #[Groups([WebhookMcpTools::GROUP_OUTPUT])]
        public array $items,
        #[ApiProperty(description: 'The page number, from 1.')]
        #[Groups([WebhookMcpTools::GROUP_OUTPUT])]
        public int $page,
        #[ApiProperty(description: 'The most endpoints one page holds.')]
        #[Groups([WebhookMcpTools::GROUP_OUTPUT])]
        public int $itemsPerPage,
        #[ApiProperty(description: 'Whether a next page has more endpoints.')]
        #[Groups([WebhookMcpTools::GROUP_OUTPUT])]
        public bool $hasMore,
    ) {
    }
}
