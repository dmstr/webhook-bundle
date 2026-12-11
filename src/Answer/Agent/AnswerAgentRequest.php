<?php

// file generated with AI assistance: Claude Code - 2026-12-07 11:56:08 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\Answer\Agent;

/**
 * One question for the answer agent ({@see AnswerAgentInterface::run()}).
 *
 * The question is untrusted text of the triggering note: an implementation
 * passes it to the model only as the one user message of the run, never in
 * instructions, variables or a system prompt, and never logs it.
 *
 * Tool calls are restricted to the event's project: every tool the agent may
 * call is named in {@see self::$toolProjectArguments} with the argument that
 * carries the project, and that argument must equal {@see self::$projectId}.
 * A tool missing from the map, an empty map or a null project refuses every
 * call (fail-closed).
 *
 * The target of the question ({@see self::$targetContext}) is built from
 * the reference columns of the event only, never from its payload; its
 * project id is the same value as {@see self::$projectId}. An
 * implementation tells the model about it in its own system text, next to
 * the agent's instructions, never inside the user message. Null when the
 * event's references do not identify a merge request or an issue of a
 * project: the agent then runs without it.
 */
final readonly class AnswerAgentRequest
{
    /**
     * @param string                   $agent                the route's agent: an id or an IRI (WebhookRoute::$agent is "id or IRI", not validated)
     * @param string                   $question             untrusted text of the triggering note
     * @param string|null              $projectId            project of the event; null means no tool call is allowed at all
     * @param array<string, string>    $toolProjectArguments tool name => name of the argument that carries the project
     * @param AnswerTargetContext|null $targetContext        project, kind and number of the question's target; null = none
     */
    public function __construct(
        public string $agent,
        public string $question,
        public ?string $projectId,
        public array $toolProjectArguments,
        public ?AnswerTargetContext $targetContext = null,
    ) {
    }
}
