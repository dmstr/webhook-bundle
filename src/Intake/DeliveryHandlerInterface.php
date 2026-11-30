<?php

// file generated with AI assistance: Claude Code - 2026-11-27 22:08:51 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\Intake;

/**
 * The hand-off seam after the intake: receives every delivery the intake
 * stored as a new event, after the 2xx response was sent (HTTP: on
 * `kernel.terminate`; console: after the command printed the response).
 *
 * Implementations are autoconfigured with the tag
 * `dmstr_webhook.delivery_handler` ({@see \Dmstr\Webhook\WebhookBundle::DELIVERY_HANDLER_TAG}).
 * The bundle ships none. A source-specific consumer (filter, routing, a
 * process start) plugs in here without changing the intake.
 *
 * Rules for implementations:
 *  - do no slow or remote work here (no process start, no agent run, no HTTP
 *    call): enqueue it (e.g. a messenger message carrying the event id) and
 *    return; the event row is the durable record;
 *  - check {@see AcceptedDelivery::$endpoint} `getSourceType()` and return
 *    early for sources the handler does not serve;
 *  - an exception is logged on the channel `webhook` and does not stop the
 *    other handlers; the delivery stays accepted.
 */
interface DeliveryHandlerInterface
{
    public function handle(AcceptedDelivery $delivery): void;
}
