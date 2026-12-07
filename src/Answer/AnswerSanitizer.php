<?php

// file generated with AI assistance: Claude Code - 2026-12-07 11:54:23 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\Answer;

/**
 * Makes untrusted Markdown (a model answer, or a question quoted back) safe
 * to post as a GitLab note of the bot user: GitLab neither executes a quick
 * action from it, nor notifies anyone through a mention, nor loads a remote
 * resource when it renders it.
 *
 * One defusing technique for quick actions and mentions: a zero-width space
 * U+200B ({@see self::MARK}), invisible when rendered, in text and in code
 * alike.
 *  - Quick action: a line whose first non-blank character, after any
 *    blockquote (`>`), list (`-`, `*`, `+`, `1.`, `1)`), task (`[ ]`) or
 *    table (`|`) markers, is `/` followed by a letter gets the mark before
 *    the slash: `/close` becomes `\u{200B}/close`, `> - /merge` becomes
 *    `> - \u{200B}/merge`. GitLab executes a quick action only from a line
 *    that starts with the slash; the rest of the rule is conservative.
 *  - Mention: every `@` that is not preceded by an ASCII letter or digit
 *    gets the mark after it: `@all` becomes `@\u{200B}all`, `(@group/sub)`
 *    becomes `(@\u{200B}group/sub)`. An e-mail address (`a@b.de`) is no
 *    mention for GitLab and stays as it is. The HTML entities of `@`
 *    (`&#64;`, `&#x40;`, `&commat;`) become a marked `@`.
 *
 * Code is displayed literally and stays unchanged, with two deliberately
 * conservative readings, because a misread code region would let a quick
 * action or mention pass:
 *  - fenced code blocks (``` or ~~~, closed by a fence of the same character
 *    and at least the same length, or by the end of the text: an unclosed
 *    fence is code to the end, as GitLab renders it) are recognised only
 *    when the opening fence starts in column 0 (never inside a list item or
 *    blockquote, whose end would end the block) and the line is not inside
 *    an HTML block (where a fence line is no fence). One change is made
 *    inside them: a line that starts in column 0 with a command-shaped word
 *    (`/close`, `/assign me`, not `/usr/bin/env`) gets the mark, because
 *    GitLab's quick action extractor skips only some fenced blocks
 *    (backtick fences in column 0 closed by exactly three backticks);
 *  - inline code spans are recognised only within one line, with the same
 *    backtick run on both sides, when the opening run is not escaped, its
 *    content holds no `|` (a table cell boundary) and nothing before it in
 *    the paragraph (`<`, `](`, `]:`) could start an HTML tag, a link
 *    destination or a definition that swallows the opening backtick; and
 *    never inside an HTML block. Everything else is text.
 * {@see \Dmstr\Webhook\Adapter\MarkdownMention::withoutCode()} reads code
 * more generously (any indentation, multi-line spans), which is right for
 * deciding whether the bot was mentioned but not for this guard, so it is
 * not reused.
 *
 * Remote content in text: an inline image `![alt](url "title")` and a
 * reference image (`![alt][ref]`, `![alt][]`, `![alt]`) with a definition
 * become their alt text; a definition used only by such images is removed
 * (its line becomes empty). The tags of `img` (replaced by its `alt`),
 * `image`, `picture`, `source`, `video`, `audio`, `track`, `iframe`,
 * `frame`, `frameset`, `object`, `embed`, `applet`, `svg`, `use`, `input`,
 * `link` and `bgsound` are removed. Every `<` that still opens such a tag
 * (unclosed, or spanning lines) becomes `&lt;`, and every `!` still
 * followed by `[` gets the mark, so what is left is text or an ordinary
 * link, never an image. Ordinary links stay.
 *
 * The result has `\n` line endings and valid UTF-8 (invalid bytes are
 * replaced). The pass is repeated until it changes nothing, because a
 * removal can change the block structure; so the result is checked against
 * its own structure and the method is idempotent. A failing `preg_*` call (or any
 * other error) yields {@see self::defensive()}: every line, `@`, `<`, `&`
 * and `[` neutralised, code included, never the unsanitised input.
 *
 * Deliberately not handled: other GitLab references (`#1`, `!1`, `~label`,
 * `%milestone`), which notify nobody but may add cross-reference notes;
 * remote content outside the listed tags (e.g. CSS `url()` in a `style`
 * attribute, diagram blocks such as PlantUML or Kroki); bidirectional
 * control characters; `@` in a URL gets the mark like any other, so such a
 * URL no longer resolves; indented code blocks are read as text, so an `@`
 * in them gets the invisible mark and an image in them its alt text.
 */
final class AnswerSanitizer
{
    /** The zero-width space that defuses a quick action or a mention. */
    public const string MARK = "\u{200B}";

    private const int MAX_ROUNDS = 8;

    private const int TEXT = 0;
    private const int HTML = 1;
    private const int FENCE = 2;
    private const int CODE = 3;

    /** An opening code fence, in column 0 only. */
    private const string FENCE_OPEN = '/^(`{3,}+|~{3,}+)(.*)$/u';

    /** Container markers before a line's first character. */
    private const string CONTAINERS = '(?:[ \t]*+(?:>|[-*+](?=[ \t])|\d{1,9}[.)](?=[ \t])))*+[ \t]*+';

    private const string INLINE_IMAGE = <<<'REGEX'
        /(?<!\\)!\[((?:[^\[\]\\]|\\.)*+)\]\(\s*+(?:<[^<>\n]*+>|(?:[^\s()\\]|\\.|\((?:[^\s()\\]|\\.)*+\))*+)(?:\s++(?:"(?:[^"\\]|\\.)*+"|'(?:[^'\\]|\\.)*+'|\((?:[^()\\]|\\.)*+\)))?\s*+\)/u
        REGEX;

    private const string REFERENCE_IMAGE = '/(?<!\\\\)!\[((?:[^\[\]\\\\]|\\\\.)*+)\](?:\[((?:[^\[\]\\\\]|\\\\.)*+)\])?/u';

    private const string DEFINITION = '/^ {0,3}\[((?:[^\[\]\\\\]|\\\\.)++)\]:/u';

    private const string LABEL = '/\[((?:[^\[\]\\\\]|\\\\.)++)\]/u';

    private const string REMOTE_TAGS = 'img|image|picture|source|video|audio|track|iframe|frame|frameset|object|embed|applet|svg|use|input|link|bgsound';

    private const string QUICK_ACTION = '/^((?:[\s\p{Zs}\x{FEFF}\x{2060}\x{200C}\x{200D}\x{00AD}]|>|[-*+](?=[\s\p{Zs}])|\d{1,9}[.)](?=[\s\p{Zs}])|\[[ xX]\](?=[\s\p{Zs}])|\|)*+)\/(?=\p{L})/u';

    private const string CODE_COMMAND = '/^(?=\/[A-Za-z][A-Za-z0-9_]*+(?:[ \t]|$))/u';

    /**
     * Makes a model answer safe to post as a GitLab note of the bot user. Pure, never throws.
     */
    public function sanitize(string $markdown): string
    {
        try {
            return self::stable(self::normalize($markdown));
        } catch (\Throwable) {
            return self::defensive($markdown);
        }
    }

    /**
     * A sanitized Markdown blockquote of untrusted text (the question), for a note that cannot be
     * a reply in the discussion: at most $maxLength characters of the text (cut with an ellipsis),
     * sanitized like an answer, every line prefixed with "> ". Empty string for empty text.
     *
     * The ellipsis `…` counts towards $maxLength (at least 1). Leading blank
     * lines and trailing whitespace are dropped; an empty line becomes `>`.
     */
    public function quote(string $text, int $maxLength = 500): string
    {
        try {
            $text = self::normalize($text);
            $text = ltrim(rtrim($text), "\n");
            while (1 === preg_match('/^[ \t]*\n/', $text, $match)) {
                $text = substr($text, \strlen($match[0]));
            }
            if ('' === trim($text)) {
                return '';
            }
            $text = self::cut($text, max(1, $maxLength));
            $quoted = self::stable($text);
        } catch (\Throwable) {
            $quoted = self::defensive(mb_substr($text, 0, max(1, $maxLength)));
        }

        return implode("\n", array_map(
            static fn (string $line): string => '' === $line ? '>' : '> '.$line,
            explode("\n", $quoted),
        ));
    }

    private static function normalize(string $text): string
    {
        if (!mb_check_encoding($text, 'UTF-8')) {
            $text = mb_scrub($text, 'UTF-8');
        }

        return str_replace(["\r\n", "\r"], "\n", $text);
    }

    private static function cut(string $text, int $maxLength): string
    {
        if (mb_strlen($text) <= $maxLength) {
            return $text;
        }

        return rtrim(mb_substr($text, 0, $maxLength - 1)).'…';
    }

    /**
     * Repeats the pass until it changes nothing. A removal can change the
     * block structure (e.g. an `<img>` that started an HTML block, so that
     * a fence line in it becomes a real fence); only a text that the pass
     * leaves as it is was checked against its own structure.
     */
    private static function stable(string $text): string
    {
        for ($round = 0; $round < self::MAX_ROUNDS; ++$round) {
            $next = self::run($text);
            if ($next === $text) {
                return $text;
            }
            $text = $next;
        }

        throw new \UnexpectedValueException('The sanitizer did not reach a stable result.');
    }

    private static function run(string $text): string
    {
        if ('' === $text) {
            return '';
        }

        $lines = explode("\n", $text);
        $kinds = self::classify($lines);
        $definitions = self::definitions($lines, $kinds);
        $used = [];
        $paragraph = '';

        foreach ($lines as $i => $line) {
            if (self::FENCE === $kinds[$i]) {
                $paragraph = '';
                continue;
            }
            if (self::CODE === $kinds[$i]) {
                $paragraph = '';
                $lines[$i] = self::replace(self::CODE_COMMAND, self::MARK, $line);
                continue;
            }
            if ('' === trim($line, " \t")) {
                $paragraph = '';
                continue;
            }

            $out = '';
            foreach (self::segments($line, $paragraph, self::HTML === $kinds[$i]) as [$segment, $code]) {
                if ($code) {
                    $out .= $segment;
                    continue;
                }
                $paragraph .= $segment;
                $out .= self::text($segment, $definitions, $used);
            }
            $paragraph .= "\n";
            $lines[$i] = self::replace(self::QUICK_ACTION, '$1'.self::MARK.'/', $out);
        }

        return implode("\n", self::removeImageDefinitions($lines, $kinds, $definitions, $used));
    }

    /**
     * The kind of every line: fence line, fenced code, text in an HTML
     * block, or other text.
     *
     * @param list<string> $lines
     *
     * @return array<int, int>
     */
    private static function classify(array $lines): array
    {
        $kinds = [];
        $fence = null;
        /** @var list<string>|null $htmlEnd null outside an HTML block, [] for one ended by a blank line */
        $htmlEnd = null;

        foreach ($lines as $i => $line) {
            if (null !== $fence) {
                $kinds[$i] = self::CODE;
                if (null !== self::match('/^ {0,3}'.preg_quote($fence[0], '/').'{'.$fence[1].',}+[ \t]*$/u', $line)) {
                    $kinds[$i] = self::FENCE;
                    $fence = null;
                }
                continue;
            }
            if (null !== $htmlEnd) {
                $kinds[$i] = self::HTML;
                if ([] === $htmlEnd ? '' === trim($line, " \t") : self::containsAny($line, $htmlEnd)) {
                    $htmlEnd = null;
                }
                continue;
            }
            // An info string after a backtick fence may not contain a backtick.
            $match = self::match(self::FENCE_OPEN, $line);
            if (null !== $match && !('`' === $match[1][0] && str_contains($match[2], '`'))) {
                $kinds[$i] = self::FENCE;
                $fence = [$match[1][0], \strlen($match[1])];
                continue;
            }
            $htmlEnd = self::htmlBlockEnd($line);
            $kinds[$i] = null === $htmlEnd ? self::TEXT : self::HTML;
            if (null !== $htmlEnd && [] !== $htmlEnd && self::containsAny($line, $htmlEnd)) {
                $htmlEnd = null;
            }
        }

        return $kinds;
    }

    /**
     * How an HTML block that this line may start ends (the end strings of
     * CommonMark's conditions 1 to 5, or [] for a blank line), null when
     * the line starts none. Generous: any tag-like start after container
     * markers counts.
     *
     * @return list<string>|null
     */
    private static function htmlBlockEnd(string $line): ?array
    {
        $match = self::match('/^'.self::CONTAINERS.'(<.*)$/u', $line);
        if (null === $match) {
            return null;
        }
        $start = $match[1];

        return match (true) {
            str_starts_with($start, '<!--') => ['-->'],
            str_starts_with($start, '<?') => ['?>'],
            str_starts_with($start, '<![CDATA[') => [']]>'],
            null !== self::match('/^<![A-Za-z]/u', $start) => ['>'],
            null !== self::match('/^<(?:script|pre|style|textarea)(?:[\s>]|$)/iu', $start) => ['</script>', '</pre>', '</style>', '</textarea>'],
            null !== self::match('/^<\/?[A-Za-z]/u', $start) => [],
            default => null,
        };
    }

    /**
     * @param list<string> $needles
     */
    private static function containsAny(string $line, array $needles): bool
    {
        $line = strtolower($line);
        foreach ($needles as $needle) {
            if (str_contains($line, $needle)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The normalised labels of the link reference definitions on text
     * lines, with their line numbers.
     *
     * @param list<string>     $lines
     * @param array<int, int>  $kinds
     *
     * @return array<string, list<int>>
     */
    private static function definitions(array $lines, array $kinds): array
    {
        $definitions = [];
        foreach ($lines as $i => $line) {
            $match = self::TEXT === $kinds[$i] ? self::match(self::DEFINITION, $line) : null;
            if (null !== $match) {
                $definitions[self::label($match[1])][] = $i;
            }
        }

        return $definitions;
    }

    private static function label(string $label): string
    {
        return mb_strtolower(trim(self::replace('/\s++/u', ' ', $label)));
    }

    /**
     * The line split into text and trusted inline code spans.
     *
     * @return list<array{string, bool}> segments with "is code"
     */
    private static function segments(string $line, string $paragraph, bool $inHtml): array
    {
        $segments = [];
        $length = \strlen($line);
        $textStart = 0;
        $before = $paragraph;
        $i = 0;
        while ($i < $length) {
            if ('`' !== $line[$i]) {
                ++$i;
                continue;
            }
            $run = strspn($line, '`', $i);
            $prefix = $before.substr($line, $textStart, $i - $textStart);
            $trusted = !$inHtml
                && (0 === $i || '\\' !== $line[$i - 1])
                && !str_contains($prefix, '<') && !str_contains($prefix, '](') && !str_contains($prefix, ']:');
            if ($trusted) {
                $close = self::closingRun($line, $i + $run, $run);
                if (null !== $close && !str_contains(substr($line, $i + $run, $close - $i - $run), '|')) {
                    if ($i > $textStart) {
                        $segments[] = [substr($line, $textStart, $i - $textStart), false];
                    }
                    $before = $prefix;
                    $segments[] = [substr($line, $i, $close + $run - $i), true];
                    $i = $textStart = $close + $run;
                    continue;
                }
            }
            $i += $run;
        }
        if ($textStart < $length) {
            $segments[] = [substr($line, $textStart), false];
        }

        return $segments;
    }

    /** The offset of the next backtick run of exactly this length, or null. */
    private static function closingRun(string $line, int $from, int $run): ?int
    {
        $length = \strlen($line);
        $i = $from;
        while ($i < $length) {
            if ('`' !== $line[$i]) {
                ++$i;
                continue;
            }
            $found = strspn($line, '`', $i);
            if ($found === $run) {
                return $i;
            }
            $i += $found;
        }

        return null;
    }

    /**
     * Sanitizes a text segment: images and remote HTML, then mentions.
     *
     * @param array<string, list<int>> $definitions
     * @param array<string, true>      $used        labels of definitions whose images were removed
     */
    private static function text(string $text, array $definitions, array &$used): string
    {
        // An alt text may itself form a new image (`![![a](b)](c)`).
        for ($round = 0; $round < 8; ++$round) {
            $next = self::replace(self::INLINE_IMAGE, '$1', $text);
            if ($next === $text) {
                break;
            }
            $text = $next;
        }

        $text = self::replaceCallback(self::REFERENCE_IMAGE, static function (array $match) use ($definitions, &$used): string {
            $label = self::label(isset($match[2]) && '' !== $match[2] ? $match[2] : $match[1]);
            if ('' === $label || !isset($definitions[$label])) {
                return $match[0];
            }
            $used[$label] = true;

            return $match[1];
        }, $text);

        $text = self::replaceCallback(
            '/<(\/?)('.self::REMOTE_TAGS.')(?![A-Za-z0-9-])((?:[^>"\']|"[^"]*+"|\'[^\']*+\')*+)>/iu',
            static function (array $match): string {
                if ('' !== $match[1] || 'img' !== strtolower($match[2])) {
                    return '';
                }
                $alt = self::match('/(?<![A-Za-z0-9_-])alt\s*+=\s*+(?:"([^"]*+)"|\'([^\']*+)\'|([^\s"\'=<>`]++))/iu', $match[3]);
                if (null === $alt) {
                    return '';
                }

                return str_replace(['<', '>'], ['&lt;', '&gt;'], ($alt[1] ?? '').($alt[2] ?? '').($alt[3] ?? ''));
            },
            $text,
        );
        $text = self::replace('/<(?=\/?(?:'.self::REMOTE_TAGS.')(?![A-Za-z0-9-]))/iu', '&lt;', $text);
        $text = self::replace('/!(?=\[)/u', '!'.self::MARK, $text);

        $text = self::replace('/&(?:#0*+64|#x0*+40|commat);/iu', '@'.self::MARK, $text);

        return self::replace('/(?<![A-Za-z0-9])@(?!\x{200B})/u', '@'.self::MARK, $text);
    }

    /**
     * Empties the definitions whose images were removed, unless a label on
     * a text line still refers to them.
     *
     * @param list<string>             $lines
     * @param array<int, int>          $kinds
     * @param array<string, list<int>> $definitions
     * @param array<string, true>      $used
     *
     * @return array<int, string>
     */
    private static function removeImageDefinitions(array $lines, array $kinds, array $definitions, array $used): array
    {
        if ([] === $used) {
            return $lines;
        }

        $definitionLines = array_fill_keys(array_merge(...array_values($definitions)), true);
        $referenced = [];
        foreach ($lines as $i => $line) {
            if (self::CODE === $kinds[$i] || self::FENCE === $kinds[$i] || isset($definitionLines[$i])) {
                continue;
            }
            if (false === preg_match_all(self::LABEL, $line, $matches)) {
                throw new \UnexpectedValueException('preg_match_all failed');
            }
            foreach ($matches[1] as $label) {
                $referenced[self::label($label)] = true;
            }
        }

        foreach (array_keys($used) as $label) {
            if (isset($referenced[$label])) {
                continue;
            }
            foreach ($definitions[$label] as $i) {
                $lines[$i] = '';
            }
        }

        return $lines;
    }

    /**
     * The maximally defensive result, without regular expressions: every
     * line starts with the mark, every `@` is marked, `&`, `<` and `[` are
     * escaped (no tag, entity, image or link is left).
     */
    private static function defensive(string $text): string
    {
        if (!mb_check_encoding($text, 'UTF-8')) {
            $text = mb_scrub($text, 'UTF-8');
        }
        $text = str_replace(["\r\n", "\r"], "\n", $text);
        $text = str_replace(['&', '<', '[', '@'], ['&amp;', '&lt;', '&#91;', '@'.self::MARK], $text);

        return self::MARK.str_replace("\n", "\n".self::MARK, $text);
    }

    /**
     * The groups of the first match (unmatched optional groups as ''), or null.
     *
     * @return array<int, string>|null
     */
    private static function match(string $pattern, string $subject): ?array
    {
        $result = preg_match($pattern, $subject, $match);
        if (false === $result) {
            throw new \UnexpectedValueException('preg_match failed');
        }

        return 1 === $result ? $match : null;
    }

    private static function replace(string $pattern, string $replacement, string $subject): string
    {
        return preg_replace($pattern, $replacement, $subject) ?? throw new \UnexpectedValueException('preg_replace failed');
    }

    /**
     * @param callable(array<int|string, string>): string $callback
     */
    private static function replaceCallback(string $pattern, callable $callback, string $subject): string
    {
        return preg_replace_callback($pattern, $callback, $subject) ?? throw new \UnexpectedValueException('preg_replace_callback failed');
    }
}
