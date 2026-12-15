<?php

// file generated with AI assistance: Claude Code - 2026-12-14 21:14:33 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\Tests\Unit\Answer\Agent\Neuron;

use Dmstr\NeuronAiBundle\Chat\ToolArgumentGuard;
use Dmstr\NeuronAiBundle\Chat\ToolInputRefused;
use Dmstr\Webhook\Answer\Agent\Neuron\FreeTextArgumentSanitizer;
use Dmstr\Webhook\Answer\AnswerSanitizer;
use Dmstr\Webhook\Tests\Support\NeuronAiBundleForm;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * The input rewriter of the answer agent's tool calls, without a model:
 * free-text arguments of a write tool are sanitized exactly like the posted
 * answer (strings, and lists of strings element by element), every other
 * type refuses the call with a reason that names tool and argument but not
 * the value, read tools and the other arguments stay untouched, absent and
 * null are fine, an empty declaration changes nothing, and a write tool
 * without a declaration is refused. Every rewrite passes the result check of
 * dmstr/neuron-ai-bundle ({@see ToolArgumentGuard::rewriteRefusal()}). Form
 * "installed" only ({@see NeuronAiBundleForm}).
 */
#[Group(NeuronAiBundleForm::INSTALLED)]
final class FreeTextArgumentSanitizerTest extends TestCase
{
    private const string TOOL = 'create_issue';
    private const string READ_TOOL = 'list_issues';
    private const array TOOLS = [self::TOOL => 'project_id', self::READ_TOOL => 'project_id', 'close_issue' => 'project_id'];
    private const array WRITE_TOOLS = [
        self::TOOL => ['additional_project_arguments' => ['target_project_id'], 'free_text_arguments' => ['title', 'description', 'labels'], 'allowed_arguments' => []],
        'close_issue' => ['additional_project_arguments' => [], 'free_text_arguments' => [], 'allowed_arguments' => []],
    ];

    /** Quick action, mention and external image, as a model would steer them into a description. */
    private const string HOSTILE = "Fix the build\n/close\nThanks @all ![diagram](https://example.com/a.png)";
    private const string DEFUSED = "Fix the build\n\u{200B}/close\nThanks @\u{200B}all diagram";

    protected function setUp(): void
    {
        self::assertTrue(NeuronAiBundleForm::installed(), 'Form "installed": dmstr/neuron-ai-bundle must be installed.');
    }

    public function testAStringIsSanitizedLikeTheAnswer(): void
    {
        $inputs = ['project_id' => 42, 'title' => '/close the issue', 'description' => self::HOSTILE];

        $rewritten = $this->rewrite(self::TOOL, $inputs);

        self::assertSame(['project_id' => 42, 'title' => "\u{200B}/close the issue", 'description' => self::DEFUSED], $rewritten);
        self::assertSame(new AnswerSanitizer()->sanitize(self::HOSTILE), $rewritten['description']);
    }

    public function testAListOfStringsIsSanitizedElementByElement(): void
    {
        $rewritten = $this->rewrite(self::TOOL, ['project_id' => '42', 'labels' => ['@all', 'bug', '/close', '']]);

        self::assertSame(['project_id' => '42', 'labels' => ["@\u{200B}all", 'bug', "\u{200B}/close", '']], $rewritten);
        self::assertSame([], $this->rewrite(self::TOOL, ['project_id' => '42', 'labels' => []])['labels']);
    }

    public function testPlainTextAndASecondPassStayAsTheyAre(): void
    {
        $plain = ['project_id' => 42, 'title' => 'Fix the build on main', 'description' => "Line one\nLine two, see a@b.example"];
        self::assertSame($plain, $this->rewrite(self::TOOL, $plain));

        $once = $this->rewrite(self::TOOL, ['project_id' => 42, 'description' => self::HOSTILE, 'labels' => ['@all']]);
        self::assertSame($once, $this->rewrite(self::TOOL, $once), 'idempotent');
    }

    public function testOtherArgumentsAndTheKeySetStayUntouched(): void
    {
        $inputs = ['project_id' => 42, 'target_project_id' => '42', 'title' => '@all', 'assignee' => '@all', 'confidential' => true, 'weight' => 3, 'meta' => ['a' => '@all']];

        $rewritten = $this->rewrite(self::TOOL, $inputs);

        self::assertSame(array_keys($inputs), array_keys($rewritten));
        self::assertSame("@\u{200B}all", $rewritten['title']);
        self::assertSame(['project_id' => 42, 'target_project_id' => '42', 'assignee' => '@all', 'confidential' => true, 'weight' => 3, 'meta' => ['a' => '@all']], array_diff_key($rewritten, ['title' => true]), 'only declared free text is sanitized');
    }

    public function testAbsentAndNullFreeTextIsFine(): void
    {
        $inputs = ['project_id' => 42, 'title' => null];

        self::assertSame($inputs, $this->rewrite(self::TOOL, $inputs));
    }

    public function testAReadToolIsUntouched(): void
    {
        $inputs = ['project_id' => 42, 'title' => self::HOSTILE, 'labels' => [1, ['nested']]];

        self::assertSame($inputs, $this->rewrite(self::READ_TOOL, $inputs));
        self::assertSame($inputs, $this->rewrite('unknown_tool', $inputs));
    }

    public function testAnEmptyDeclarationSanitizesNothing(): void
    {
        $inputs = ['project_id' => 42, 'title' => self::HOSTILE, 'comment' => '@all'];

        self::assertSame($inputs, $this->rewrite('close_issue', $inputs));
    }

    /** @return iterable<string, array{mixed}> */
    public static function refusedValues(): iterable
    {
        yield 'int' => [7];
        yield 'float' => [1.5];
        yield 'bool' => [true];
        yield 'false' => [false];
        yield 'map' => [['text' => '@all']];
        yield 'nested list' => [[['@all']]];
        yield 'list with an int' => [['bug', 2]];
        yield 'list with null' => [['bug', null]];
        yield 'list with a map' => [['bug', ['a' => 'b']]];
        yield 'object' => [new \stdClass()];
    }

    #[DataProvider('refusedValues')]
    public function testAnyOtherTypeRefusesTheCallWithoutEchoingTheValue(mixed $value): void
    {
        try {
            new FreeTextArgumentSanitizer(self::WRITE_TOOLS, new AnswerSanitizer())->rewrite(self::TOOL, ['project_id' => 42, 'description' => $value]);
            self::fail('The call must be refused.');
        } catch (ToolInputRefused $e) {
            self::assertSame('Tool "create_issue" is refused: the free-text argument "description" must be a string or a list of strings.', $e->getMessage());
        }
    }

    /** @return iterable<string, array{mixed}> */
    public static function undeclaredEntries(): iterable
    {
        yield 'no free-text key' => [['additional_project_arguments' => []]];
        yield 'empty entry' => [[]];
        yield 'null entry' => [null];
        yield 'free text null' => [['free_text_arguments' => null]];
        yield 'free text not a list of names' => [['free_text_arguments' => [1]]];
    }

    /**
     * Settings that bypass the configuration (a direct construction of the
     * request): the write tool never runs, whatever its inputs.
     */
    #[DataProvider('undeclaredEntries')]
    public function testAWriteToolWithoutAFreeTextDeclarationIsRefused(mixed $entry): void
    {
        $this->expectException(ToolInputRefused::class);
        $this->expectExceptionMessage('Tool "create_issue" is refused: its free-text arguments are not declared.');

        new FreeTextArgumentSanitizer([self::TOOL => $entry], new AnswerSanitizer())->rewrite(self::TOOL, ['project_id' => 42]);
    }

    /**
     * The rewrite through the rewriter and the result check of the guard
     * of neuron-ai-bundle, which must accept it.
     *
     * @param array<string, mixed> $inputs
     *
     * @return array<string, mixed>
     */
    private function rewrite(string $tool, array $inputs): array
    {
        $rewriter = new FreeTextArgumentSanitizer(self::WRITE_TOOLS, new AnswerSanitizer());
        $guard = new ToolArgumentGuard(self::TOOLS, ['42'], [self::TOOL => ['target_project_id']], $rewriter);

        $rewritten = $rewriter->rewrite($tool, $inputs);
        self::assertNull($guard->rewriteRefusal($tool, $inputs, $rewritten), 'the bundle accepts the rewrite');

        return $rewritten;
    }
}
