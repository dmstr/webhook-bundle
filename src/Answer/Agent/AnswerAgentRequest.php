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
 * Write tools ({@see self::$writeTools}, since 0.11.0; shape and rules in
 * {@see AnswerWriteTools}): tool name => its additional project arguments
 * (`additional_project_arguments`, list of argument names, each absent,
 * null or {@see self::$projectId}) and its free-text arguments
 * (`free_text_arguments`, list of argument names, required, may be empty),
 * whose values an implementation sanitizes like the posted answer before
 * the tool runs, refusing any value that is not a string or a list of
 * strings, and its allowed arguments (`allowed_arguments`, list of
 * argument names, required since 0.12.0, may be empty), passed as sent.
 * Every argument has one class; an implementation refuses a call of a
 * write tool that carries any other argument, by name, whatever its value.
 * Every write tool is in {@see self::$toolProjectArguments} too; a write
 * tool without a free-text or an allowed declaration is refused. A tool
 * without an entry is a read tool, called as before 0.11.0.
 *
 * The target of the question ({@see self::$targetContext}) is built from
 * the reference columns of the event only, never from its payload; its
 * project id is the same value as {@see self::$projectId}. An
 * implementation tells the model about it in its own system text, next to
 * the agent's instructions, never inside the user message. Null when the
 * event's references do not identify a merge request or an issue of a
 * project: the agent then runs without it.
 *
 * @phpstan-import-type WriteToolMap from AnswerWriteTools
 */
final readonly class AnswerAgentRequest
{
    /**
     * @param string                   $agent                the route's agent: an id or an IRI (WebhookRoute::$agent is "id or IRI", not validated)
     * @param string                   $question             untrusted text of the triggering note
     * @param string|null              $projectId            project of the event; null means no tool call is allowed at all
     * @param array<string, string>    $toolProjectArguments tool name => name of the argument that carries the project
     * @param AnswerTargetContext|null $targetContext        project, kind and number of the question's target; null = none
     * @param WriteToolMap             $writeTools           tool name => additional project arguments, free-text arguments and allowed arguments ({@see AnswerWriteTools}); empty = no write tools
     */
    public function __construct(
        public string $agent,
        public string $question,
        public ?string $projectId,
        public array $toolProjectArguments,
        public ?AnswerTargetContext $targetContext = null,
        public array $writeTools = [],
    ) {
    }
}
