<?php

// file generated with AI assistance: Claude Code - 2026-12-08 10:00:35 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\Classifier;

use Dmstr\Webhook\Entity\WebhookEvent;
use Dmstr\Webhook\Intake\EventStore;
use Dmstr\Webhook\Model\IgnoreReason;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\Messenger\Event\WorkerMessageFailedEvent;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Uid\Uuid;

/**
 * Ends the event of a {@see ClassifyEvent} message as `ignored`
 * (`classifier_failed`) once Messenger gives the message up, after the
 * last retry. While a retry remains (`willRetry()`), the event stays
 * `classifying`.
 *
 * One conditional update from `classifying` without a live claim
 * ({@see EventStore::ignoreUnclaimedClassification()}, the clock and the
 * lease `dmstr_webhook.classifier.claim_lease` of {@see EventClassifier}):
 * an event that meanwhile was routed or ignored stays untouched, and so
 * does an event another attempt holds (e.g. a message of the catch-up
 * dispatched between two retries of this one, in its model call). That
 * attempt finishes the event, or fails through its own retries, or the
 * catch-up picks the event up after the lease or expires it; the listener
 * logs `info` {@see self::LEFT_TO_ATTEMPT_MESSAGE}.
 *
 * The log lines name the category of the
 * {@see ClassificationFailedException} (unwrapped from Messenger's
 * {@see HandlerFailedException}), `classification_failed` for any other
 * throwable, never its message. Messages of other classes are ignored.
 *
 * Default priority 0 runs after Messenger's retry listener (priority 100),
 * which decides `willRetry()`. A failure of the update itself is logged and
 * swallowed, so the worker goes on.
 */
#[AsEventListener(event: WorkerMessageFailedEvent::class)]
final readonly class ClassificationFailureListener
{
    public const string FAILED_MESSAGE = 'Webhook classification given up: {category}.';
    public const string NOT_SET_MESSAGE = 'Webhook classification given up, the status "ignored" could not be set.';
    public const string LEFT_TO_ATTEMPT_MESSAGE = 'Webhook classification given up: {category}; the event is left to the attempt that holds its claim.';

    /**
     * @param int $claimLease setting `dmstr_webhook.classifier.claim_lease`: seconds a claim blocks other attempts (at least 1)
     */
    public function __construct(
        private EventStore $events,
        private LoggerInterface $webhookLogger,
        private ?ClockInterface $clock = null,
        private int $claimLease = EventClassifier::DEFAULT_CLAIM_LEASE,
    ) {
        if ($claimLease < 1) {
            throw new \InvalidArgumentException('The lease of a classification claim must be at least one second.');
        }
    }

    public function __invoke(WorkerMessageFailedEvent $event): void
    {
        $message = $event->getEnvelope()->getMessage();
        if (!$message instanceof ClassifyEvent || $event->willRetry() || !Uuid::isValid($message->eventId)) {
            return;
        }

        $context = [
            'event_id' => $message->eventId,
            'category' => self::category($event->getThrowable()),
            'reason' => IgnoreReason::ClassifierFailed->value,
        ];
        $id = Uuid::fromString($message->eventId);
        try {
            $ignored = $this->events->ignoreUnclaimedClassification($id, IgnoreReason::ClassifierFailed, $this->clock?->now() ?? new \DateTimeImmutable(), $this->claimLease);
            // Not ignored: no longer classifying (nothing to do), or held by
            // a live claim of another attempt.
            $leftToAttempt = !$ignored && WebhookEvent::STATUS_CLASSIFYING === ($this->events->classificationCandidate($id)['status'] ?? null);
        } catch (\Throwable $exception) {
            $this->webhookLogger->error(self::NOT_SET_MESSAGE, $context + ['exception_class' => get_debug_type($exception)]);

            return;
        }
        if ($ignored) {
            $this->webhookLogger->error(self::FAILED_MESSAGE, $context);
        } elseif ($leftToAttempt) {
            $this->webhookLogger->info(self::LEFT_TO_ATTEMPT_MESSAGE, ['event_id' => $context['event_id'], 'category' => $context['category']]);
        }
    }

    /**
     * The category of a failed classification: the one of the
     * {@see ClassificationFailedException} (also wrapped by Messenger), else
     * `classification_failed`.
     */
    public static function category(\Throwable $throwable): string
    {
        if ($throwable instanceof ClassificationFailedException) {
            return $throwable->category;
        }
        if ($throwable instanceof HandlerFailedException) {
            foreach ($throwable->getWrappedExceptions(ClassificationFailedException::class, true) as $wrapped) {
                if ($wrapped instanceof ClassificationFailedException) {
                    return $wrapped->category;
                }
            }
        }

        return ClassificationFailedException::CLASSIFICATION_FAILED;
    }
}

// - revised 2026-12-08 (ends only an event without a live claim of another attempt)
