<?php

// file generated with AI assistance: Claude Code - 2026-11-27 22:08:51 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\Intake;

use Dmstr\Webhook\Entity\WebhookEndpoint;
use Symfony\Component\RemoteEvent\RemoteEvent;
use Symfony\Component\Uid\Uuid;

/**
 * One delivery the intake stored as a new event row (status `received`) for
 * an endpoint in the mode `handler`, handed to the
 * {@see DeliveryHandlerInterface} services. Not created for duplicates
 * (their first delivery was handed over), for events the filter ignored
 * (e.g. the endpoint's own actor) and for endpoints in the mode `process`;
 * {@see DeliveryHandOff} also skips a delivery of an endpoint that is not
 * in the mode `handler`.
 *
 * Set the terminal status of the event with {@see EventStatusTransition}
 * and {@see self::$eventId}.
 */
final readonly class AcceptedDelivery
{
    public function __construct(
        /** Id of the stored `webhook_event` row (CloudEvents `id`). */
        public Uuid $eventId,
        public WebhookEndpoint $endpoint,
        /**
         * The adapter's event: id = dedupe key, name = CloudEvents `type`,
         * payload = the decoded body, unchanged (the row stores the raw body).
         */
        public RemoteEvent $event,
        /** CloudEvents `source`, e.g. `/webhook/<slug>`. */
        public string $source,
    ) {
    }
}

// - revised 2026-12-03 (only for endpoints in the mode handler, terminal status via EventStatusTransition)
