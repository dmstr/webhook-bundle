<?php

// file generated with AI assistance: Claude Code - 2026-12-08 09:32:22 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\Dto;

use ApiPlatform\Metadata\ApiProperty;
use Dmstr\Webhook\Retention\WebhookEventPruner;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * The request body of `POST /api/admin/webhook_events/prune`; both fields
 * are optional (`{}` prunes with the configured retention). Unknown keys
 * are rejected (`allow_extra_attributes: false` on the operation).
 */
final class WebhookEventPruneInput
{
    #[ApiProperty(description: 'Retention in days, 1 to 36500: events received before now minus this many days are deleted. Default: the configured retention (`dmstr_webhook.retention.days`).')]
    #[Assert\Positive]
    #[Assert\LessThanOrEqual(WebhookEventPruner::MAX_DAYS)]
    public ?int $days = null;

    #[ApiProperty(description: 'Count the events a run would delete, delete nothing. Default: false.')]
    public bool $dryRun = false;
}
