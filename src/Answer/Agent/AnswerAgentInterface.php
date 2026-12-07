<?php

// file generated with AI assistance: Claude Code - 2026-12-07 11:56:08 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\Answer\Agent;

/**
 * The port to the AI agent that answers a question of a webhook event,
 * source-neutral and runtime-neutral.
 *
 * An implementation never throws: every failure becomes a result with an
 * {@see AnswerAgentOutcome}, because the message of a thrown exception would
 * end up in logs and in the process engine and may contain the question,
 * the answer or token context. For the same reason it logs categories and
 * identifiers only, never the question or the answer.
 */
interface AnswerAgentInterface
{
    /** Runs the agent once for the question. Never throws. */
    public function run(AnswerAgentRequest $request): AnswerAgentResult;
}
