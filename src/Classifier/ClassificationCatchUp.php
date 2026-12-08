<?php

// file generated with AI assistance: Claude Code - 2026-12-08 10:00:35 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\Classifier;

use Dmstr\Webhook\Intake\EventStore;
use Dmstr\Webhook\Model\IgnoreReason;
use Dmstr\Webhook\Process\Start\ProcessStartCatchUp;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Uid\Uuid;

/**
 * The catch-up of the classification, run by
 * {@see ProcessStartCatchUp::run()} in the same
 * run as the catch-up of the process start (so a host's schedule and the
 * command `webhook:process:catch-up` cover both without any change):
 *
 *  1. Expiry, always: every `classifying` event older than the age limit
 *     whose claim is empty or expired ({@see EventStore::expiredClassifications()})
 *     ends as `ignored` (`classifier_expired`), one conditional update each
 *     ({@see EventStore::ignoreClassified()}).
 *  2. Re-dispatch, only where a classifier is available in the container
 *     (otherwise the message would have no handler): one {@see ClassifyEvent}
 *     per `classifying` event within the window of the start catch-up
 *     (`dmstr_webhook.catch_up.min_age` to `max_age`) whose claim is empty
 *     or expired ({@see EventStore::classifyCatchUpCandidates()}), e.g. an
 *     event whose first dispatch failed or got lost. The catch-up never calls
 *     the classifier agent itself; the claim of the worker keeps a
 *     re-dispatched message from a second model call. A failed dispatch is
 *     logged with the exception class, counted, and the event is left for
 *     the next run.
 *
 * One failing event never stops the others; a failing selection throws.
 * Log lines on the channel `webhook` (event id, counts, class of a failure;
 * never a payload or a note text): `warning` a failed dispatch or expiry,
 * `info` the summary of a run that touched something, `debug` the summary
 * of an empty run.
 */
final readonly class ClassificationCatchUp
{
    public const string SUMMARY_MESSAGE = 'Webhook classification catch-up: {selected} selected, {dispatched} re-dispatched, {dispatch_failed} not dispatched, {expired} expired.';
    public const string NOT_DISPATCHED_MESSAGE = 'Webhook classification catch-up could not dispatch the event, left for the next run.';
    public const string NOT_EXPIRED_MESSAGE = 'Webhook classification catch-up could not expire the event, left for the next run.';

    /**
     * @param int  $minAgeSeconds       the minimum age of a re-dispatched event (`dmstr_webhook.catch_up.min_age`)
     * @param int  $maxAgeSeconds       the age limit (`dmstr_webhook.catch_up.max_age`): older events expire
     * @param int  $leaseSeconds        the lease of a classification claim (`dmstr_webhook.classifier.claim_lease`)
     * @param bool $classifierAvailable whether a classifier agent exists in the container (decided at compile time)
     */
    public function __construct(
        private EventStore $events,
        private MessageBusInterface $bus,
        private LoggerInterface $webhookLogger,
        private ?ClockInterface $clock = null,
        private int $minAgeSeconds = ProcessStartCatchUp::DEFAULT_MIN_AGE,
        private int $maxAgeSeconds = ProcessStartCatchUp::DEFAULT_MAX_AGE,
        private int $leaseSeconds = EventClassifier::DEFAULT_CLAIM_LEASE,
        public bool $classifierAvailable = false,
    ) {
        if ($minAgeSeconds < 1 || $maxAgeSeconds <= $minAgeSeconds || $leaseSeconds < 1) {
            throw new \InvalidArgumentException('The minimum age of the catch-up must be at least one second and below its age limit, the lease at least one second.');
        }
    }

    /**
     * Expires and re-dispatches (see the class comment).
     *
     * @param int $limit at most this many events per selection, at least 1
     */
    public function run(int $limit): ClassificationCatchUpResult
    {
        $now = $this->clock?->now() ?? new \DateTimeImmutable();

        $expired = 0;
        $expireFailed = 0;
        foreach ($this->events->expiredClassifications($now, $this->maxAgeSeconds, $this->leaseSeconds, $limit) as $id) {
            try {
                if ($this->events->ignoreClassified($id, IgnoreReason::ClassifierExpired)) {
                    ++$expired;
                }
            } catch (\Throwable $e) {
                ++$expireFailed;
                $this->webhookLogger->warning(self::NOT_EXPIRED_MESSAGE, ['event_id' => $id->toRfc4122(), 'exception_class' => get_debug_type($e)]);
            }
        }

        $candidates = $this->classifierAvailable
            ? $this->events->classifyCatchUpCandidates($now, $this->minAgeSeconds, $this->maxAgeSeconds, $this->leaseSeconds, $limit)
            : [];
        $dispatched = 0;
        $dispatchFailed = 0;
        foreach ($candidates as $id) {
            if ($this->dispatch($id)) {
                ++$dispatched;
            } else {
                ++$dispatchFailed;
            }
        }

        $result = new ClassificationCatchUpResult($this->classifierAvailable, \count($candidates), $dispatched, $dispatchFailed, $expired, $expireFailed);
        $summary = [
            'selected' => $result->selected,
            'dispatched' => $result->dispatched,
            'dispatch_failed' => $result->dispatchFailed,
            'expired' => $result->expired,
            'expire_failed' => $result->expireFailed,
            'classifier_available' => $result->dispatching,
        ];
        if ($result->isEmpty()) {
            $this->webhookLogger->debug(self::SUMMARY_MESSAGE, $summary);
        } else {
            $this->webhookLogger->info(self::SUMMARY_MESSAGE, $summary);
        }

        return $result;
    }

    private function dispatch(Uuid $id): bool
    {
        try {
            $this->bus->dispatch(new ClassifyEvent($id->toRfc4122()));

            return true;
        } catch (\Throwable $e) {
            $this->webhookLogger->warning(self::NOT_DISPATCHED_MESSAGE, ['event_id' => $id->toRfc4122(), 'exception_class' => get_debug_type($e)]);

            return false;
        }
    }
}
