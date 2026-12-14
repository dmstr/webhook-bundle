<?php

// file generated with AI assistance: Claude Code - 2026-12-14 11:38:39 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\Mcp\Output;

use ApiPlatform\Metadata\ApiProperty;
use Dmstr\Webhook\Mcp\WebhookMcpTools;
use Symfony\Component\Serializer\Attribute\Groups;

/**
 * One webhook endpoint in a result of `webhook_endpoint_list` and
 * `webhook_endpoint_get`: its configuration without the secret (no
 * value, no mask, no ciphertext), without the IP allowlist and the allowed
 * actor ids, and with the two connections as ids only, never embedded.
 */
final readonly class EndpointView
{
    public function __construct(
        #[ApiProperty(description: 'Id (UUID) of the endpoint.')]
        #[Groups([WebhookMcpTools::GROUP_OUTPUT])]
        public string $id,
        #[ApiProperty(description: 'URL segment of the endpoint, `/webhook/<slug>`.')]
        #[Groups([WebhookMcpTools::GROUP_OUTPUT])]
        public string $slug,
        #[ApiProperty(description: 'Source adapter that verifies and parses deliveries, e.g. `gitlab`.')]
        #[Groups([WebhookMcpTools::GROUP_OUTPUT])]
        public string $sourceType,
        #[ApiProperty(description: '`process` or `handler`.')]
        #[Groups([WebhookMcpTools::GROUP_OUTPUT])]
        public ?string $mode,
        #[ApiProperty(description: 'An inactive endpoint answers 404 like an unknown one.')]
        #[Groups([WebhookMcpTools::GROUP_OUTPUT])]
        public bool $active,
        #[ApiProperty(description: 'The endpoint\'s own actor id in the source; deliveries it caused are not answered.')]
        #[Groups([WebhookMcpTools::GROUP_OUTPUT])]
        public ?string $actorId,
        #[ApiProperty(description: 'The endpoint\'s own handle in the source, mentioned to trigger a run.')]
        #[Groups([WebhookMcpTools::GROUP_OUTPUT])]
        public ?string $actorHandle,
        #[ApiProperty(description: 'Runs per actor and hour.')]
        #[Groups([WebhookMcpTools::GROUP_OUTPUT])]
        public int $actorRateLimit,
        #[ApiProperty(description: 'Id (UUID) of the connection the processes of this endpoint run on; null without one.')]
        #[Groups([WebhookMcpTools::GROUP_OUTPUT])]
        public ?string $flowableConnectionId,
        #[ApiProperty(description: 'Id (UUID) of the connection answers are posted with; null without one.')]
        #[Groups([WebhookMcpTools::GROUP_OUTPUT])]
        public ?string $replyConnectionId,
        #[ApiProperty(description: 'Classifier agent, as id or IRI; null without one.')]
        #[Groups([WebhookMcpTools::GROUP_OUTPUT])]
        public ?string $classifierAgent,
        #[ApiProperty(description: 'Classifier runs per hour for this endpoint.')]
        #[Groups([WebhookMcpTools::GROUP_OUTPUT])]
        public int $classifierRateLimit,
        #[ApiProperty(description: 'Maximum request body in bytes; null takes the bundle default.')]
        #[Groups([WebhookMcpTools::GROUP_OUTPUT])]
        public ?int $bodyCap,
        #[ApiProperty(description: 'Deliveries per minute; null takes the bundle default.')]
        #[Groups([WebhookMcpTools::GROUP_OUTPUT])]
        public ?int $rateLimit,
        #[ApiProperty(description: 'When the secret was last set or rotated (RFC 3339); the secret itself is never shown.')]
        #[Groups([WebhookMcpTools::GROUP_OUTPUT])]
        public ?string $secretChangedAt,
        #[ApiProperty(description: 'When the endpoint was created (RFC 3339).')]
        #[Groups([WebhookMcpTools::GROUP_OUTPUT])]
        public string $createdAt,
        #[ApiProperty(description: 'When the endpoint was last changed (RFC 3339).')]
        #[Groups([WebhookMcpTools::GROUP_OUTPUT])]
        public string $updatedAt,
    ) {
    }
}
