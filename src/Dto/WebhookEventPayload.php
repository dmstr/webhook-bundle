<?php

// file generated with AI assistance: Claude Code - 2026-12-08 09:32:22 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\Dto;

use ApiPlatform\Metadata\ApiProperty;
use Symfony\Component\Serializer\Attribute\Groups;

/**
 * The response of `GET /api/admin/webhook_events/{id}/payload`: the raw
 * request body of one event as a string (up to 1 MiB, not necessarily
 * JSON), in its own serialization group {@see self::GROUP}. The event's
 * payload property itself stays in no group, so no other response
 * contains it.
 */
final readonly class WebhookEventPayload
{
    /** Serialization group of the payload operation. */
    public const string GROUP = 'webhook_event:payload';

    public function __construct(
        #[ApiProperty(description: 'CloudEvents `id` of the event.')]
        #[Groups([self::GROUP])]
        public string $id,
        #[ApiProperty(description: 'The raw request body of the delivery, as received (a string, not necessarily JSON).')]
        #[Groups([self::GROUP])]
        public string $payload,
    ) {
    }
}
