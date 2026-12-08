<?php

// file generated with AI assistance: Claude Code - 2026-12-06 00:10:58 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\Process\Start;

use Dmstr\Webhook\Classifier\ClassificationCatchUp;
use Dmstr\Webhook\Intake\EventStore;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Uid\Uuid;

/**
 * The catch-up of the process start: starts the routed events that have no
 * process instance and that no attempt holds, the safety net for a
 * {@see StartProcess} message that was never dispatched (the dispatch after
 * `routed` failed), got lost (a transport in memory) or whose handler was
 * killed mid-start (its claim expired).
 *
 * Public API of the bundle: the application schedules it (e.g. a Scheduler
 * message whose handler calls {@see self::run()}); the console command
 * `webhook:process:catch-up` runs it by hand. The bundle ships no schedule.
 *
 * Selection ({@see EventStore::startCatchUpCandidates()}): `routed` without
 * process instance, received at least {@see self::$minAgeSeconds} and at
 * most {@see self::$maxAgeSeconds} ago, with an empty or expired claim
 * ({@see ProcessStarter::LEASE_SECONDS}), oldest first, at most the limit.
 * The minimum age leaves a fresh event to its first dispatch; the age limit
 * keeps old events from a retroactive start (e.g. after an upgrade): an
 * event that leaves the window still `routed` is never touched by the
 * catch-up again.
 *
 * Each selected event goes through {@see ProcessStarter::start()} directly,
 * not through the transport, so the catch-up works when the transport is
 * the problem; the starter's claim keeps a concurrent first dispatch from a
 * second instance, and its check of the engine records the instance of an
 * attempt that died after the engine started it. There is no Messenger
 * retry here, so a failure is decided per category:
 *  - unrecoverable ({@see ProcessStartFailure::UNRECOVERABLE}): the event is
 *    set to `failed` with the category at once
 *    ({@see EventStore::failStart()}), as {@see ProcessStartFailureListener}
 *    does after the last retry of a message;
 *  - retryable (`engine_unreachable`, `engine_error`, `start_failed`): the
 *    event stays `routed` (the starter released its claim), and the next
 *    run tries again, until it leaves the window.
 * One failing event never stops the others.
 *
 * The same run also catches up the classification of events no route rule
 * matched ({@see ClassificationCatchUp}, when the container has it): it
 * expires the `classifying` events beyond the age limit and, where a
 * classifier is available, dispatches their {@see \Dmstr\Webhook\Classifier\ClassifyEvent}
 * again for those within the window; its counts are
 * {@see ProcessStartCatchUpResult::$classification}, its summary a log line
 * of its own.
 *
 * Log lines on the channel `webhook` (event id, category, class of a
 * failure, counts; never the payload, a note text, a secret or the text of
 * the engine): `error` an event set to `failed`, `info` an event left
 * `routed` and the summary of a run that selected something, `debug` the
 * summary of an empty run. The starter logs each attempt itself.
 */
final readonly class ProcessStartCatchUp
{
    /** Default minimum age of a caught-up event, in seconds (5 minutes). */
    public const int DEFAULT_MIN_AGE = 300;
    /** Default age limit of a caught-up event, in seconds (24 hours). */
    public const int DEFAULT_MAX_AGE = 86400;
    /** Default number of events per run. */
    public const int DEFAULT_LIMIT = 100;

    public const string FAILED_MESSAGE = 'Webhook process start catch-up gave up: {category}.';
    public const string NOT_SET_MESSAGE = 'Webhook process start catch-up gave up, the status "failed" could not be set.';
    public const string RETRYING_MESSAGE = 'Webhook process start catch-up left the event routed: {category}.';
    public const string SUMMARY_MESSAGE = 'Webhook process start catch-up: {selected} selected, {started} started, {found_existing} found, {failed} failed, {retrying} left for the next run.';

    /**
     * @param int $minAgeSeconds the minimum age of a caught-up event (`dmstr_webhook.catch_up.min_age`), at least 1
     * @param int $maxAgeSeconds the age limit of a caught-up event (`dmstr_webhook.catch_up.max_age`), greater than $minAgeSeconds
     * @param int $leaseSeconds  the lease of a start claim, as the starter's
     * @param ClassificationCatchUp|null $classifications the catch-up of the classification, run after the start part; null skips it
     */
    public function __construct(
        private EventStore $events,
        private ProcessStarter $starter,
        private LoggerInterface $webhookLogger,
        private ?ClockInterface $clock = null,
        public int $minAgeSeconds = self::DEFAULT_MIN_AGE,
        public int $maxAgeSeconds = self::DEFAULT_MAX_AGE,
        private int $leaseSeconds = ProcessStarter::LEASE_SECONDS,
        private ?ClassificationCatchUp $classifications = null,
    ) {
        if ($minAgeSeconds < 1 || $maxAgeSeconds <= $minAgeSeconds) {
            throw new \InvalidArgumentException('The minimum age of the catch-up must be at least one second and below its age limit.');
        }
    }

    /**
     * The events a run would start now, oldest first; claims and starts
     * nothing (the dry run of the console command).
     *
     * @param int|null $limit at most this many events, {@see self::DEFAULT_LIMIT} when null; at least 1
     *
     * @return list<Uuid>
     */
    public function candidates(?int $limit = null): array
    {
        return $this->events->startCatchUpCandidates(
            $this->clock?->now() ?? new \DateTimeImmutable(),
            $this->minAgeSeconds,
            $this->maxAgeSeconds,
            $this->leaseSeconds,
            $limit ?? self::DEFAULT_LIMIT,
        );
    }

    /**
     * Starts the selected events, then catches up the classification (see
     * the class comment). Throws only when a selection itself fails (e.g.
     * the database is down); the failure of one event is counted in the
     * result.
     *
     * @param int|null $limit at most this many events, {@see self::DEFAULT_LIMIT} when null; at least 1
     */
    public function run(?int $limit = null): ProcessStartCatchUpResult
    {
        $counts = array_fill_keys(array_map(static fn (ProcessStartOutcome $outcome): string => $outcome->value, ProcessStartOutcome::cases()), 0);
        $failed = [];
        $retrying = [];
        $results = [];

        $candidates = $this->candidates($limit);
        foreach ($candidates as $id) {
            $eventId = $id->toRfc4122();
            try {
                $outcome = $this->starter->start($id);
                ++$counts[$outcome->value];
                $results[$eventId] = $outcome->value;

                continue;
            } catch (ProcessStartFailedException $e) {
                $category = $e->category;
                $retryable = $e->isRetryable();
            } catch (\Throwable $e) {
                // Before the claim (reading or claiming the event): the
                // starter neither logged nor categorised it.
                $category = ProcessStartFailure::START_FAILED;
                $retryable = true;
                $this->webhookLogger->warning(ProcessStarter::FAILED_MESSAGE, [
                    'event_id' => $eventId,
                    'category' => $category,
                    'retryable' => true,
                    'exception_class' => get_debug_type($e),
                ]);
            }

            $context = ['event_id' => $eventId, 'category' => $category];
            if ($retryable) {
                $retrying[$category] = ($retrying[$category] ?? 0) + 1;
                $results[$eventId] = ProcessStartCatchUpResult::RETRYING.': '.$category;
                $this->webhookLogger->info(self::RETRYING_MESSAGE, $context);

                continue;
            }

            $failed[$category] = ($failed[$category] ?? 0) + 1;
            $results[$eventId] = ProcessStartCatchUpResult::FAILED.': '.$category;
            try {
                if ($this->events->failStart($id, $category)) {
                    $this->webhookLogger->error(self::FAILED_MESSAGE, $context);
                }
            } catch (\Throwable $exception) {
                $this->webhookLogger->error(self::NOT_SET_MESSAGE, $context + ['exception_class' => get_debug_type($exception)]);
            }
        }

        ksort($failed);
        ksort($retrying);
        $result = new ProcessStartCatchUpResult(
            selected: \count($candidates),
            started: $counts[ProcessStartOutcome::Started->value],
            foundExisting: $counts[ProcessStartOutcome::FoundExisting->value],
            nothingToDo: $counts[ProcessStartOutcome::NothingToDo->value],
            claimLost: $counts[ProcessStartOutcome::ClaimLost->value],
            notRecorded: $counts[ProcessStartOutcome::NotRecorded->value],
            failed: $failed,
            retrying: $retrying,
            results: $results,
        );

        $summary = [
            'selected' => $result->selected,
            'started' => $result->started,
            'found_existing' => $result->foundExisting,
            'nothing_to_do' => $result->nothingToDo,
            'claim_lost' => $result->claimLost,
            'not_recorded' => $result->notRecorded,
            'failed' => $result->failedCount(),
            'retrying' => $result->retryingCount(),
        ];
        if (0 < $result->selected) {
            $this->webhookLogger->info(self::SUMMARY_MESSAGE, $summary);
        } else {
            $this->webhookLogger->debug(self::SUMMARY_MESSAGE, $summary);
        }

        // The classification part after the start part (its own summary line).
        return null === $this->classifications ? $result : $result->withClassification($this->classifications->run($limit ?? self::DEFAULT_LIMIT));
    }
}

// - revised 2026-12-08 (classifier: the catch-up of the classification in the same run)
