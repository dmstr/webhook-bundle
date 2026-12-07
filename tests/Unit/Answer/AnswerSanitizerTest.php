<?php

// file generated with AI assistance: Claude Code - 2026-12-07 11:54:23 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\Tests\Unit\Answer;

use Dmstr\Webhook\Answer\AnswerSanitizer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * {@see AnswerSanitizer}: quick actions, mentions and remote content are
 * defused, code stays, the result is stable, and a failing regular
 * expression yields the defensive result.
 */
final class AnswerSanitizerTest extends TestCase
{
    private const string M = AnswerSanitizer::MARK;

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function quickActions(): iterable
    {
        $m = self::M;

        yield 'at line start' => ['/close', $m.'/close'];
        yield 'with an argument' => ['/assign @someone', $m.'/assign @'.$m.'someone'];
        yield 'label' => ['/label ~bug', $m.'/label ~bug'];
        yield 'indented' => ['   /merge', '   '.$m.'/merge'];
        yield 'indented with a tab' => ["\t/merge", "\t".$m.'/merge'];
        yield 'in a blockquote' => ['> /close', '> '.$m.'/close'];
        yield 'in a blockquote without space' => ['>/close', '>'.$m.'/close'];
        yield 'in a nested blockquote' => ['> > /close', '> > '.$m.'/close'];
        yield 'in a GitLab multi-line blockquote' => [">>>\n/close\n>>>", ">>>\n".$m."/close\n>>>"];
        yield 'in a bullet list item' => ['- /close', '- '.$m.'/close'];
        yield 'in a star list item' => ['* /close', '* '.$m.'/close'];
        yield 'in an ordered list item' => ['1. /close', '1. '.$m.'/close'];
        yield 'in an ordered list item with parenthesis' => ['2) /close', '2) '.$m.'/close'];
        yield 'in a task list item' => ['- [ ] /close', '- [ ] '.$m.'/close'];
        yield 'in a list in a blockquote' => ['> - /close', '> - '.$m.'/close'];
        yield 'after a blank line' => ["Done.\n\n/close", "Done.\n\n".$m.'/close'];
        yield 'as first line' => ["/close\nThanks.", $m."/close\nThanks."];
        yield 'as last line' => ["Thanks.\n/close", "Thanks.\n".$m.'/close'];
        yield 'with Windows line endings' => ["Thanks.\r\n/close\r\nBye.", "Thanks.\n".$m."/close\nBye."];
        yield 'with a lone carriage return' => ["Thanks.\r/close", "Thanks.\n".$m.'/close'];
        yield 'several lines' => ["/close\n/merge", $m."/close\n".$m.'/merge'];
        yield 'after a non-breaking space' => ["\u{00A0}/close", "\u{00A0}".$m.'/close'];
        yield 'path at line start' => ['/var/log is the place', $m.'/var/log is the place'];
        yield 'path mid-sentence' => ['Look into /var/log for details.', 'Look into /var/log for details.'];
        yield 'slash without letter' => ['/ 2 = half', '/ 2 = half'];
        yield 'slash and digit' => ['/2', '/2'];
        yield 'already defused' => [$m.'/close', $m.'/close'];
    }

    #[DataProvider('quickActions')]
    public function testDefusesQuickActions(string $input, string $expected): void
    {
        self::assertSame($expected, new AnswerSanitizer()->sanitize($input));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function mentions(): iterable
    {
        $m = self::M;

        yield 'all' => ['Hello @all', 'Hello @'.$m.'all'];
        yield 'user' => ['Ask @someone.', 'Ask @'.$m.'someone.'];
        yield 'group and subgroup' => ['Ping @group/sub please', 'Ping @'.$m.'group/sub please'];
        yield 'at line start' => ['@someone look', '@'.$m.'someone look'];
        yield 'in parentheses' => ['(see @someone)', '(see @'.$m.'someone)'];
        yield 'after punctuation' => ['Done,@someone;@other', 'Done,@'.$m.'someone;@'.$m.'other'];
        yield 'after an underscore' => ['_@someone_', '_@'.$m.'someone_'];
        yield 'after a non-ASCII letter' => ['ä@someone', 'ä@'.$m.'someone'];
        yield 'emphasised' => ['**@all**', '**@'.$m.'all**'];
        yield 'several per line' => ['@a, @b and @c', '@'.$m.'a, @'.$m.'b and @'.$m.'c'];
        yield 'in link text' => ['[@all](https://example.com)', '[@'.$m.'all](https://example.com)'];
        yield 'HTML entity decimal' => ['&#64;all', '@'.$m.'all'];
        yield 'HTML entity hex' => ['&#x40;all', '@'.$m.'all'];
        yield 'HTML entity named' => ['&commat;all', '@'.$m.'all'];
        yield 'e-mail address' => ['Write to someone@example.com.', 'Write to someone@example.com.'];
        yield 'e-mail address with dots' => ['first.last@example.com', 'first.last@example.com'];
        yield 'multibyte text around' => ['Grüße an @jürgen – 👍', 'Grüße an @'.$m.'jürgen – 👍'];
        yield 'already defused' => ['@'.$m.'all', '@'.$m.'all'];
    }

    #[DataProvider('mentions')]
    public function testDefusesMentions(string $input, string $expected): void
    {
        self::assertSame($expected, new AnswerSanitizer()->sanitize($input));
    }

    /**
     * Code is displayed literally and stays.
     *
     * @return iterable<string, array{string}>
     */
    public static function unchangedCode(): iterable
    {
        yield 'backtick fence' => ["```\n@all\n  /close\n![a](https://example.com/a.png)\n<img src=x>\n```"];
        yield 'tilde fence' => ["~~~\n@all and @someone\n> /close\n~~~"];
        yield 'fence with info string' => ["```php\n#[Route('/api')]\n/** @param string \$x */\n```"];
        yield 'longer fence with a shorter inner fence' => ["````md\n```\n@all\n```\n````"];
        yield 'path at column 0 in code' => ["```sh\n/usr/bin/env php\n```"];
        yield 'inline code mention' => ['Use `@all` with care'];
        yield 'inline code quick action' => ['`/close` closes the issue'];
        yield 'inline code with a double backtick run' => ['Type ``a `@b` c`` here'];
        yield 'inline code with HTML' => ['Write `<img src="x.png">` for an image'];
        yield 'inline code with an image' => ['Write `![a](x.png)` for an image'];
        yield 'mention in an unclosed fence' => ["```\n@all\n![a](x.png)"];
    }

    #[DataProvider('unchangedCode')]
    public function testLeavesCodeUnchanged(string $input): void
    {
        self::assertSame($input, new AnswerSanitizer()->sanitize($input));
    }

    /**
     * Ways to smuggle a quick action or mention past the code reading.
     *
     * @return iterable<string, array{string, string}>
     */
    public static function smuggling(): iterable
    {
        $m = self::M;

        yield 'quick action at column 0 in a tilde fence' => ["~~~\n/close\n~~~", "~~~\n".$m."/close\n~~~"];
        yield 'quick action at column 0 in an unclosed fence' => ["```\n/close", "```\n".$m.'/close'];
        yield 'text after a closed fence' => ["```\ncode\n```\n@all", "```\ncode\n```\n@".$m.'all'];
        yield 'fence closed by a longer fence' => ["```\n@a\n`````\n@b", "```\n@a\n`````\n@".$m.'b'];
        yield 'shorter fence does not close' => ["````\n```\n@a", "````\n```\n@a"];
        yield 'fence of another character does not close' => ["~~~\n```\n@a\n~~~\n@b", "~~~\n```\n@a\n~~~\n@".$m.'b'];
        yield 'indented fence in a list item' => ["- item\n\n  ```\n  @a\n@b\n  ```", "- item\n\n  ```\n  @".$m."a\n@".$m."b\n  ```"];
        yield 'fence in a blockquote' => ["> ```\n> @a\n> ```", "> ```\n> @".$m."a\n> ```"];
        yield 'fence inside an HTML block' => ["<div>\n```\n@a\n```\n</div>", "<div>\n```\n@".$m."a\n```\n</div>"];
        yield 'fence inside an HTML pre block over a blank line' => ["<pre>\n\n```\n@a\n```\n</pre>", "<pre>\n\n```\n@".$m."a\n```\n</pre>"];
        yield 'fence after an HTML block' => ["<div>x</div>\n\n```\n@a\n```", "<div>x</div>\n\n```\n@a\n```"];
        yield 'backtick info string with a backtick' => ["``` a`b\n@a", "``` a`b\n@".$m.'a'];
        yield 'unbalanced backtick' => ['a ` @all', 'a ` @'.$m.'all'];
        yield 'backtick runs of different length' => ['a `` @all `', 'a `` @'.$m.'all `'];
        yield 'escaped backtick' => ['\\`@all`', '\\`@'.$m.'all`'];
        yield 'code span over lines' => ["`a\n@all`", "`a\n@".$m.'all`'];
        yield 'code span over a blank line' => ["`a\n\n@all\n\nb`", "`a\n\n@".$m."all\n\nb`"];
        yield 'backtick in an HTML attribute' => ['<span title="`">@all<span title="`">', '<span title="`">@'.$m.'all<span title="`">'];
        yield 'backtick in a link destination' => ['[a](<`>) @all `', '[a](<`>) @'.$m.'all `'];
        yield 'backtick in a link title' => ['[a](x "`") @all `', '[a](x "`") @'.$m.'all `'];
        yield 'backtick across a table cell' => ["| a | b |\n|---|---|\n| `x | @all` |", "| a | b |\n|---|---|\n| `x | @".$m.'all` |'];
        yield 'HTML comment swallowing a backtick' => ['<!-- > `--> @all `', '<!-- > `--> @'.$m.'all `'];
        yield 'inline code inside an HTML block' => ["<div>\n`@all`\n</div>", "<div>\n`@".$m."all`\n</div>"];
    }

    #[DataProvider('smuggling')]
    public function testCodeCannotSmuggleText(string $input, string $expected): void
    {
        self::assertSame($expected, new AnswerSanitizer()->sanitize($input));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function remoteContent(): iterable
    {
        $m = self::M;

        yield 'image' => ['See ![diagram](https://example.com/a.png) here', 'See diagram here'];
        yield 'image without alt' => ['See ![](https://example.com/a.png) here', 'See  here'];
        yield 'image with title' => ['![logo](https://example.com/a.png "The logo")', 'logo'];
        yield 'image with single-quoted title' => ["![logo](https://example.com/a.png 'The logo')", 'logo'];
        yield 'image with angle destination' => ['![logo](<https://example.com/a b.png>)', 'logo'];
        yield 'image with parentheses in the URL' => ['![x](https://example.com/a_(1).png)', 'x'];
        yield 'image inside a link' => ['[![badge](https://example.com/b.svg)](https://example.com)', '[badge](https://example.com)'];
        yield 'image in an alt text' => ['![![a](https://example.com/x.png)](https://example.com/y.png)', 'a'];
        yield 'reference image with its definition' => ["![chart][c]\n\n[c]: https://example.com/c.png", "chart\n\n"];
        yield 'collapsed reference image' => ["![chart][]\n\n[Chart]: https://example.com/c.png \"t\"", "chart\n\n"];
        yield 'shortcut reference image' => ["![chart]\n\n[chart]: https://example.com/c.png", "chart\n\n"];
        yield 'definition also used by a link' => ["![chart][c] and [the chart][c]\n\n[c]: https://example.com/c.png", "chart and [the chart][c]\n\n[c]: https://example.com/c.png"];
        yield 'reference image without definition' => ['![chart][nowhere]', '!'.$m.'[chart][nowhere]'];
        yield 'image over two lines' => ["![a\nb](https://example.com/a.png)", '!'.$m."[a\nb](https://example.com/a.png)"];
        yield 'escaped image' => ['\\![a](https://example.com)', '\\!'.$m.'[a](https://example.com)'];
        yield 'HTML img' => ['<img src="https://example.com/a.png">', ''];
        yield 'HTML img with alt' => ['A <img alt="chart" src="https://example.com/a.png"> B', 'A chart B'];
        yield 'HTML img self-closing' => ['<img src="https://example.com/a.png" alt=\'x\' />', 'x'];
        yield 'HTML img upper case' => ['<IMG SRC=https://example.com/a.png ALT=x>', 'x'];
        yield 'HTML img mixed case' => ['<iMg sRc="https://example.com/a.png">', ''];
        yield 'HTML img with > in an attribute' => ['<img alt="a>b" src="https://example.com/a.png">', 'a&gt;b'];
        yield 'HTML img with a slash' => ['<img/src="https://example.com/a.png">', ''];
        yield 'HTML img alt with a tag' => ['<img alt="<img src=x>" src=y>', '&lt;img src=x&gt;'];
        yield 'unclosed HTML img' => ['<img src="https://example.com/a.png"', '&lt;img src="https://example.com/a.png"'];
        yield 'HTML img over two lines' => ["<img\nsrc=\"https://example.com/a.png\">", "&lt;img\nsrc=\"https://example.com/a.png\">"];
        yield 'picture and source' => ['<picture><source srcset="https://example.com/a.webp"></picture>', ''];
        yield 'video' => ['<video src="https://example.com/v.mp4" autoplay></video>', ''];
        yield 'audio' => ['<audio src="https://example.com/a.mp3"></audio>', ''];
        yield 'iframe' => ['<iframe src="https://example.com"></iframe>', ''];
        yield 'object and embed' => ['<object data="https://example.com/x"><embed src="https://example.com/y"></object>', ''];
        yield 'other HTML stays' => ['<details><summary>More</summary>Text</details>', '<details><summary>More</summary>Text</details>'];
        yield 'tag name prefix only' => ['<imgx>', '<imgx>'];
        yield 'link stays' => ['See [the docs](https://example.com/docs "Docs").', 'See [the docs](https://example.com/docs "Docs").'];
        yield 'autolink stays' => ['<https://example.com/a.png>', '<https://example.com/a.png>'];
    }

    #[DataProvider('remoteContent')]
    public function testRemovesRemoteContent(string $input, string $expected): void
    {
        self::assertSame($expected, new AnswerSanitizer()->sanitize($input));
    }

    public function testImageRemovalCannotOpenAFence(): void
    {
        // Without the <img> line, the first fence line would open a fence and `@b` would be text.
        $input = "<img src=\"https://example.com/a.png\">\n```\n\n@a\n```\n@b";
        $output = new AnswerSanitizer()->sanitize($input);

        self::assertStringNotContainsString('<img', $output);
        self::assertStringContainsString('@'.self::M.'b', $output);
    }

    public function testCombinesTheBaseCases(): void
    {
        $answer = "The pipeline failed in `deploy` for @all.\n"
            ."![screenshot](https://example.com/s.png)\n"
            ."/close\n"
            ."```\n@keep /close\n```";

        self::assertSame(
            "The pipeline failed in `deploy` for @".self::M."all.\n"
            ."screenshot\n"
            .self::M."/close\n"
            ."```\n@keep /close\n```",
            new AnswerSanitizer()->sanitize($answer),
        );
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function allInputs(): iterable
    {
        foreach (['quick action' => self::quickActions(), 'mention' => self::mentions(), 'smuggling' => self::smuggling(), 'remote' => self::remoteContent()] as $group => $cases) {
            foreach ($cases as $name => [$input]) {
                yield $group.': '.$name => [$input];
            }
        }
        foreach (self::unchangedCode() as $name => [$input]) {
            yield 'code: '.$name => [$input];
        }
        yield 'empty' => [''];
        yield 'invalid UTF-8' => ["a \xC3\x28 @all"];
    }

    #[DataProvider('allInputs')]
    public function testIsIdempotent(string $input): void
    {
        $sanitizer = new AnswerSanitizer();
        $once = $sanitizer->sanitize($input);

        self::assertSame($once, $sanitizer->sanitize($once));
        self::assertTrue(mb_check_encoding($once, 'UTF-8'));
    }

    public function testFallsBackToTheDefensiveResultWhenARegularExpressionFails(): void
    {
        $jit = \ini_get('pcre.jit');
        $limit = \ini_get('pcre.backtrack_limit');
        ini_set('pcre.jit', '0');
        ini_set('pcre.backtrack_limit', '1');
        try {
            $output = new AnswerSanitizer()->sanitize("/close @all\n![a](https://example.com/a.png) <img src=x>");
        } finally {
            ini_set('pcre.jit', false === $jit ? '1' : $jit);
            ini_set('pcre.backtrack_limit', false === $limit ? '1000000' : $limit);
        }

        self::assertSame(
            self::M.'/close @'.self::M."all\n".self::M.'!&#91;a](https://example.com/a.png) &lt;img src=x>',
            $output,
        );
    }

    /**
     * @return iterable<string, array{string, int, string}>
     */
    public static function quotes(): iterable
    {
        $m = self::M;

        yield 'one line' => ['What does this do?', 500, '> What does this do?'];
        yield 'multi-line' => ["First line\n\nThird line", 500, "> First line\n>\n> Third line"];
        yield 'Windows line endings' => ["a\r\nb", 500, "> a\n> b"];
        yield 'surrounding blank lines' => ["\n  \nquestion\n\n", 500, '> question'];
        yield 'truncated' => ['abcdefghij', 5, '> abcd…'];
        yield 'not truncated at the limit' => ['abcde', 5, '> abcde'];
        yield 'truncated multibyte' => ['äöüßé€', 4, '> äöü…'];
        yield 'quick action and mention' => ["@agent-example what is this?\n/close\n> /merge", 500, "> @".$m."agent-example what is this?\n> ".$m."/close\n> > ".$m.'/merge'];
        yield 'image' => ['![x](https://example.com/x.png)', 500, '> x'];
        yield 'cut inside a fence' => ["```\n@a\n/close and more text", 12, "> ```\n> @a\n> /clo…"];
        yield 'cut inside inline code' => ['see `@all here`', 12, '> see `@'.$m.'all h…'];
        yield 'empty' => ['', 500, ''];
        yield 'whitespace only' => [" \n\t\n ", 500, ''];
    }

    #[DataProvider('quotes')]
    public function testQuote(string $text, int $maxLength, string $expected): void
    {
        self::assertSame($expected, new AnswerSanitizer()->quote($text, $maxLength));
    }

    public function testQuoteDefaultLength(): void
    {
        $quote = new AnswerSanitizer()->quote(str_repeat('x', 600));

        self::assertSame('> '.str_repeat('x', 499).'…', $quote);
    }
}
