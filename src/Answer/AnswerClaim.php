<?php

// file generated with AI assistance: Claude Code - 2026-12-07 12:12:16 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\Answer;

use Symfony\Component\Uid\Uuid;

/**
 * The claim one answer attempt holds on an event
 * ({@see AnswerJobSteps::claim()}): the time of the claim, which the
 * attempt's own release and record need, and the attempt counter after it.
 */
final readonly class AnswerClaim
{
    public function __construct(
        public Uuid $eventId,
        public \DateTimeImmutable $claimedAt,
        /** The attempt counter after this claim, 1 for the first. */
        public int $attempt,
    ) {
    }
}
