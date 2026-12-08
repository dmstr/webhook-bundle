<?php

// file generated with AI assistance: Claude Code - 2026-12-08 09:32:22 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\Retention;

use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Messenger handler of {@see PruneWebhookEvents}: runs
 * {@see WebhookEventPruner::prune()} with the message's retention (the
 * configured default when it has none). An invalid retention throws an
 * {@see \InvalidArgumentException}, which names no event.
 */
#[AsMessageHandler]
final readonly class PruneWebhookEventsHandler
{
    public function __construct(private WebhookEventPruner $pruner)
    {
    }

    public function __invoke(PruneWebhookEvents $message): WebhookEventPruneResult
    {
        return $this->pruner->prune($message->days);
    }
}
