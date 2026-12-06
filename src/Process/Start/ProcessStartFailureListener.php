<?php

// file generated with AI assistance: Claude Code - 2026-12-05 23:45:29 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\Process\Start;

use Dmstr\Webhook\Intake\EventStore;
use Psr\Log\LoggerInterface;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\Messenger\Event\WorkerMessageFailedEvent;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Uid\Uuid;

/**
 * Sets the event of a {@see StartProcess} message to `failed` once
 * Messenger gives the message up: after the last retry, or at once for an
 * {@see UnrecoverableProcessStartException}. While a retry remains
 * (`willRetry()`), the event stays `routed`.
 *
 * The reason is the category of the {@see ProcessStartFailedException}
 * (unwrapped from Messenger's {@see HandlerFailedException}); any other
 * throwable is `start_failed`, never its message. One conditional update
 * from `routed` ({@see EventStore::failStart()}): an event that meanwhile
 * became `started` stays untouched. Messages of other classes are ignored.
 *
 * Default priority 0 runs after Messenger's retry listener (priority 100),
 * which decides `willRetry()`. A failure of the update itself is logged and
 * swallowed, so the worker goes on.
 */
#[AsEventListener(event: WorkerMessageFailedEvent::class)]
final readonly class ProcessStartFailureListener
{
    public const string FAILED_MESSAGE = 'Webhook process start given up: {category}.';
    public const string NOT_SET_MESSAGE = 'Webhook process start given up, the status "failed" could not be set.';

    public function __construct(
        private EventStore $events,
        private LoggerInterface $webhookLogger,
    ) {
    }

    public function __invoke(WorkerMessageFailedEvent $event): void
    {
        $message = $event->getEnvelope()->getMessage();
        if (!$message instanceof StartProcess || $event->willRetry() || !Uuid::isValid($message->eventId)) {
            return;
        }

        $category = self::category($event->getThrowable());
        $context = ['event_id' => $message->eventId, 'category' => $category];
        try {
            $failed = $this->events->failStart(Uuid::fromString($message->eventId), $category);
        } catch (\Throwable $exception) {
            $this->webhookLogger->error(self::NOT_SET_MESSAGE, $context + ['exception_class' => get_debug_type($exception)]);

            return;
        }
        if ($failed) {
            $this->webhookLogger->error(self::FAILED_MESSAGE, $context);
        }
    }

    /**
     * The reason category of a failed start: the one of the
     * {@see ProcessStartFailedException} (also wrapped by Messenger), else
     * `start_failed`.
     */
    public static function category(\Throwable $throwable): string
    {
        if ($throwable instanceof ProcessStartFailedException) {
            return $throwable->category;
        }
        if ($throwable instanceof HandlerFailedException) {
            foreach ($throwable->getWrappedExceptions(ProcessStartFailedException::class, true) as $wrapped) {
                if ($wrapped instanceof ProcessStartFailedException) {
                    return $wrapped->category;
                }
            }
        }

        return ProcessStartFailure::START_FAILED;
    }
}
