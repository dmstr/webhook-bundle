<?php

// file generated with AI assistance: Claude Code - 2026-12-08 10:00:35 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\Classifier;

use Dmstr\Webhook\Intake\EventStore;
use Dmstr\Webhook\Model\IgnoreReason;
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
 * One conditional update from `classifying`
 * ({@see EventStore::ignoreClassified()}): an event that meanwhile was
 * routed or ignored stays untouched. The log line names the category of
 * the {@see ClassificationFailedException} (unwrapped from Messenger's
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

    public function __construct(
        private EventStore $events,
        private LoggerInterface $webhookLogger,
    ) {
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
        try {
            $ignored = $this->events->ignoreClassified(Uuid::fromString($message->eventId), IgnoreReason::ClassifierFailed);
        } catch (\Throwable $exception) {
            $this->webhookLogger->error(self::NOT_SET_MESSAGE, $context + ['exception_class' => get_debug_type($exception)]);

            return;
        }
        if ($ignored) {
            $this->webhookLogger->error(self::FAILED_MESSAGE, $context);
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
