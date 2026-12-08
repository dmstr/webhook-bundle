<?php

// file generated with AI assistance: Claude Code - 2026-12-08 10:00:35 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\Classifier;

/**
 * What one run of {@see ClassificationCatchUp::run()} did: counts only.
 */
final readonly class ClassificationCatchUpResult
{
    /**
     * @param bool $dispatching    whether a classifier is available in the container, so candidates were selected and re-dispatched at all
     * @param int  $selected       the `classifying` events within the window the run selected for a re-dispatch
     * @param int  $dispatched     of those, the ones whose {@see ClassifyEvent} was dispatched again
     * @param int  $dispatchFailed of those, the ones whose dispatch failed (left `classifying` for the next run)
     * @param int  $expired        the `classifying` events beyond the age limit the run ended as `ignored` (`classifier_expired`)
     * @param int  $expireFailed   the expired events whose update failed (left for the next run)
     */
    public function __construct(
        public bool $dispatching = false,
        public int $selected = 0,
        public int $dispatched = 0,
        public int $dispatchFailed = 0,
        public int $expired = 0,
        public int $expireFailed = 0,
    ) {
    }

    /** Whether the run touched or tried to touch any event. */
    public function isEmpty(): bool
    {
        return 0 === $this->selected && 0 === $this->expired && 0 === $this->expireFailed;
    }
}
