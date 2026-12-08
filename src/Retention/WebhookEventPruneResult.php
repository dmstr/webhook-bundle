<?php

// file generated with AI assistance: Claude Code - 2026-12-08 09:32:22 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\Retention;

use ApiPlatform\Metadata\ApiProperty;
use Symfony\Component\Serializer\Attribute\Groups;

/**
 * The result of one prune run ({@see WebhookEventPruner::prune()}), also the
 * response of `POST /api/admin/webhook_events/prune` (serialization group
 * {@see self::GROUP}): counts and the cutoff only, never an event.
 */
final readonly class WebhookEventPruneResult
{
    /** Serialization group of the response of the prune operation. */
    public const string GROUP = 'webhook_event:prune';

    public function __construct(
        #[ApiProperty(description: 'The retention in days the run used.')]
        #[Groups([self::GROUP])]
        public int $days,
        #[ApiProperty(description: 'The cutoff: events received before this time are (or, in a dry run, would be) deleted; an event received exactly at it stays.')]
        #[Groups([self::GROUP])]
        public \DateTimeImmutable $before,
        #[ApiProperty(description: 'How many events the run deleted; in a dry run, how many a real run would delete.')]
        #[Groups([self::GROUP])]
        public int $deleted,
        #[ApiProperty(description: 'Whether this was a dry run, which deletes nothing.')]
        #[Groups([self::GROUP])]
        public bool $dryRun,
    ) {
    }
}
