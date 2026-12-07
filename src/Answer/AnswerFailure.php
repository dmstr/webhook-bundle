<?php

// file generated with AI assistance: Claude Code - 2026-12-07 12:12:16 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\Answer;

use Dmstr\Webhook\Answer\Agent\AnswerAgentOutcome;
use Dmstr\Webhook\Answer\Reply\AnswerReplyOutcome;

/**
 * The reason categories of the answer path ({@see AnswerHandler},
 * {@see ErrorAnswerHandler}): stored as `reason` and `error` of an event
 * that ends `failed`, written to `error` before the BPMN error, used as the
 * only message of a `fail` report and named in the error answer.
 *
 * Short, stable strings: they never carry text of the question, the answer,
 * the payload, an exception or a secret. The values of the agent and reply
 * outcomes they stand for are the same strings
 * ({@see AnswerAgentOutcome}, {@see AnswerReplyOutcome}).
 */
enum AnswerFailure: string
{
    /** Another attempt holds the claim of the event; the job is retried after the lease (fail message only, never stored). */
    case Claimed = 'answer_claimed';
    /** The attempt counter exceeds the limit: earlier attempts died without reporting. */
    case AttemptsExhausted = 'answer_attempts_exhausted';
    /** Neither the process variable nor the event's route names an agent. */
    case AgentMissing = 'agent_missing';
    /** The agent is not resolvable, disabled or unpublished. */
    case AgentUnavailable = 'agent_unavailable';
    /** The agent failed (provider, runner, tool); retried up to the limit. */
    case AgentFailed = 'agent_failed';
    /** The agent's injection gate refused the question; nothing of the agent is posted. */
    case InjectionBlocked = 'injection_blocked';
    /** The source has no adapter with the note text capability, or the payload carries no note text. */
    case QuestionUnreadable = 'question_unreadable';
    /** No reply port supports the event's source. */
    case ReplyPortMissing = 'reply_port_missing';
    /** The reply connection of the endpoint is missing or unusable. */
    case ReplyConnectionUnusable = 'reply_connection_unusable';
    /** The event's target cannot be answered (kind or reference missing). */
    case ReplyTargetUnsupported = 'reply_target_unsupported';
    /** Posting the answer failed; retried up to the limit. */
    case ReplyFailed = 'reply_failed';
    /** The answer was posted, but the event was not recorded (the claim was lost); logged only. */
    case AnswerNotRecorded = 'answer_not_recorded';
    /** Anything else (e.g. the database), and the category of an error answer without a known one. */
    case AnswerFailed = 'answer_failed';
}
