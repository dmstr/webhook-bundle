<?php

// file generated with AI assistance: Claude Code - 2026-12-07 11:56:08 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\Answer\Reply;

use Dmstr\Webhook\Entity\WebhookEvent;

/**
 * The port that posts an answer back to the source of a webhook event, one
 * implementation per source.
 *
 * An implementation never throws: every failure becomes a result with an
 * {@see AnswerReplyOutcome}, because the message of a thrown exception would
 * end up in logs and in the process engine. It logs categories and
 * identifiers only, never the body, the quote or a secret.
 */
interface AnswerReplyPortInterface
{
    /** Whether this port answers events of that source. */
    public function supports(WebhookEvent $event): bool;

    /**
     * Posts $body as the answer to the event: as a reply in the discussion of the triggering note,
     * or, when the event has no discussion or the source reports the discussion as not found or
     * not repliable, as ONE new note on the target consisting of $quote (when non-null and non-empty),
     * a blank line and $body. $body and $quote are already sanitized by the caller; the port posts
     * them unchanged. Never throws.
     */
    public function post(WebhookEvent $event, string $body, ?string $quote = null): AnswerReplyResult;
}
