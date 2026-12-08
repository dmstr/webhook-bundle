<?php

// file generated with AI assistance: Claude Code - 2026-12-08 09:32:22 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\Retention;

/**
 * The Messenger message of the retention: {@see PruneWebhookEventsHandler}
 * deletes the events received before the retention
 * ({@see WebhookEventPruner::prune()}).
 *
 * The bundle routes it nowhere: the application routes it to a transport of
 * its own (or leaves it unrouted, so it is handled synchronously) and
 * schedules it, e.g. from a Scheduler schedule. Dispatched by
 * `webhook:event:prune --async`.
 */
final readonly class PruneWebhookEvents
{
    public function __construct(
        /** The retention in days, at least 1; null is the configured default (`dmstr_webhook.retention.days`). */
        public ?int $days = null,
    ) {
    }
}
