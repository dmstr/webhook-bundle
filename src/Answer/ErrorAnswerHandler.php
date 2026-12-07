<?php

// file generated with AI assistance: Claude Code - 2026-12-07 12:12:16 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\Answer;

use Dmstr\Flowable\Worker\ExternalWorkerHandlerInterface;
use Dmstr\Flowable\Worker\ExternalWorkerJob;
use Dmstr\Flowable\Worker\ExternalWorkerOutcome;
use Dmstr\Webhook\Answer\Reply\AnswerReplyOutcome;
use Dmstr\Webhook\Entity\WebhookEvent;
use Dmstr\Webhook\Process\AnswerProcess;
use Symfony\Component\Uid\Uuid;

/**
 * The external worker of the error-answer task (topic
 * {@see AnswerProcess::ERROR_ANSWER_TOPIC}), reached through the BPMN error
 * of the answer task: posts one short error answer and ends the event
 * `failed`.
 *
 *  1. The event id variable is missing or no UUID, the event does not exist,
 *     is not `started` or already has a reply reference → `complete`,
 *     nothing posted.
 *  2. Another attempt holds the claim → `fail` with at least one retry after
 *     the lease (`answer_claimed`).
 *  3. The category is the event's `error` when it is an {@see AnswerFailure}
 *     (the answer worker writes it before its BPMN error), `answer_failed`
 *     otherwise.
 *  4. One error answer ({@see self::ERROR_ANSWER_TEMPLATE}: the category and
 *     the process instance id, nothing else; no quote) is posted through the
 *     reply port of the source, sanitized like any body. One attempt, no
 *     retry.
 *  5. The event becomes `failed` with the category and, when the error
 *     answer was posted, its reference; `complete`. When posting fails (no
 *     port, connection, request), the event still ends `failed` without
 *     reference and the job completes: the instance must not hang.
 *
 * Never throws: anything unexpected ends the event `failed` (best effort)
 * and completes the job.
 */
final readonly class ErrorAnswerHandler implements ExternalWorkerHandlerInterface
{
    /**
     * The error answer, in English: the reason category and the process
     * instance id are its only variable parts, so it carries no text of the
     * question, the agent, an exception or a secret.
     */
    public const string ERROR_ANSWER_TEMPLATE = 'Sorry, this question could not be answered (reason: `%s`, process instance: `%s`).';

    /** The process instance id of the error answer when the job names none. */
    public const string UNKNOWN_INSTANCE = 'unknown';

    public const string FAILED_MESSAGE = 'Webhook answer ended failed: {category}.';

    private int $claimLease;

    /**
     * @param int $claimLease setting: seconds an attempt's claim blocks other attempts (at least 1)
     */
    public function __construct(
        private AnswerJobSteps $steps,
        private AnswerSanitizer $sanitizer,
        int $claimLease = AnswerHandler::DEFAULT_CLAIM_LEASE,
    ) {
        $this->claimLease = AnswerJobSteps::assertSetting('claimLease', $claimLease, 1);
    }

    public function topics(): array
    {
        return [AnswerProcess::ERROR_ANSWER_TOPIC];
    }

    /** The error answer of a category and a process instance, before sanitizing. */
    public static function errorAnswer(AnswerFailure $failure, ?string $processInstanceId): string
    {
        return \sprintf(
            self::ERROR_ANSWER_TEMPLATE,
            $failure->value,
            null === $processInstanceId || '' === $processInstanceId ? self::UNKNOWN_INSTANCE : $processInstanceId,
        );
    }

    public function handle(ExternalWorkerJob $job): ExternalWorkerOutcome
    {
        $context = $this->steps->context($job);
        $event = null;
        $failure = AnswerFailure::AnswerFailed;
        $reference = null;
        try {
            $event = $this->steps->openEvent($job, $context);
            if (null === $event) {
                return $this->steps->complete();
            }
            if (null === $this->steps->claim($event, $this->claimLease, $context)) {
                return $this->steps->claimLost($job, $this->claimLease, $context);
            }
            $failure = AnswerFailure::tryFrom((string) $event->getError()) ?? AnswerFailure::AnswerFailed;
            $context['category'] = $failure->value;

            $reference = $this->post($job, $event, $failure, $context);
            $this->end($event->getId(), $failure, $reference, $context);
        } catch (\Throwable $e) {
            $id = $event?->getId() ?? $this->steps->eventId($job);
            if (null !== $id) {
                try {
                    $this->end($id, $failure, $reference, $context, $e);
                } catch (\Throwable) {
                    // Best effort: the event stays `started`; the instance still ends.
                }
            }
        }

        return $this->steps->complete();
    }

    /**
     * Posts the error answer once; its reference, or null when nothing was posted.
     *
     * @param array<string, mixed> $context
     */
    private function post(ExternalWorkerJob $job, WebhookEvent $event, AnswerFailure $failure, array &$context): ?string
    {
        $port = $this->steps->port($event);
        if (null === $port) {
            $context['outcome'] = AnswerFailure::ReplyPortMissing->value;

            return null;
        }
        try {
            $reply = $port->post($event, $this->sanitizer->sanitize(self::errorAnswer($failure, $job->processInstanceId ?? $event->getProcessInstanceId())));
        } catch (\Throwable $e) {
            $context['outcome'] = AnswerReplyOutcome::Failed->value;
            $context += AnswerJobSteps::exceptionContext($e);

            return null;
        }
        $context['outcome'] = $reply->outcome->value;

        return AnswerReplyOutcome::Posted === $reply->outcome ? $reply->reference : null;
    }

    /**
     * Ends the event `failed` with the category and the reference of the
     * posted error answer.
     *
     * @param array<string, mixed> $context
     */
    private function end(Uuid $eventId, AnswerFailure $failure, ?string $reference, array $context, ?\Throwable $exception = null): void
    {
        $context = ['category' => $failure->value, 'replied' => null !== $reference] + $context + AnswerJobSteps::exceptionContext($exception);
        $context['ended'] = $this->steps->events()->fail($eventId, $failure->value, $reference);
        $this->steps->logger()->error(self::FAILED_MESSAGE, $context);
    }
}
