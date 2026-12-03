<?php

// file generated with AI assistance: Claude Code - 2026-12-03 21:52:40 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\Adapter;

/**
 * Whether a Markdown text (e.g. a GitLab note) mentions a handle.
 *
 * A mention is `@<handle>` as a whole token, case-insensitive:
 *  - the configured handle may be given with or without its leading `@`;
 *  - the character before the `@` is none of `A-Z a-z 0-9 _ . - + / @`
 *    (so an e-mail address `someone@handle.example` is no mention);
 *  - the handle ends the token: the next character is none of
 *    `A-Z a-z 0-9 _ -`, and a `.` counts only when no such character
 *    follows it. A longer handle with the same beginning
 *    (`@handle-two`, `@handle2`, `@handle.bot`) is no mention; a handle at
 *    the end of a sentence (`@handle.`, `@handle?`) and a text that is the
 *    handle alone are;
 *  - occurrences inside fenced code blocks (``` or ~~~, closed by a fence
 *    of the same character and at least the same length, or by the end of
 *    the text) and inside inline code spans (backticks) do not count.
 *    Indented code blocks are not recognised.
 */
final class MarkdownMention
{
    private const string FENCE_OPEN = '/^ {0,3}(`{3,}|~{3,})(.*)$/';

    private function __construct()
    {
    }

    /**
     * @param string $handle the handle, with or without a leading `@`; an
     *                       empty handle is never mentioned
     */
    public static function mentions(string $text, string $handle): bool
    {
        $handle = ltrim(trim($handle), '@');
        if ('' === $handle || '' === $text) {
            return false;
        }

        $pattern = '/(?<![A-Za-z0-9_.+\/@-])@'.preg_quote($handle, '/').'(?![A-Za-z0-9_-])(?!\.[A-Za-z0-9_-])/i';

        return 1 === preg_match($pattern, self::withoutCode($text));
    }

    /** The text without fenced code blocks and inline code spans. */
    public static function withoutCode(string $text): string
    {
        $kept = [];
        $fence = null;
        foreach (preg_split('/\R/', $text) ?: [] as $line) {
            if (null !== $fence) {
                if (1 === preg_match('/^ {0,3}'.preg_quote($fence[0], '/').'{'.\strlen($fence).',}[ \t]*$/', $line)) {
                    $fence = null;
                }
                $kept[] = '';
                continue;
            }
            // An info string after a backtick fence may not contain a backtick.
            if (1 === preg_match(self::FENCE_OPEN, $line, $match) && !('`' === $match[1][0] && str_contains($match[2], '`'))) {
                $fence = $match[1];
                $kept[] = '';
                continue;
            }
            $kept[] = $line;
        }

        // A code span: a run of backticks, its content, the same run again.
        return preg_replace('/(?<!`)(`+)(?!`).+?(?<!`)\1(?!`)/s', ' ', implode("\n", $kept)) ?? '';
    }
}
