<?php

// file generated with AI assistance: Claude Code - 2026-12-07 11:56:08 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\Answer\Agent;

/**
 * The result of one run of the answer agent: an {@see AnswerAgentOutcome}
 * and, for {@see AnswerAgentOutcome::Answered} only, the answer text.
 *
 * {@see self::answered()} is the one place that decides what an answer is:
 * an empty or whitespace-only text is none, so it returns the result of
 * {@see self::failed()} instead. A result with the outcome `Answered`
 * therefore always carries a text with at least one non-whitespace
 * character, and implementations need no check of their own.
 */
final readonly class AnswerAgentResult
{
    private function __construct(
        public AnswerAgentOutcome $outcome,
        /** The answer; non-empty only for {@see AnswerAgentOutcome::Answered}, null otherwise. */
        public ?string $text = null,
    ) {
    }

    /**
     * The answer $text, unchanged; {@see self::failed()} when $text is empty
     * or whitespace only.
     */
    public static function answered(string $text): self
    {
        if ('' === trim($text)) {
            return self::failed();
        }

        return new self(AnswerAgentOutcome::Answered, $text);
    }

    public static function injectionBlocked(): self
    {
        return new self(AnswerAgentOutcome::InjectionBlocked);
    }

    public static function unavailable(): self
    {
        return new self(AnswerAgentOutcome::Unavailable);
    }

    public static function failed(): self
    {
        return new self(AnswerAgentOutcome::Failed);
    }
}
