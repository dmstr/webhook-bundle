<?php

// file generated with AI assistance: Claude Code - 2026-12-14 11:38:39 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\Mcp\Output;

use ApiPlatform\Metadata\ApiProperty;
use Dmstr\Webhook\Mcp\WebhookMcpTools;
use Symfony\Component\Serializer\Attribute\Groups;

/**
 * The result of `webhook_event_list`: one page of at most
 * {@see WebhookMcpTools::EVENT_LIST_CAP} events, the newest first.
 */
final readonly class EventList
{
    /**
     * @param list<EventView> $items
     */
    public function __construct(
        #[ApiProperty(schema: ['type' => 'array', 'description' => 'The events of the page, the newest first.', 'maxItems' => WebhookMcpTools::EVENT_LIST_CAP, 'items' => ['type' => 'object', 'description' => 'One event, with the fields of webhook_event_get except attributes.']])]
        #[Groups([WebhookMcpTools::GROUP_OUTPUT])]
        public array $items,
        #[ApiProperty(description: 'The page number, from 1.')]
        #[Groups([WebhookMcpTools::GROUP_OUTPUT])]
        public int $page,
        #[ApiProperty(description: 'The most events one page holds.')]
        #[Groups([WebhookMcpTools::GROUP_OUTPUT])]
        public int $itemsPerPage,
        #[ApiProperty(description: 'Whether a next page has more events.')]
        #[Groups([WebhookMcpTools::GROUP_OUTPUT])]
        public bool $hasMore,
    ) {
    }
}
