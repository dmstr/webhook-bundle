<?php

// file generated with AI assistance: Claude Code - 2026-12-07 12:12:16 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\Answer;

use Dmstr\Flowable\Worker\ExternalWorkerHandlerInterface;
use Dmstr\Flowable\Worker\ExternalWorkerJob;
use Dmstr\Flowable\Worker\ExternalWorkerOutcome;
use Dmstr\Webhook\Adapter\TriggeringNoteTextInterface;
use Dmstr\Webhook\Adapter\WebhookAdapterRegistry;
use Dmstr\Webhook\Answer\Agent\AnswerAgentInterface;
use Dmstr\Webhook\Answer\Agent\AnswerAgentOutcome;
use Dmstr\Webhook\Answer\Agent\AnswerAgentRequest;
use Dmstr\Webhook\Answer\Agent\AnswerTargetContext;
use Dmstr\Webhook\Answer\Agent\AnswerWriteTools;
use Dmstr\Webhook\Answer\Reply\AnswerReplyOutcome;
use Dmstr\Webhook\Answer\Reply\AnswerReplyPortInterface;
use Dmstr\Webhook\Entity\WebhookEvent;
use Dmstr\Webhook\Process\AnswerProcess;
use Dmstr\Webhook\Process\Start\ProcessStartVariables;

/**
 * The external worker of the answer task (topic
 * {@see AnswerProcess::ANSWER_TOPIC}): reads the question of the event, runs
 * the agent and posts its answer to the source.
 *
 * State table of {@see self::handle()}:
 *
 *  1. The event id variable is missing or no UUID, the event does not exist,
 *     is not `started` or already has a reply reference → `complete`,
 *     nothing posted (a repeated job is harmless).
 *  2. Another attempt holds the claim → `fail` with at least one retry after
 *     the lease (`answer_claimed`); the counter is unchanged.
 *  3. The claim's attempt counter is above $maxAttempts (earlier attempts
 *     died without reporting) → BPMN error, `answer_attempts_exhausted`.
 *  4. No retry helps → BPMN error: no agent (`agent_missing`), the agent is
 *     unavailable (`agent_unavailable`), the question is unreadable
 *     (`question_unreadable`), no reply port supports the source
 *     (`reply_port_missing`), the reply connection is unusable
 *     (`reply_connection_unusable`), the target is unsupported
 *     (`reply_target_unsupported`).
 *  5. The injection gate refused the question → BPMN error,
 *     `injection_blocked`; nothing is posted.
 *  6. The agent failed (`agent_failed`) or posting failed (`reply_failed`),
 *     and so does anything unexpected (`answer_failed`): below $maxAttempts
 *     → `fail` with at least one retry after $retryDelay; at the limit → BPMN
 *     error.
 *  7. Answered → the sanitized answer is posted with the sanitized quote of
 *     the question, the event becomes `completed` with the reply reference,
 *     `complete`. When the record fails (the claim was lost after posting),
 *     still `complete`, logged as `answer_not_recorded`: never posted twice.
 *
 * Before every BPMN error the claim is released with the category (the
 * error answer reads it from `error`), before every retry without one (the
 * retry claims at once). The question is read from the stored payload
 * through the adapter's {@see TriggeringNoteTextInterface} and passed only
 * as {@see AnswerAgentRequest::$question}: never a process variable, a log
 * line or a report to the engine. Tools are restricted to the event's
 * project; write tools ($writeTools, {@see AnswerWriteTools}) also in their
 * additional project arguments, and their free-text arguments are sanitized
 * by the agent before the tool runs. The target of the question (project id, `merge_request` or
 * `issue`, its number) goes to the agent as
 * {@see AnswerAgentRequest::$targetContext}, built from the event's
 * reference columns only; when they do not identify one, the agent runs
 * without it and one `info` line names the failed check. Never throws.
 */
final readonly class AnswerHandler implements ExternalWorkerHandlerInterface
{
    public const int DEFAULT_CLAIM_LEASE = 600;
    public const int DEFAULT_MAX_ATTEMPTS = 3;
    public const int DEFAULT_RETRY_DELAY = 30;

    public const string ANSWERED_MESSAGE = 'Webhook answer posted.';
    public const string NOT_RECORDED_MESSAGE = 'Webhook answer posted but not recorded: {category}.';
    public const string NO_TARGET_CONTEXT_MESSAGE = 'Webhook answer runs without target context: {case}.';

    private int $claimLease;
    private int $maxAttempts;
    private int $retryDelay;

    /** @var array<string, string> */
    private array $toolProjectArguments;

    /** @var array<string, array{additional_project_arguments?: list<string>, free_text_arguments: list<string>}> */
    private array $writeTools;

    /**
     * @param int                   $claimLease           setting: seconds an attempt's claim blocks other attempts (at least 1)
     * @param int                   $maxAttempts          setting: attempts per event, the last one gives up instead of retrying (at least 1)
     * @param int                   $retryDelay           setting: seconds before the engine retries a failed attempt (at least 0)
     * @param array<string, string> $toolProjectArguments setting: tool name => name of the argument that carries the project
     * @param array<string, array{additional_project_arguments?: list<string>, free_text_arguments: list<string>}> $writeTools setting: write tool name => its additional project arguments and free-text arguments ({@see AnswerWriteTools}); every write tool is in $toolProjectArguments
     */
    public function __construct(
        private AnswerJobSteps $steps,
        private AnswerAgentInterface $agent,
        private WebhookAdapterRegistry $adapters,
        private AnswerSanitizer $sanitizer,
        int $claimLease = self::DEFAULT_CLAIM_LEASE,
        int $maxAttempts = self::DEFAULT_MAX_ATTEMPTS,
        int $retryDelay = self::DEFAULT_RETRY_DELAY,
        array $toolProjectArguments = [],
        array $writeTools = [],
    ) {
        $this->claimLease = AnswerJobSteps::assertSetting('claimLease', $claimLease, 1);
        $this->maxAttempts = AnswerJobSteps::assertSetting('maxAttempts', $maxAttempts, 1);
        $this->retryDelay = AnswerJobSteps::assertSetting('retryDelay', $retryDelay, 0);
        $this->toolProjectArguments = self::assertToolProjectArguments($toolProjectArguments);
        $this->writeTools = self::assertWriteTools($writeTools, $this->toolProjectArguments);
    }

    /**
     * The setting `toolProjectArguments`, unchanged when every key and every
     * value is a non-empty string.
     *
     * @param array<mixed> $toolProjectArguments
     *
     * @return array<string, string>
     *
     * @throws \InvalidArgumentException otherwise
     */
    private static function assertToolProjectArguments(array $toolProjectArguments): array
    {
        foreach ($toolProjectArguments as $tool => $argument) {
            if (!\is_string($tool) || '' === $tool || !\is_string($argument) || '' === $argument) {
                throw new \InvalidArgumentException('The answer worker setting "toolProjectArguments" maps tool names to argument names, both non-empty strings.');
            }
        }

        return $toolProjectArguments;
    }

    /**
     * The setting `writeTools`, unchanged when it passes the rules of the
     * configuration ({@see AnswerWriteTools::violation()}).
     *
     * @param array<mixed>          $writeTools
     * @param array<string, string> $toolProjectArguments
     *
     * @return array<string, array{additional_project_arguments?: list<string>, free_text_arguments: list<string>}>
     *
     * @throws \InvalidArgumentException otherwise
     */
    private static function assertWriteTools(array $writeTools, array $toolProjectArguments): array
    {
        $violation = AnswerWriteTools::violation($writeTools, $toolProjectArguments);
        if (null !== $violation) {
            throw new \InvalidArgumentException(\sprintf('The answer worker setting "writeTools" is invalid: %s.', $violation));
        }

        /** @var array<string, array{additional_project_arguments?: list<string>, free_text_arguments: list<string>}> $writeTools */
        return $writeTools;
    }

    public function topics(): array
    {
        return [AnswerProcess::ANSWER_TOPIC];
    }

    public function handle(ExternalWorkerJob $job): ExternalWorkerOutcome
    {
        $context = $this->steps->context($job);
        $claim = null;
        try {
            $event = $this->steps->openEvent($job, $context);
            if (null === $event) {
                return $this->steps->complete();
            }
            $claim = $this->steps->claim($event, $this->claimLease, $context);
            if (null === $claim) {
                return $this->steps->claimLost($job, $this->claimLease, $context);
            }

            return $this->answer($job, $event, $claim, $context);
        } catch (\Throwable $e) {
            return null === $claim
                ? $this->steps->retryUnclaimed($job, AnswerFailure::AnswerFailed, $this->retryDelay, $context, $e)
                : $this->retryOrGiveUp($job, $claim, AnswerFailure::AnswerFailed, $context, $e);
        }
    }

    /**
     * Steps 3 to 7 of the class comment, for a claimed event.
     *
     * @param array<string, mixed> $context
     */
    private function answer(ExternalWorkerJob $job, WebhookEvent $event, AnswerClaim $claim, array $context): ExternalWorkerOutcome
    {
        if ($claim->attempt > $this->maxAttempts) {
            return $this->steps->giveUp($claim, AnswerFailure::AttemptsExhausted, $context);
        }
        $agent = $this->agentReference($job, $event);
        if (null === $agent) {
            return $this->steps->giveUp($claim, AnswerFailure::AgentMissing, $context);
        }
        $question = $this->question($event);
        if (null === $question) {
            return $this->steps->giveUp($claim, AnswerFailure::QuestionUnreadable, $context);
        }
        $port = $this->steps->port($event);
        if (null === $port) {
            return $this->steps->giveUp($claim, AnswerFailure::ReplyPortMissing, $context);
        }

        $result = $this->agent->run(new AnswerAgentRequest($agent, $question, $event->getProjectId(), $this->toolProjectArguments, $this->targetContext($event, $context), $this->writeTools));
        $context['outcome'] = $result->outcome->value;

        return match ($result->outcome) {
            AnswerAgentOutcome::Unavailable => $this->steps->giveUp($claim, AnswerFailure::AgentUnavailable, $context),
            AnswerAgentOutcome::InjectionBlocked => $this->steps->giveUp($claim, AnswerFailure::InjectionBlocked, $context),
            AnswerAgentOutcome::Failed => $this->retryOrGiveUp($job, $claim, AnswerFailure::AgentFailed, $context),
            AnswerAgentOutcome::Answered => $this->post($job, $event, $claim, $port, (string) $result->text, $question, $context),
        };
    }

    /**
     * Posts the answer and records it (step 7), or reports the reply
     * failure (steps 4 and 6).
     *
     * @param array<string, mixed> $context
     */
    private function post(ExternalWorkerJob $job, WebhookEvent $event, AnswerClaim $claim, AnswerReplyPortInterface $port, string $answer, string $question, array $context): ExternalWorkerOutcome
    {
        $quote = $this->sanitizer->quote($question);
        $reply = $port->post($event, $this->sanitizer->sanitize($answer), '' === $quote ? null : $quote);
        $context['outcome'] = $reply->outcome->value;

        if (AnswerReplyOutcome::Posted !== $reply->outcome || null === $reply->reference) {
            return match ($reply->outcome) {
                AnswerReplyOutcome::ConnectionUnusable => $this->steps->giveUp($claim, AnswerFailure::ReplyConnectionUnusable, $context),
                AnswerReplyOutcome::TargetUnsupported => $this->steps->giveUp($claim, AnswerFailure::ReplyTargetUnsupported, $context),
                default => $this->retryOrGiveUp($job, $claim, AnswerFailure::ReplyFailed, $context),
            };
        }

        // Posted: whatever happens now, the job completes, so nothing is posted twice.
        try {
            $recorded = $this->steps->events()->record($claim->eventId, $claim->claimedAt, $reply->reference);
            $exception = null;
        } catch (\Throwable $e) {
            $recorded = false;
            $exception = $e;
        }
        if ($recorded) {
            $this->steps->logger()->info(self::ANSWERED_MESSAGE, $context);
        } else {
            $this->steps->logger()->warning(self::NOT_RECORDED_MESSAGE, $context + ['category' => AnswerFailure::AnswerNotRecorded->value] + AnswerJobSteps::exceptionContext($exception));
        }

        return $this->steps->complete();
    }

    /**
     * Step 6: a retry below the attempt limit, the BPMN error at it.
     *
     * @param array<string, mixed> $context
     */
    private function retryOrGiveUp(ExternalWorkerJob $job, AnswerClaim $claim, AnswerFailure $failure, array $context, ?\Throwable $exception = null): ExternalWorkerOutcome
    {
        return $claim->attempt < $this->maxAttempts
            ? $this->steps->retry($job, $claim, $failure, $this->retryDelay, $context, $exception)
            : $this->steps->giveUp($claim, $failure, $context, $exception);
    }

    /**
     * The agent: the process variable {@see ProcessStartVariables::AGENT},
     * or the agent of the event's route when the job carries none.
     */
    private function agentReference(ExternalWorkerJob $job, WebhookEvent $event): ?string
    {
        $agent = $job->variable(ProcessStartVariables::AGENT);
        if (!\is_string($agent) || '' === trim($agent)) {
            $agent = $this->steps->events()->routeAgent($event);
        }

        return null === $agent || '' === trim($agent) ? null : $agent;
    }

    /**
     * The target of the question from the event's reference columns (never
     * from the payload): its project id is the very value the tool guard
     * allows. When the columns do not identify a merge request or an issue
     * of a project, null and one log record that names the failed check and
     * the event id only; the agent then runs without the context, as before.
     *
     * @param array<string, mixed> $context
     */
    private function targetContext(WebhookEvent $event, array $context): ?AnswerTargetContext
    {
        $projectId = $event->getProjectId();
        $targetKind = $event->getTargetKind();
        $targetId = $event->getTargetId();
        $rejection = AnswerTargetContext::rejection($event->getProjectKind(), $projectId, $targetKind, $targetId);
        if (null !== $rejection || null === $projectId || null === $targetKind || null === $targetId) {
            $this->steps->logger()->info(self::NO_TARGET_CONTEXT_MESSAGE, ['event_id' => $context['event_id'] ?? null, 'case' => $rejection]);

            return null;
        }

        return new AnswerTargetContext($projectId, $targetKind, $targetId);
    }

    /** The text of the triggering note, through the capability of the source's adapter. */
    private function question(WebhookEvent $event): ?string
    {
        $adapter = $this->adapters->get($event->getEndpoint()->getSourceType());

        return $adapter instanceof TriggeringNoteTextInterface ? $adapter->triggeringNoteText($event->getPayload()) : null;
    }
}
