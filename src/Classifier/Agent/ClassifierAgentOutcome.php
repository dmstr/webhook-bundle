<?php

// file generated with AI assistance: Claude Code - 2026-12-08 10:00:35 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\Classifier\Agent;

/**
 * How one run of the classifier agent ended ({@see ClassifierAgentInterface::classify()}).
 * Short, stable strings; they never carry text of the user message, the
 * model's answer, the agent runtime or a provider.
 */
enum ClassifierAgentOutcome: string
{
    /**
     * The structured answer names one route; the name is passed on as the
     * model returned it, unvalidated against the routes (the bundle checks
     * it against the active routes of the endpoint).
     */
    case Chosen = 'chosen';
    /** A valid structured answer that selects no route. */
    case NoRoute = 'no_route';
    /**
     * No usable structured answer: none at all, schema errors, an agent
     * version without an answer schema, more than one route, a wrong shape.
     */
    case InvalidAnswer = 'invalid_answer';
    /** The agent reference cannot be resolved (unknown, disabled, unpublished): permanent, no retry. */
    case Unavailable = 'unavailable';
    /** A transient failure (provider, runner, network): worth a retry. */
    case Failed = 'failed';
}
