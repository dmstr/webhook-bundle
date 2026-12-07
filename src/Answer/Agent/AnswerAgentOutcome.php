<?php

// file generated with AI assistance: Claude Code - 2026-12-07 11:56:08 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\Answer\Agent;

/**
 * How one run of the answer agent ended ({@see AnswerAgentInterface::run()}).
 * The values are short, stable strings that may be stored as the reason of
 * an event; they never carry text of the question, the answer, the agent
 * runtime or a secret.
 */
enum AnswerAgentOutcome: string
{
    /** The text is the answer, also when the agent's answerability gate or a pre-answer rule produced it. */
    case Answered = 'answered';
    /** The agent's injection gate refused the question; there is no text, nothing is posted. */
    case InjectionBlocked = 'injection_blocked';
    /** The agent is not resolvable (id or IRI), disabled, or has no published version: retrying is pointless. */
    case Unavailable = 'agent_unavailable';
    /** A provider, runner, MCP or any other error: worth a retry. */
    case Failed = 'agent_failed';
}
