<?php

// file generated with AI assistance: Claude Code - 2026-12-06 00:10:58 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\Process\Start;

use Dmstr\Webhook\Classifier\ClassificationCatchUpResult;

/**
 * What one run of {@see ProcessStartCatchUp::run()} did: the number of
 * selected events, the number per {@see ProcessStartOutcome}, the failures
 * per reason category ({@see ProcessStartFailure}), split into the
 * permanent ones (the event is `failed`) and the retryable ones (the event
 * stays `routed` for the next run), and the result per event.
 *
 * The counts of the catch-up of the classification that ran in the same
 * run are {@see self::$classification} (all zero when it did not run).
 *
 * Categories and outcome values only, never the text of a failure.
 */
final readonly class ProcessStartCatchUpResult
{
    /** Prefix of a per-event result whose event ended `failed`. */
    public const string FAILED = 'failed';
    /** Prefix of a per-event result whose event stays `routed` for the next run. */
    public const string RETRYING = 'retrying';

    /**
     * @param int                   $selected      the number of events the run selected
     * @param array<string, int>    $failed        number of events set to `failed` by unrecoverable category
     * @param array<string, int>    $retrying      number of events left `routed` by retryable category
     * @param array<string, string> $results       per event id (RFC 4122), in the order of the run: a {@see ProcessStartOutcome} value, or `failed: <category>` / `retrying: <category>`
     * @param ClassificationCatchUpResult $classification the counts of the catch-up of the classification in the same run
     */
    public function __construct(
        public int $selected = 0,
        public int $started = 0,
        public int $foundExisting = 0,
        public int $nothingToDo = 0,
        public int $claimLost = 0,
        public int $notRecorded = 0,
        public array $failed = [],
        public array $retrying = [],
        public array $results = [],
        public ClassificationCatchUpResult $classification = new ClassificationCatchUpResult(),
    ) {
    }

    /** This result with the counts of the catch-up of the classification. */
    public function withClassification(ClassificationCatchUpResult $classification): self
    {
        return new self(
            $this->selected,
            $this->started,
            $this->foundExisting,
            $this->nothingToDo,
            $this->claimLost,
            $this->notRecorded,
            $this->failed,
            $this->retrying,
            $this->results,
            $classification,
        );
    }

    /** The number of events that ended `failed` (unrecoverable categories). */
    public function failedCount(): int
    {
        return array_sum($this->failed);
    }

    /** The number of events left `routed` after a retryable failure. */
    public function retryingCount(): int
    {
        return array_sum($this->retrying);
    }

    /** Whether an event ended `failed` in this run: something an operator has to fix. */
    public function hasFailures(): bool
    {
        return 0 < $this->failedCount();
    }
}

// - revised 2026-12-08 (classifier: counts of the catch-up of the classification)
