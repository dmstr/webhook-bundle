<?php

// file generated with AI assistance: Claude Code - 2026-12-08 10:00:35 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\Classifier\Agent;

/**
 * The port to the AI agent that chooses the route of a webhook event no
 * route rule matched, source-neutral and runtime-neutral.
 *
 * An implementation never throws: every failure becomes a result with a
 * {@see ClassifierAgentOutcome}, because the message of a thrown exception
 * would end up in logs, in Messenger's `ErrorDetailsStamp` and in the
 * failure transport, and may contain the user message, the model's answer
 * or provider text. For the same reason it logs categories and identifiers
 * only, never the user message or the answer.
 *
 * The bundle builds the user message ({@see ClassifierAgentRequest::$userMessage})
 * and validates the chosen route name itself; an implementation only runs
 * the agent once and maps its structured answer onto the result.
 */
interface ClassifierAgentInterface
{
    /** Runs the classifier agent once for the event. Never throws. */
    public function classify(ClassifierAgentRequest $request): ClassifierAgentResult;
}
