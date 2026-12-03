<?php

// file generated with AI assistance: Claude Code - 2026-11-27 22:08:51 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\Intake;

/**
 * The hand-off seam after the intake for endpoints in the mode `handler`:
 * receives every event the intake stored as new for such an endpoint and
 * did not ignore, exactly once, after the 2xx response was sent (HTTP: on
 * `kernel.terminate`; console: after the command printed the response).
 * Endpoints in the mode `process` never hand anything over; duplicates and
 * events of the endpoint's own actor are not handed over either.
 *
 * Implementations are autoconfigured with the tag
 * `dmstr_webhook.delivery_handler` ({@see \Dmstr\Webhook\WebhookBundle::DELIVERY_HANDLER_TAG}).
 * The bundle ships none. Every handler gets every delivery of every
 * endpoint in the mode `handler`.
 *
 * Rules for implementations:
 *  - check {@see AcceptedDelivery::$endpoint} (`getSourceType()`, slug) and
 *    return early for endpoints the handler does not serve;
 *  - {@see AcceptedDelivery::$event} carries the payload of the delivery
 *    unchanged (the decoded body), the event row the raw body;
 *  - do no slow or remote work here (no process start, no agent run, no HTTP
 *    call): enqueue it (e.g. a messenger message carrying
 *    {@see AcceptedDelivery::$eventId}) and return; the event row is the
 *    durable record;
 *  - the event stays `received` until the application sets its terminal
 *    status with {@see EventStatusTransition}: `handled`, `ignored` or
 *    `failed`, with an optional reason, here or later from the asynchronous
 *    processing (only the first transition counts);
 *  - an exception is logged on the channel `webhook`, sets the event to
 *    `failed` with the reason `handler_exception: <exception class>` unless
 *    the handler already set a terminal status, and does not stop the other
 *    handlers; the delivery stays accepted and nothing is retried.
 */
interface DeliveryHandlerInterface
{
    public function handle(AcceptedDelivery $delivery): void;
}

// - revised 2026-12-03 (mode handler only, terminal status through EventStatusTransition)
