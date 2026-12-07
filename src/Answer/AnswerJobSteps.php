<?php

// file generated with AI assistance: Claude Code - 2026-12-07 12:12:16 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\Answer;

use Dmstr\Flowable\Worker\ExternalWorkerJob;
use Dmstr\Flowable\Worker\ExternalWorkerOutcome;
use Dmstr\Webhook\Answer\Reply\AnswerReplyPortInterface;
use Dmstr\Webhook\Entity\WebhookEvent;
use Dmstr\Webhook\Process\AnswerProcess;
use Dmstr\Webhook\Process\Start\ProcessStartVariables;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Component\Uid\Uuid;

/**
 * The steps both answer workers share ({@see AnswerHandler},
 * {@see ErrorAnswerHandler}): the event of a job, its claim, the reply port
 * of its source, and the reports to the engine with their log lines.
 *
 * The reports follow the rules of the answer path:
 *  - a `fail` never carries 0 retries (that would dead-letter the job), but
 *    at least 1 ({@see self::retries()}); the attempt limit is the event's
 *    own counter, not the engine's retries;
 *  - `complete` and the BPMN error carry no variables (the question never
 *    becomes a process variable, and the BPMN reads none);
 *  - the message of a `fail` is a category of {@see AnswerFailure}, nothing
 *    else, because the runner of dmstr/flowable-bundle logs it and sends it
 *    to the engine.
 *
 * Log lines on the channel `webhook` carry the event id, the process
 * instance id, the job id, the attempt, the category or outcome and the
 * class of an exception; never its message, the payload, the question, the
 * answer or a secret.
 */
final readonly class AnswerJobSteps
{
    public const string NOTHING_TO_DO_MESSAGE = 'Webhook answer skipped: nothing to do.';
    public const string CLAIM_LOST_MESSAGE = 'Webhook answer deferred: claimed by another attempt.';
    public const string RETRY_MESSAGE = 'Webhook answer attempt failed, retrying: {category}.';
    public const string GIVE_UP_MESSAGE = 'Webhook answer given up: {category}.';
    public const string RELEASE_FAILED_MESSAGE = 'Webhook answer claim not released; it expires after the lease.';

    private LoggerInterface $logger;

    /**
     * @param iterable<AnswerReplyPortInterface> $replyPorts the reply ports, one per source; the first that supports an event answers it
     */
    public function __construct(
        private AnswerEventsInterface $events,
        private iterable $replyPorts,
        private ?ClockInterface $clock = null,
        ?LoggerInterface $webhookLogger = null,
    ) {
        $this->logger = $webhookLogger ?? new NullLogger();
    }

    public function events(): AnswerEventsInterface
    {
        return $this->events;
    }

    public function logger(): LoggerInterface
    {
        return $this->logger;
    }

    /**
     * The log context of a job.
     *
     * @return array<string, mixed>
     */
    public function context(ExternalWorkerJob $job): array
    {
        return [
            'event_id' => null,
            'process_instance_id' => $job->processInstanceId,
            'job_id' => $job->id,
            'topic' => $job->topic,
        ];
    }

    /** The event id of the job's process variable, null when it is missing or no UUID. */
    public function eventId(ExternalWorkerJob $job): ?Uuid
    {
        $value = $job->variable(ProcessStartVariables::EVENT_ID);

        return \is_string($value) && Uuid::isValid($value) ? Uuid::fromString($value) : null;
    }

    /**
     * The open event of a job: read fresh, `started` and without reply
     * reference. Null (and a `debug` line) when the event id is missing or
     * invalid, the event does not exist, is in any other status or already
     * has a reply reference: nothing to do, which makes a late or repeated
     * job harmless.
     *
     * @param array<string, mixed> $context the log context; gets the event id
     */
    public function openEvent(ExternalWorkerJob $job, array &$context): ?WebhookEvent
    {
        $id = $this->eventId($job);
        if (null === $id) {
            $this->logger->debug(self::NOTHING_TO_DO_MESSAGE, $context);

            return null;
        }
        $context['event_id'] = $id->toRfc4122();

        $event = $this->events->load($id);
        if (null === $event || WebhookEvent::STATUS_STARTED !== $event->getStatus() || null !== $event->getReplyReference()) {
            $this->logger->debug(self::NOTHING_TO_DO_MESSAGE, $context + [
                'status' => $event?->getStatus(),
                'replied' => null !== $event?->getReplyReference(),
            ]);

            return null;
        }

        return $event;
    }

    /**
     * Claims the event for this attempt; null when another attempt holds
     * the claim.
     *
     * @param array<string, mixed> $context the log context; gets the attempt
     */
    public function claim(WebhookEvent $event, int $leaseSeconds, array &$context): ?AnswerClaim
    {
        $claimedAt = $this->clock?->now() ?? new \DateTimeImmutable();
        $attempt = $this->events->claim($event->getId(), $claimedAt, $leaseSeconds);
        if (null === $attempt) {
            return null;
        }
        $context['attempt'] = $attempt;

        return new AnswerClaim($event->getId(), $claimedAt, $attempt);
    }

    /** The first reply port that supports the event's source, null for none. */
    public function port(WebhookEvent $event): ?AnswerReplyPortInterface
    {
        foreach ($this->replyPorts as $port) {
            if ($port->supports($event)) {
                return $port;
            }
        }

        return null;
    }

    /**
     * Another attempt holds the claim: retry after the lease, without
     * touching the event (its counter stays).
     *
     * @param array<string, mixed> $context
     */
    public function claimLost(ExternalWorkerJob $job, int $leaseSeconds, array $context): ExternalWorkerOutcome
    {
        $this->logger->debug(self::CLAIM_LOST_MESSAGE, $context + ['category' => AnswerFailure::Claimed->value]);

        return $this->fail($job, $leaseSeconds, AnswerFailure::Claimed);
    }

    /**
     * A retryable failure of a claimed attempt: release the claim without a
     * category, so the retry claims the event at once, and report a `fail`
     * with at least one retry after $delaySeconds.
     *
     * @param array<string, mixed> $context
     */
    public function retry(ExternalWorkerJob $job, AnswerClaim $claim, AnswerFailure $failure, int $delaySeconds, array $context, ?\Throwable $exception = null): ExternalWorkerOutcome
    {
        $this->release($claim, null);
        $this->logger->warning(self::RETRY_MESSAGE, $context + ['category' => $failure->value] + self::exceptionContext($exception));

        return $this->fail($job, $delaySeconds, $failure);
    }

    /**
     * A failure before the attempt is known (no claim): a `fail` with at
     * least one retry after $delaySeconds.
     *
     * @param array<string, mixed> $context
     */
    public function retryUnclaimed(ExternalWorkerJob $job, AnswerFailure $failure, int $delaySeconds, array $context, ?\Throwable $exception = null): ExternalWorkerOutcome
    {
        $this->logger->warning(self::RETRY_MESSAGE, $context + ['category' => $failure->value] + self::exceptionContext($exception));

        return $this->fail($job, $delaySeconds, $failure);
    }

    /**
     * The answer path gives up: release the claim with the category in
     * `error` (the error answer reads it from there) and raise the BPMN
     * error the boundary event catches, without variables.
     *
     * @param array<string, mixed> $context
     */
    public function giveUp(AnswerClaim $claim, AnswerFailure $failure, array $context, ?\Throwable $exception = null): ExternalWorkerOutcome
    {
        $this->release($claim, $failure);
        $this->logger->warning(self::GIVE_UP_MESSAGE, $context + ['category' => $failure->value] + self::exceptionContext($exception));

        return ExternalWorkerOutcome::bpmnError(AnswerProcess::ERROR_CODE);
    }

    /** The job is done, without variables. */
    public function complete(): ExternalWorkerOutcome
    {
        return ExternalWorkerOutcome::complete();
    }

    /**
     * The exception's class for a log context, never its message.
     *
     * @return array<string, string>
     */
    public static function exceptionContext(?\Throwable $exception): array
    {
        return null === $exception ? [] : ['exception_class' => $exception::class];
    }

    /**
     * Checks a setting of a handler at construction (a wiring error, never
     * a failure of a job).
     *
     * @throws \InvalidArgumentException when $value is below $minimum
     */
    public static function assertSetting(string $name, int $value, int $minimum): int
    {
        if ($value < $minimum) {
            throw new \InvalidArgumentException(\sprintf('The answer worker setting "%s" must be at least %d.', $name, $minimum));
        }

        return $value;
    }

    /** At least one retry, so a `fail` never dead-letters the job. */
    public static function retries(ExternalWorkerJob $job): int
    {
        return max(1, $job->retries);
    }

    /** An ISO-8601 duration of whole seconds, e.g. `PT30S`. */
    public static function duration(int $seconds): string
    {
        return \sprintf('PT%dS', max(0, $seconds));
    }

    private function fail(ExternalWorkerJob $job, int $delaySeconds, AnswerFailure $failure): ExternalWorkerOutcome
    {
        return ExternalWorkerOutcome::fail(
            retries: self::retries($job),
            retryTimeout: self::duration($delaySeconds),
            message: $failure->value,
        );
    }

    /** Best effort: a claim that cannot be released expires after the lease. */
    private function release(AnswerClaim $claim, ?AnswerFailure $failure): void
    {
        try {
            $this->events->release($claim->eventId, $claim->claimedAt, $failure?->value);
        } catch (\Throwable $e) {
            $this->logger->warning(self::RELEASE_FAILED_MESSAGE, [
                'event_id' => $claim->eventId->toRfc4122(),
                'attempt' => $claim->attempt,
                'category' => $failure?->value,
            ] + self::exceptionContext($e));
        }
    }
}
