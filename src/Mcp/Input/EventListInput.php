<?php

// file generated with AI assistance: Claude Code - 2026-12-14 11:38:39 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\Mcp\Input;

use ApiPlatform\Metadata\ApiProperty;
use Dmstr\Webhook\Entity\WebhookEvent;
use Dmstr\Webhook\Mcp\WebhookMcpTools;
use Symfony\Component\Serializer\Attribute\Groups;

/**
 * The arguments of `webhook_event_list`, for its input schema: the
 * filters of `GET /api/admin/webhook_events` (`endpoint`, `status`,
 * `type` and `dedupeKey`, each exact; the endpoint by id instead of IRI)
 * and the page. Read by {@see \Dmstr\Webhook\Mcp\WebhookEventToolProvider};
 * never mapped onto an event.
 */
final class EventListInput
{
    public const array ARGUMENTS = ['endpoint', 'status', 'type', 'dedupeKey', 'page'];

    #[ApiProperty(schema: ['description' => 'Only events of the endpoint with this id (UUID), as `webhook_endpoint_list` returns it.', 'type' => 'string', 'format' => 'uuid'])]
    #[Groups([WebhookMcpTools::GROUP_INPUT])]
    public ?string $endpoint = null;

    #[ApiProperty(schema: ['description' => 'Only events with this status.', 'type' => 'string', 'enum' => WebhookEvent::STATUSES])]
    #[Groups([WebhookMcpTools::GROUP_INPUT])]
    public ?string $status = null;

    #[ApiProperty(schema: ['description' => 'Only events of exactly this CloudEvents type, e.g. `gitlab.note`.', 'type' => 'string', 'minLength' => 1, 'maxLength' => WebhookEvent::MAX_TYPE_LENGTH])]
    #[Groups([WebhookMcpTools::GROUP_INPUT])]
    public ?string $type = null;

    #[ApiProperty(schema: ['description' => 'Only the events with exactly this idempotency key.', 'type' => 'string', 'minLength' => 1, 'maxLength' => WebhookEvent::MAX_DEDUPE_KEY_LENGTH])]
    #[Groups([WebhookMcpTools::GROUP_INPUT])]
    public ?string $dedupeKey = null;

    #[ApiProperty(schema: ['description' => 'Page of the result, from 1 (the default); a page holds at most 15 events, the newest first.', 'type' => 'integer', 'minimum' => 1, 'maximum' => 100000])]
    #[Groups([WebhookMcpTools::GROUP_INPUT])]
    public ?int $page = null;
}
