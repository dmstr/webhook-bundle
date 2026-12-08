<?php

// file generated with AI assistance: Claude Code - 2026-12-08 10:00:35 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\Classifier\Agent;

/**
 * The result of one run of the classifier agent: a
 * {@see ClassifierAgentOutcome} and, for {@see ClassifierAgentOutcome::Chosen}
 * only, the route name of the structured answer.
 *
 * The route name is the only value that comes from the model, and it is
 * not validated here: the bundle accepts it only when it is exactly the
 * name of one active route of the endpoint. No free text, no exception
 * text, no provider text.
 */
final readonly class ClassifierAgentResult
{
    private function __construct(
        public ClassifierAgentOutcome $outcome,
        /** The chosen route name as the model returned it; null unless {@see ClassifierAgentOutcome::Chosen}. */
        public ?string $routeName = null,
    ) {
    }

    /** The structured answer names the route $routeName (unvalidated; may even be empty). */
    public static function chosen(string $routeName): self
    {
        return new self(ClassifierAgentOutcome::Chosen, $routeName);
    }

    public static function noRoute(): self
    {
        return new self(ClassifierAgentOutcome::NoRoute);
    }

    public static function invalidAnswer(): self
    {
        return new self(ClassifierAgentOutcome::InvalidAnswer);
    }

    public static function unavailable(): self
    {
        return new self(ClassifierAgentOutcome::Unavailable);
    }

    public static function failed(): self
    {
        return new self(ClassifierAgentOutcome::Failed);
    }
}
