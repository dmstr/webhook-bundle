<?php

// file generated with AI assistance: Claude Code - 2026-12-05 23:45:29 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\Process\Start;

/**
 * The Messenger message of the process start: the intake dispatches one per
 * event that became `routed` ({@see \Dmstr\Webhook\Intake\WebhookIntake}),
 * {@see StartProcessHandler} starts its process.
 *
 * It carries only the id of the stored event (RFC 4122): no payload, no note
 * text, no endpoint data, so neither a transport nor its failure records
 * hold anything of the source. The handler reads what it needs from the
 * event row. Routed to the transport {@see \Dmstr\Webhook\WebhookBundle::TRANSPORT}.
 */
final readonly class StartProcess
{
    public function __construct(
        /** The id (RFC 4122) of the routed {@see \Dmstr\Webhook\Entity\WebhookEvent}. */
        public string $eventId,
    ) {
    }
}
