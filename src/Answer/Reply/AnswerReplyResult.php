<?php

// file generated with AI assistance: Claude Code - 2026-12-07 11:56:08 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\Answer\Reply;

use Dmstr\Webhook\Entity\WebhookEvent;

/**
 * The result of posting an answer: an {@see AnswerReplyOutcome} and, for
 * {@see AnswerReplyOutcome::Posted} only, the reference of the posted note
 * in the source (stored as the event's `replyReference`, hence at most
 * {@see WebhookEvent::MAX_REFERENCE_LENGTH} characters).
 */
final readonly class AnswerReplyResult
{
    private function __construct(
        public AnswerReplyOutcome $outcome,
        /** Reference of the posted note; non-null only for {@see AnswerReplyOutcome::Posted}. */
        public ?string $reference = null,
    ) {
    }

    /**
     * @throws \InvalidArgumentException for an empty reference or one longer than {@see WebhookEvent::MAX_REFERENCE_LENGTH}
     *                                   (a programming error of the port: a clipped reference would name another note)
     */
    public static function posted(string $reference): self
    {
        if ('' === trim($reference) || mb_strlen($reference) > WebhookEvent::MAX_REFERENCE_LENGTH) {
            throw new \InvalidArgumentException(\sprintf('The reference of a posted answer is a non-empty string of at most %d characters.', WebhookEvent::MAX_REFERENCE_LENGTH));
        }

        return new self(AnswerReplyOutcome::Posted, $reference);
    }

    public static function connectionUnusable(): self
    {
        return new self(AnswerReplyOutcome::ConnectionUnusable);
    }

    public static function targetUnsupported(): self
    {
        return new self(AnswerReplyOutcome::TargetUnsupported);
    }

    public static function failed(): self
    {
        return new self(AnswerReplyOutcome::Failed);
    }
}
