<?php

// file generated with AI assistance: Claude Code - 2026-12-08 09:48:03 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\Classifier;

/**
 * The Messenger message of the classification: the intake dispatches one
 * per event of an endpoint in the mode `process` that no route rule matched
 * and that became `classifying` ({@see \Dmstr\Webhook\Intake\WebhookIntake});
 * a worker asks the endpoint's classifier agent for its route.
 *
 * It carries only the id of the stored event (RFC 4122): no payload, no note
 * text, no attributes, no endpoint data, so neither a transport nor its
 * failure records hold anything of the source. The worker reads what it
 * needs from the event row. Routed to the transport
 * {@see \Dmstr\Webhook\WebhookBundle::TRANSPORT}.
 */
final readonly class ClassifyEvent
{
    public function __construct(
        /** The id (RFC 4122) of the `classifying` {@see \Dmstr\Webhook\Entity\WebhookEvent}. */
        public string $eventId,
    ) {
    }
}
