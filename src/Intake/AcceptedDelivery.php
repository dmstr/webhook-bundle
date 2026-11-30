<?php

// file generated with AI assistance: Claude Code - 2026-11-27 22:08:51 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\Intake;

use Dmstr\Webhook\Entity\WebhookEndpoint;
use Symfony\Component\RemoteEvent\RemoteEvent;
use Symfony\Component\Uid\Uuid;

/**
 * One delivery the intake stored as a new event row (status `received`),
 * handed to the {@see DeliveryHandlerInterface} services. Duplicates are
 * not handed off: their first delivery was.
 */
final readonly class AcceptedDelivery
{
    public function __construct(
        /** Id of the stored `webhook_event` row (CloudEvents `id`). */
        public Uuid $eventId,
        public WebhookEndpoint $endpoint,
        /** The adapter's event: id = dedupe key, name = CloudEvents `type`, decoded payload. */
        public RemoteEvent $event,
        /** CloudEvents `source`, e.g. `/webhook/<slug>`. */
        public string $source,
    ) {
    }
}
