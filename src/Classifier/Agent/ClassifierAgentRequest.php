<?php

// file generated with AI assistance: Claude Code - 2026-12-08 10:00:35 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\Classifier\Agent;

/**
 * One classification for the classifier agent ({@see ClassifierAgentInterface::classify()}).
 *
 * The user message is built by the bundle
 * ({@see \Dmstr\Webhook\Classifier\ClassifierMessageBuilder}) and may hold
 * untrusted text of the triggering note, fenced as data: an implementation
 * passes it to the model only as the one user message of the run, never in
 * instructions, variables or a system prompt, and never logs it.
 */
final readonly class ClassifierAgentRequest
{
    /**
     * @param string       $agent       the endpoint's classifier agent reference (free text, e.g. an id or an IRI; not validated)
     * @param string       $userMessage the complete user message of the run, one delimited string
     * @param list<string> $routes      the names of the selectable routes (the active routes of the endpoint)
     */
    public function __construct(
        public string $agent,
        public string $userMessage,
        public array $routes,
    ) {
    }
}
