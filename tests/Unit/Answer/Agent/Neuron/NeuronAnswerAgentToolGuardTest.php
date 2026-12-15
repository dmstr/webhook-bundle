<?php

// file generated with AI assistance: Claude Code - 2026-12-15 00:17:42 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\Tests\Unit\Answer\Agent\Neuron;

use Dmstr\NeuronAiBundle\Agent\AgentReferenceResolver;
use Dmstr\NeuronAiBundle\Chat\AgentRunner;
use Dmstr\NeuronAiBundle\Chat\GuardedTool;
use Dmstr\NeuronAiBundle\Chat\ToolArgumentGuard;
use Dmstr\NeuronAiBundle\Chat\ToolInputRewriter;
use Dmstr\NeuronAiBundle\Testing\CallbackTool;
use Dmstr\Webhook\Answer\Agent\AnswerAgentRequest;
use Dmstr\Webhook\Answer\Agent\Neuron\FreeTextArgumentSanitizer;
use Dmstr\Webhook\Answer\Agent\Neuron\NeuronAnswerAgent;
use Dmstr\Webhook\Answer\AnswerSanitizer;
use Dmstr\Webhook\Tests\Support\NeuronAiBundleForm;
use NeuronAI\Tools\PropertyType;
use NeuronAI\Tools\ToolOutput;
use NeuronAI\Tools\ToolProperty;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * The tool argument guard {@see NeuronAnswerAgent} builds per run (since
 * 0.12.0), without a model and without a database: the real guard of
 * dmstr/neuron-ai-bundle wraps tools of the package's {@see CallbackTool}
 * through {@see GuardedTool}, with the agent's own maps and its
 * {@see FreeTextArgumentSanitizer} behind a counting delegate, so every
 * assertion sees whether the tool ran, whether the rewriter was asked and
 * which tool error the model would get.
 *
 * - Per write tool the name list is the union of the mapped project
 *   argument, the additional project arguments, the free-text arguments and
 *   the allowed arguments; read tools get none.
 * - A write-tool call with an argument of no class (an ordinary value,
 *   false, null, a key the schema does not declare) is refused by name,
 *   before the rewriter, without its value.
 * - A call whose arguments are all classified runs, free text sanitized,
 *   allowed arguments unsanitized.
 * - A write-tool entry without a valid allowed declaration (settings that
 *   bypass the configuration) is not available in the run: refused by the
 *   guard before the rewriter.
 * - A read tool with extra arguments runs as before.
 *
 * Form "installed" only ({@see NeuronAiBundleForm}).
 */
#[Group(NeuronAiBundleForm::INSTALLED)]
final class NeuronAnswerAgentToolGuardTest extends TestCase
{
    private const string PROJECT_ID = '42';
    private const string WRITE_TOOL = 'create_issue';
    private const string READ_TOOL = 'list_issues';
    private const array TOOLS = [self::WRITE_TOOL => 'project_id', self::READ_TOOL => 'project_id'];
    private const array WRITE_TOOLS = [
        self::WRITE_TOOL => [
            'additional_project_arguments' => ['target_project_id'],
            'free_text_arguments' => ['title', 'description'],
            'allowed_arguments' => ['confidential', 'ref'],
        ],
    ];

    /** Quick action and mention, as a model would steer them into an issue. */
    private const string HOSTILE = "Fix it\n/close\n@all";
    /** A value that must never appear in a refusal. */
    private const string SECRET = 'VALUE-MARKER-7e2a';

    /** @var list<array<string, mixed>> */
    private array $runs = [];
    private int $rewrites = 0;

    protected function setUp(): void
    {
        self::assertTrue(NeuronAiBundleForm::installed(), 'Form "installed": dmstr/neuron-ai-bundle must be installed.');
        $this->runs = [];
        $this->rewrites = 0;
    }

    public function testTheNameListOfAWriteToolIsTheUnionOfItsFourClassesAndReadToolsHaveNone(): void
    {
        $guard = self::guardOf(self::WRITE_TOOLS);

        self::assertSame(self::TOOLS, $guard->arguments);
        self::assertSame([self::WRITE_TOOL => ['target_project_id']], $guard->additionalArguments);
        self::assertSame([self::WRITE_TOOL => ['project_id', 'target_project_id', 'title', 'description', 'confidential', 'ref']], $guard->allowedArguments);
        self::assertArrayNotHasKey(self::READ_TOOL, $guard->allowedArguments, 'a read tool has no name check');
        self::assertInstanceOf(FreeTextArgumentSanitizer::class, $guard->rewriter);
    }

    public function testWithoutWriteToolsTheGuardIsThatOf0100(): void
    {
        $guard = self::guardOf([]);

        self::assertSame(self::TOOLS, $guard->arguments);
        self::assertSame([], $guard->additionalArguments);
        self::assertSame([], $guard->allowedArguments);
        self::assertNull($guard->rewriter);
    }

    /** @return iterable<string, array{array<string, mixed>, string}> */
    public static function unclassifiedArguments(): iterable
    {
        yield 'ordinary value' => [['assignee_id' => self::SECRET], 'assignee_id'];
        yield 'false' => [['labels' => false], 'labels'];
        yield 'null' => [['labels' => null], 'labels'];
        yield 'zero' => [['weight' => 0], 'weight'];
        yield 'key the schema does not declare' => [['undeclared_flag' => self::SECRET], 'undeclared_flag'];
        yield 'listed name in another letter case' => [['Confidential' => true], 'Confidential'];
    }

    /**
     * @param array<string, mixed> $extra
     */
    #[DataProvider('unclassifiedArguments')]
    public function testAWriteToolCallWithAnUnclassifiedArgumentIsRefusedByNameBeforeTheRewriter(array $extra, string $name): void
    {
        $call = $this->call(self::WRITE_TOOLS, self::WRITE_TOOL, ['project_id' => self::PROJECT_ID, 'title' => self::HOSTILE] + $extra);

        self::assertSame(\sprintf('Tool "create_issue" is refused: the argument "%s" is not accepted in this run.', $name), self::errorText($call));
        self::assertStringNotContainsString(self::SECRET, self::errorText($call));
        self::assertSame([], $this->runs, 'the tool does not run');
        self::assertSame(0, $this->rewrites, 'the sanitizer is not asked');
    }

    public function testAWriteToolCallWithClassifiedArgumentsRunsSanitizedAndTheAllowedArgumentsRaw(): void
    {
        $call = $this->call(self::WRITE_TOOLS, self::WRITE_TOOL, [
            'project_id' => self::PROJECT_ID,
            'target_project_id' => self::PROJECT_ID,
            'title' => self::HOSTILE,
            'confidential' => false,
            'ref' => self::HOSTILE,
        ]);

        self::assertSame('done', $call->getResult());
        self::assertSame(1, $this->rewrites);
        self::assertCount(1, $this->runs);
        self::assertSame(new AnswerSanitizer()->sanitize(self::HOSTILE), $this->runs[0]['title'], 'free text sanitized');
        self::assertNotSame(self::HOSTILE, $this->runs[0]['title']);
        self::assertSame(self::HOSTILE, $this->runs[0]['ref'], 'an allowed argument is passed unsanitized');
        self::assertFalse($this->runs[0]['confidential']);
        self::assertSame(self::PROJECT_ID, $this->runs[0]['target_project_id']);
    }

    public function testTheProjectChecksStillRunForClassifiedArguments(): void
    {
        $call = $this->call(self::WRITE_TOOLS, self::WRITE_TOOL, ['project_id' => self::PROJECT_ID, 'target_project_id' => '7', 'title' => 'Move']);

        self::assertSame('Tool "create_issue" is refused: the value of the argument "target_project_id" is not allowed in this run.', self::errorText($call));
        self::assertSame([], $this->runs);
        self::assertSame(0, $this->rewrites);
    }

    /** @return iterable<string, array{mixed}> */
    public static function entriesWithoutAllowedArguments(): iterable
    {
        yield 'key missing' => [['additional_project_arguments' => [], 'free_text_arguments' => ['title']]];
        yield 'null' => [['free_text_arguments' => ['title'], 'allowed_arguments' => null]];
        yield 'a string' => [['free_text_arguments' => ['title'], 'allowed_arguments' => 'confidential']];
        yield 'an empty name' => [['free_text_arguments' => ['title'], 'allowed_arguments' => ['']]];
        yield 'a map' => [['free_text_arguments' => ['title'], 'allowed_arguments' => ['a' => 'confidential']]];
        yield 'nothing declared, with additional arguments' => [['additional_project_arguments' => ['target_project_id']]];
        yield 'entry not a map' => ['title'];
    }

    /**
     * Settings that bypass the configuration (a direct construction of the
     * request): the write tool is left out of the guard's tool map, so the
     * guard refuses it before the rewriter is asked.
     */
    #[DataProvider('entriesWithoutAllowedArguments')]
    public function testAWriteToolWithoutAnAllowedDeclarationIsNotAvailable(mixed $entry): void
    {
        $writeTools = [self::WRITE_TOOL => $entry];
        $guard = self::guardOf($writeTools);
        self::assertArrayNotHasKey(self::WRITE_TOOL, $guard->arguments);
        self::assertArrayNotHasKey(self::WRITE_TOOL, $guard->additionalArguments);
        self::assertArrayNotHasKey(self::WRITE_TOOL, $guard->allowedArguments);

        $call = $this->call($writeTools, self::WRITE_TOOL, ['project_id' => self::PROJECT_ID, 'title' => 'Fine']);

        self::assertSame('Tool "create_issue" is refused: it is not available in this run.', self::errorText($call));
        self::assertSame([], $this->runs);
        self::assertSame(0, $this->rewrites, 'the sanitizer is not asked');

        $read = $this->call($writeTools, self::READ_TOOL, ['project_id' => self::PROJECT_ID, 'search' => 'x']);
        self::assertSame('done', $read->getResult(), 'the other tools of the run are unaffected');
    }

    /**
     * An allowed but no free-text declaration (bypassing the configuration
     * too): no name list, and the rewriter refuses the tool, as in 0.11.0.
     */
    public function testAWriteToolWithoutAFreeTextDeclarationIsStillRefused(): void
    {
        $writeTools = [self::WRITE_TOOL => ['allowed_arguments' => []]];
        self::assertArrayNotHasKey(self::WRITE_TOOL, self::guardOf($writeTools)->allowedArguments);

        $call = $this->call($writeTools, self::WRITE_TOOL, ['project_id' => self::PROJECT_ID, 'title' => 'Fine']);

        self::assertSame('Tool "create_issue" is refused: its free-text arguments are not declared.', self::errorText($call));
        self::assertSame([], $this->runs);
    }

    public function testAReadToolWithExtraArgumentsRunsAsBefore(): void
    {
        $call = $this->call(self::WRITE_TOOLS, self::READ_TOOL, ['project_id' => self::PROJECT_ID, 'search' => self::HOSTILE, 'state' => false]);

        self::assertSame('done', $call->getResult());
        self::assertCount(1, $this->runs);
        self::assertSame(self::HOSTILE, $this->runs[0]['search'], 'a read tool gets its arguments raw');
        self::assertSame(1, $this->rewrites, 'the rewriter passes a read tool through');
    }

    /**
     * The guard {@see NeuronAnswerAgent} builds for a request with
     * $writeTools (its private `toolGuard()`).
     *
     * @param array<mixed> $writeTools
     */
    private static function guardOf(array $writeTools): ToolArgumentGuard
    {
        $agent = new NeuronAnswerAgent(
            new \ReflectionClass(AgentReferenceResolver::class)->newInstanceWithoutConstructor(),
            new \ReflectionClass(AgentRunner::class)->newInstanceWithoutConstructor(),
        );
        /** @phpstan-ignore argument.type (settings that may bypass the configuration) */
        $request = new AnswerAgentRequest('sample-agent', 'Q', self::PROJECT_ID, self::TOOLS, null, $writeTools);
        $guard = new \ReflectionMethod($agent, 'toolGuard')->invoke($agent, $request);
        self::assertInstanceOf(ToolArgumentGuard::class, $guard);

        return $guard;
    }

    /**
     * One call of $tool with $inputs through the agent's guard, its rewriter
     * behind a counting delegate.
     *
     * @param array<mixed>         $writeTools
     * @param array<string, mixed> $inputs
     */
    private function call(array $writeTools, string $tool, array $inputs): GuardedTool
    {
        $built = self::guardOf($writeTools);
        $rewriter = null === $built->rewriter ? null : $this->counting($built->rewriter);
        $guard = new ToolArgumentGuard($built->arguments, $built->allowed, $built->additionalArguments, $rewriter, $built->allowedArguments);

        [$guarded] = $guard->guard([$this->tool($tool)]);
        $call = clone $guarded;
        $call->setInputs($inputs);
        $call->execute();

        return $call;
    }

    private function counting(ToolInputRewriter $inner): ToolInputRewriter
    {
        $count = function (): void {
            ++$this->rewrites;
        };

        return new readonly class($inner, $count) implements ToolInputRewriter {
            public function __construct(private ToolInputRewriter $inner, private \Closure $count)
            {
            }

            public function rewrite(string $tool, array $inputs): array
            {
                ($this->count)();

                return $this->inner->rewrite($tool, $inputs);
            }
        };
    }

    /**
     * `create_issue(project_id, target_project_id, title, description,
     * labels, weight, confidential, ref)` or `list_issues(project_id,
     * search, state)`; every run is recorded with its arguments.
     */
    private function tool(string $name): CallbackTool
    {
        $tool = new CallbackTool($name, 'A tool.', function (mixed ...$arguments): string {
            $this->runs[] = $arguments;

            return 'done';
        });
        $properties = self::WRITE_TOOL === $name
            ? ['project_id' => PropertyType::STRING, 'target_project_id' => PropertyType::STRING, 'title' => PropertyType::STRING, 'description' => PropertyType::STRING, 'labels' => PropertyType::STRING, 'weight' => PropertyType::INTEGER, 'confidential' => PropertyType::BOOLEAN, 'Confidential' => PropertyType::BOOLEAN, 'ref' => PropertyType::STRING, 'assignee_id' => PropertyType::STRING]
            : ['project_id' => PropertyType::STRING, 'search' => PropertyType::STRING, 'state' => PropertyType::BOOLEAN];
        foreach ($properties as $property => $type) {
            $tool->addProperty(new ToolProperty($property, $type, $property, 'project_id' === $property));
        }

        return $tool;
    }

    private static function errorText(GuardedTool $tool): string
    {
        $result = $tool->getResult();
        self::assertInstanceOf(ToolOutput::class, $result);
        self::assertTrue($result->isError());

        return $result->getText();
    }
}
