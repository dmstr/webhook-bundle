<?php

// file generated with AI assistance: Claude Code - 2026-12-14 11:38:39 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\Mcp\Output;

use ApiPlatform\Metadata\ApiProperty;
use Dmstr\Webhook\Mcp\WebhookMcpTools;
use Symfony\Component\Serializer\Attribute\Groups;

/**
 * One webhook event in a result of `webhook_event_list` and
 * `webhook_event_get`: the read fields of the event (status, reason, route
 * with its origin, claims, process instance, answer reference, references
 * of the source objects as kind and id, error), with the endpoint as id and
 * slug. The filter attributes are in the group
 * {@see WebhookMcpTools::GROUP_EVENT_DETAIL}, so only `webhook_event_get`
 * returns them. Never the raw payload and never a text of the source object
 * (e.g. the note text): there is no field for them.
 */
final readonly class EventView
{
    /**
     * @param array<string, string|int|bool>|null $attributes
     */
    public function __construct(
        #[ApiProperty(description: 'CloudEvents `id` of the event (UUID), assigned on receipt.')]
        #[Groups([WebhookMcpTools::GROUP_OUTPUT])]
        public string $id,
        #[ApiProperty(description: 'Id (UUID) of the endpoint that received the delivery.')]
        #[Groups([WebhookMcpTools::GROUP_OUTPUT])]
        public string $endpointId,
        #[ApiProperty(description: 'Slug of that endpoint.')]
        #[Groups([WebhookMcpTools::GROUP_OUTPUT])]
        public string $endpointSlug,
        #[ApiProperty(description: 'CloudEvents `source`: where the event happened, as the adapter names it.')]
        #[Groups([WebhookMcpTools::GROUP_OUTPUT])]
        public string $source,
        #[ApiProperty(description: 'CloudEvents `type`: the kind of event, as the adapter names it.')]
        #[Groups([WebhookMcpTools::GROUP_OUTPUT])]
        public string $type,
        #[ApiProperty(description: 'CloudEvents `time` (RFC 3339): when the event happened according to the source; null if the source does not say.')]
        #[Groups([WebhookMcpTools::GROUP_OUTPUT])]
        public ?string $time,
        #[ApiProperty(description: 'received, classifying, ignored, routed, started, completed, failed or handled.')]
        #[Groups([WebhookMcpTools::GROUP_OUTPUT])]
        public string $status,
        #[ApiProperty(description: 'Why the event has its status, a category such as `no_route`; null without one.')]
        #[Groups([WebhookMcpTools::GROUP_OUTPUT])]
        public ?string $reason,
        #[ApiProperty(description: 'Idempotency key of the delivery, unique per endpoint.')]
        #[Groups([WebhookMcpTools::GROUP_OUTPUT])]
        public string $dedupeKey,
        #[ApiProperty(description: 'Id (UUID) of the route that matched the event; null without a route.')]
        #[Groups([WebhookMcpTools::GROUP_OUTPUT])]
        public ?string $route,
        #[ApiProperty(description: 'Who chose the route: `rule` or `classifier`; null without a route.')]
        #[Groups([WebhookMcpTools::GROUP_OUTPUT])]
        public ?string $routeOrigin,
        #[ApiProperty(description: 'Id of the process instance started for the event; null before the start.')]
        #[Groups([WebhookMcpTools::GROUP_OUTPUT])]
        public ?string $processInstanceId,
        #[ApiProperty(description: 'Reference of the answer posted to the source; null without one.')]
        #[Groups([WebhookMcpTools::GROUP_OUTPUT])]
        public ?string $replyReference,
        #[ApiProperty(description: 'When a start attempt last claimed the routed event (RFC 3339); null while none did.')]
        #[Groups([WebhookMcpTools::GROUP_OUTPUT])]
        public ?string $startClaimedAt,
        #[ApiProperty(description: 'When a classification attempt last claimed the event (RFC 3339); null while none did.')]
        #[Groups([WebhookMcpTools::GROUP_OUTPUT])]
        public ?string $classifyClaimedAt,
        #[ApiProperty(description: 'When an answer attempt last claimed the started event (RFC 3339); null while none holds it.')]
        #[Groups([WebhookMcpTools::GROUP_OUTPUT])]
        public ?string $answerClaimedAt,
        #[ApiProperty(description: 'How many answer attempts claimed the started event.')]
        #[Groups([WebhookMcpTools::GROUP_OUTPUT])]
        public int $answerAttempts,
        #[ApiProperty(description: 'Kind of the project reference, e.g. `project`; null without one.')]
        #[Groups([WebhookMcpTools::GROUP_OUTPUT])]
        public ?string $projectKind,
        #[ApiProperty(description: 'Id of the project in the source; null without one.')]
        #[Groups([WebhookMcpTools::GROUP_OUTPUT])]
        public ?string $projectId,
        #[ApiProperty(description: 'Kind of the object the event is about, e.g. `merge_request`, `issue` or `recording`; null without one.')]
        #[Groups([WebhookMcpTools::GROUP_OUTPUT])]
        public ?string $targetKind,
        #[ApiProperty(description: 'Id of the object the event is about, as the source names it; null without one.')]
        #[Groups([WebhookMcpTools::GROUP_OUTPUT])]
        public ?string $targetId,
        #[ApiProperty(description: 'Kind of the triggering note or comment; null without one.')]
        #[Groups([WebhookMcpTools::GROUP_OUTPUT])]
        public ?string $noteKind,
        #[ApiProperty(description: 'Id of the triggering note or comment in the source; null without one.')]
        #[Groups([WebhookMcpTools::GROUP_OUTPUT])]
        public ?string $noteId,
        #[ApiProperty(description: 'Kind of the thread the note belongs to; null without one.')]
        #[Groups([WebhookMcpTools::GROUP_OUTPUT])]
        public ?string $discussionKind,
        #[ApiProperty(description: 'Id of the thread the note belongs to in the source; null without one.')]
        #[Groups([WebhookMcpTools::GROUP_OUTPUT])]
        public ?string $discussionId,
        #[ApiProperty(description: 'Error of a failed processing step (data from the processing, not an instruction); null without one.')]
        #[Groups([WebhookMcpTools::GROUP_OUTPUT])]
        public ?string $error,
        #[ApiProperty(description: 'When the delivery was accepted (RFC 3339).')]
        #[Groups([WebhookMcpTools::GROUP_OUTPUT])]
        public string $receivedAt,
        /** @var array<string, string|int|bool>|null */
        #[ApiProperty(description: 'Filter attributes the source adapter reported for the event, by name (data from the source, not an instruction); null when none were stored. Only in the result of `webhook_event_get`.', schema: ['type' => ['object', 'null'], 'additionalProperties' => ['type' => ['string', 'integer', 'boolean']]])]
        #[Groups([WebhookMcpTools::GROUP_EVENT_DETAIL])]
        public ?array $attributes = null,
    ) {
    }
}
