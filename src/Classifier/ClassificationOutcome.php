<?php

// file generated with AI assistance: Claude Code - 2026-12-08 10:00:35 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\Classifier;

/**
 * How one call of {@see EventClassifier::classify()} ended without a
 * failure (a failure is a {@see ClassificationFailedException}).
 */
enum ClassificationOutcome: string
{
    /** The event does not exist or is not `classifying`: a late or duplicate message. */
    case NothingToDo = 'nothing_to_do';
    /** Another attempt holds the claim: no second model call. */
    case ClaimLost = 'claim_lost';
    /** The event became `routed` (origin `classifier`) and its start message was dispatched (or left to the start catch-up). */
    case Routed = 'routed';
    /** The event became `ignored` with a classifier reason. */
    case Ignored = 'ignored';
    /** The final write found the event changed (no longer `classifying` or claimed by another attempt). */
    case NotRecorded = 'not_recorded';
}
