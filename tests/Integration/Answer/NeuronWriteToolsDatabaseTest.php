<?php

// file generated with AI assistance: Claude Code - 2026-12-14 21:14:33 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\Tests\Integration\Answer;

use Dmstr\ApiConfiguration\Entity\ApiConfiguration;
use Dmstr\NeuronAiBundle\Agent\AgentPublisher;
use Dmstr\NeuronAiBundle\Entity\Agent;
use Dmstr\NeuronAiBundle\Entity\Refs\McpTool;
use Dmstr\NeuronAiBundle\Entity\Refs\ProviderModel;
use Dmstr\NeuronAiBundle\Provider\EndpointFingerprint;
use Dmstr\NeuronAiBundle\Testing\FakeMcpTransportFactory;
use Dmstr\NeuronAiBundle\Testing\FakeProviderFactory;
use Dmstr\NeuronAiBundle\Testing\ProviderConnectionFixtures;
use Dmstr\Webhook\Answer\Agent\AnswerAgentInterface;
use Dmstr\Webhook\Answer\Agent\AnswerAgentOutcome;
use Dmstr\Webhook\Answer\Agent\AnswerAgentRequest;
use Dmstr\Webhook\Answer\Agent\Neuron\NeuronAnswerAgent;
use Dmstr\Webhook\Answer\AnswerSanitizer;
use Dmstr\Webhook\Tests\Kernel\TestDatabase;
use Dmstr\Webhook\Tests\Kernel\TestKernel;
use Dmstr\Webhook\Tests\Support\NeuronAiBundleForm;
use Doctrine\ORM\EntityManagerInterface;
use NeuronAI\Chat\Messages\ToolResultMessage;
use NeuronAI\Tools\ToolCall;
use NeuronAI\Tools\ToolOutput;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Write tools end to end, from {@see NeuronAnswerAgent} through
 * `AgentReferenceResolver` and the agent runner of dmstr/neuron-ai-bundle to
 * the fake MCP transport of the package ({@see FakeMcpTransportFactory}), in
 * the kernel with the bundle's own Neuron agent
 * ({@see TestKernel::ENV_NEURON}): a published agent version with two MCP
 * tools of one connection (the write tool `create_issue`, the read tool
 * `list_issues`), the package's fake model provider scripted with one tool
 * call and an answer. Every assertion is on what the fake MCP server
 * received (`tools/call`) and on the tool result the model got back. Form
 * "installed" only ({@see NeuronAiBundleForm}); group `database`.
 *
 * - Free text with a quick-action line, a mention and an external image
 *   arrives defused, exactly as {@see AnswerSanitizer} defuses the answer,
 *   for a string and for a list of strings; the other arguments unchanged.
 * - An int, a map or a nested list in a free-text argument: no `tools/call`.
 * - An additional project argument with a foreign id: no `tools/call`; the
 *   event's id or absent: `tools/call`.
 * - A read tool, and a tool map of 0.10.0 without write tools: the
 *   arguments reach the server raw, as before.
 * - A write tool whose settings bypass the configuration without a
 *   free-text declaration: no `tools/call`.
 * - Since 0.12.0: a write-tool call with an argument of no class (an
 *   ordinary value, false, null, a key the schema does not declare): no
 *   `tools/call`, refused by name before the sanitizer, the value never in
 *   the error; an allowed argument reaches the server unsanitized; a write
 *   tool whose settings bypass the configuration without an allowed
 *   declaration is not available in the run.
 * Every refusal is the tool error the model sees; the run still answers.
 */
#[Group('database')]
#[Group(NeuronAiBundleForm::INSTALLED)]
final class NeuronWriteToolsDatabaseTest extends KernelTestCase
{
    private const string PREFIX = 'test-neuron-write-';
    private const string AGENT_SLUG = self::PREFIX.'writer';
    private const string MCP_CONNECTION = self::PREFIX.'tracker';
    private const string ANSWER = 'ANSWER-MARKER-3c1d Done.';
    private const string PROJECT_ID = '42';
    private const string WRITE_TOOL = 'create_issue';
    private const string READ_TOOL = 'list_issues';

    private const array TOOL_MAP = [self::WRITE_TOOL => 'project_id', self::READ_TOOL => 'project_id'];

    /** The settings as `dmstr_webhook.answer.write_tools` delivers them. */
    private const array WRITE_TOOLS = [
        self::WRITE_TOOL => [
            'additional_project_arguments' => ['target_project_id'],
            'free_text_arguments' => ['title', 'description', 'labels', 'notes', 'meta', 'weight'],
            'allowed_arguments' => ['confidential', 'ref'],
        ],
    ];

    /** Quick action, mention and external image, as a comment would steer them into an issue. */
    private const string HOSTILE = "Fix the build\n/close\nThanks @all ![diagram](https://example.com/a.png)";
    /** {@see self::HOSTILE} as {@see AnswerSanitizer} documents it: the mark before the slash and after the `@`, the image as its alt text. */
    private const string DEFUSED = "Fix the build\n\u{200B}/close\nThanks @\u{200B}all diagram";
    /** A value that must never appear in a refusal. */
    private const string SECRET = 'VALUE-MARKER-5b9e';

    private FakeProviderFactory $provider;
    private FakeMcpTransportFactory $mcp;
    private NeuronAnswerAgent $agent;

    protected function setUp(): void
    {
        self::assertTrue(NeuronAiBundleForm::installed(), 'Form "installed": dmstr/neuron-ai-bundle must be installed.');
        self::cleanUp();
        self::bootKernel(['environment' => TestKernel::ENV_NEURON]);
        $container = self::getContainer();
        $agent = $container->get(AnswerAgentInterface::class);
        self::assertInstanceOf(NeuronAnswerAgent::class, $agent, 'the bundle\'s own agent');
        self::assertInstanceOf(AnswerSanitizer::class, new \ReflectionProperty($agent, 'sanitizer')->getValue($agent), 'the worker\'s sanitizer');
        $this->agent = $agent;
        $provider = $container->get(FakeProviderFactory::class);
        self::assertInstanceOf(FakeProviderFactory::class, $provider);
        $this->provider = $provider;
        $mcp = $container->get(FakeMcpTransportFactory::class);
        self::assertInstanceOf(FakeMcpTransportFactory::class, $mcp);
        $this->mcp = $mcp;

        $this->publishAgent($this->entityManager());
    }

    protected function tearDown(): void
    {
        self::cleanUp();
        parent::tearDown();
    }

    public function testFreeTextReachesTheServerDefusedAsAStringAndAsAListOfStrings(): void
    {
        $arguments = $this->callReachingTheServer(self::WRITE_TOOL, [
            'project_id' => self::PROJECT_ID,
            'title' => '/close the issue',
            'description' => self::HOSTILE,
            'labels' => ['@all', 'bug', '/assign me'],
            'confidential' => true,
        ]);

        self::assertSame(new AnswerSanitizer()->sanitize(self::HOSTILE), self::DEFUSED);
        self::assertSame([
            'project_id' => self::PROJECT_ID,
            'title' => "\u{200B}/close the issue",
            'description' => self::DEFUSED,
            'labels' => ["@\u{200B}all", 'bug', "\u{200B}/assign me"],
            'confidential' => true,
        ], $arguments, 'free text defused, every other argument unchanged');
    }

    /** @return iterable<string, array{string, mixed}> */
    public static function refusedFreeText(): iterable
    {
        yield 'int' => ['weight', 5];
        yield 'object' => ['meta', ['text' => '@all']];
        yield 'nested list' => ['notes', [['@all']]];
        yield 'list with an int' => ['notes', ['@all', 2]];
    }

    #[DataProvider('refusedFreeText')]
    public function testAFreeTextValueOfAnotherTypeNeverReachesTheServer(string $argument, mixed $value): void
    {
        $result = $this->refusedCall(self::WRITE_TOOL, ['project_id' => self::PROJECT_ID, 'title' => 'Fine', $argument => $value]);

        self::assertSame(\sprintf('Tool "create_issue" is refused: the free-text argument "%s" must be a string or a list of strings.', $argument), $result);
    }

    public function testAForeignAdditionalProjectNeverReachesTheServer(): void
    {
        $result = $this->refusedCall(self::WRITE_TOOL, ['project_id' => self::PROJECT_ID, 'target_project_id' => '7', 'title' => 'Move']);

        self::assertSame('Tool "create_issue" is refused: the value of the argument "target_project_id" is not allowed in this run.', $result);
    }

    public function testTheEventsProjectOrNoAdditionalProjectReachesTheServer(): void
    {
        $same = $this->callReachingTheServer(self::WRITE_TOOL, ['project_id' => self::PROJECT_ID, 'target_project_id' => self::PROJECT_ID, 'title' => 'Move']);
        self::assertSame(['project_id' => self::PROJECT_ID, 'target_project_id' => self::PROJECT_ID, 'title' => 'Move'], $same);

        $this->mcp->reset();
        $absent = $this->callReachingTheServer(self::WRITE_TOOL, ['project_id' => self::PROJECT_ID, 'title' => 'Move']);
        self::assertSame(['project_id' => self::PROJECT_ID, 'title' => 'Move'], $absent);
    }

    public function testAReadToolGetsItsArgumentsRaw(): void
    {
        $arguments = $this->callReachingTheServer(self::READ_TOOL, ['project_id' => self::PROJECT_ID, 'search' => self::HOSTILE]);

        self::assertSame(['project_id' => self::PROJECT_ID, 'search' => self::HOSTILE], $arguments);
    }

    /**
     * The tool map of 0.10.0 without write tools: no rewriter, so even the
     * write tool is called with its arguments raw, as before 0.11.0; the
     * project argument is still guarded.
     */
    public function testTheConfigurationOf0100IsUnchanged(): void
    {
        // In the order of the tool's schema, the order the server receives.
        $inputs = ['project_id' => self::PROJECT_ID, 'target_project_id' => '7', 'description' => self::HOSTILE, 'weight' => 5];
        $arguments = $this->callReachingTheServer(self::WRITE_TOOL, $inputs, writeTools: []);
        self::assertSame($inputs, $arguments);

        $this->mcp->reset();
        $result = $this->refusedCall(self::READ_TOOL, ['project_id' => '7'], writeTools: []);
        self::assertSame('Tool "list_issues" is refused: the value of the argument "project_id" is not allowed in this run.', $result);
    }

    /**
     * Settings that bypass the configuration (a direct construction of the
     * request): a write tool without a free-text declaration never runs.
     */
    public function testAWriteToolWithoutAFreeTextDeclarationNeverReachesTheServer(): void
    {
        $result = $this->refusedCall(self::WRITE_TOOL, ['project_id' => self::PROJECT_ID, 'title' => 'Fine'], writeTools: [self::WRITE_TOOL => ['additional_project_arguments' => [], 'allowed_arguments' => []]]);

        self::assertSame('Tool "create_issue" is refused: its free-text arguments are not declared.', $result);
    }

    /** @return iterable<string, array{array<string, mixed>, string}> */
    public static function unclassifiedArguments(): iterable
    {
        yield 'ordinary value' => [['assignee_id' => self::SECRET], 'assignee_id'];
        yield 'false' => [['draft' => false], 'draft'];
        yield 'null' => [['draft' => null], 'draft'];
        yield 'key the schema does not declare' => [['undeclared_flag' => self::SECRET], 'undeclared_flag'];
    }

    /**
     * An argument of no class refuses the call by name, whatever its value,
     * before the sanitizer: the error is the guard's, not the rewriter's,
     * and carries the name but never the value.
     *
     * @param array<string, mixed> $extra
     */
    #[DataProvider('unclassifiedArguments')]
    public function testAnUnclassifiedArgumentNeverReachesTheServer(array $extra, string $name): void
    {
        $result = $this->refusedCall(self::WRITE_TOOL, ['project_id' => self::PROJECT_ID, 'title' => self::HOSTILE, 'weight' => 5] + $extra);

        self::assertSame(\sprintf('Tool "create_issue" is refused: the argument "%s" is not accepted in this run.', $name), $result);
        self::assertStringNotContainsString(self::SECRET, $result);
    }

    public function testAnAllowedArgumentReachesTheServerUnsanitized(): void
    {
        $arguments = $this->callReachingTheServer(self::WRITE_TOOL, [
            'project_id' => self::PROJECT_ID,
            'title' => self::HOSTILE,
            'confidential' => false,
            'ref' => self::HOSTILE,
        ]);

        self::assertSame([
            'project_id' => self::PROJECT_ID,
            'title' => self::DEFUSED,
            'confidential' => false,
            'ref' => self::HOSTILE,
        ], $arguments, 'free text defused, the allowed arguments as sent');
    }

    /**
     * Settings that bypass the configuration: a write tool without an
     * allowed declaration is left out of the guard's tool map, so the guard
     * refuses it before the sanitizer; the read tool still runs.
     */
    public function testAWriteToolWithoutAnAllowedDeclarationIsNotAvailable(): void
    {
        $writeTools = [self::WRITE_TOOL => ['additional_project_arguments' => ['target_project_id'], 'free_text_arguments' => ['title']]];

        $result = $this->refusedCall(self::WRITE_TOOL, ['project_id' => self::PROJECT_ID, 'title' => 'Fine'], writeTools: $writeTools);
        self::assertSame('Tool "create_issue" is refused: it is not available in this run.', $result);

        $this->mcp->reset();
        $arguments = $this->callReachingTheServer(self::READ_TOOL, ['project_id' => self::PROJECT_ID, 'search' => self::HOSTILE], $writeTools);
        self::assertSame(['project_id' => self::PROJECT_ID, 'search' => self::HOSTILE], $arguments);
    }

    /**
     * Runs the agent with one scripted call of $tool and returns the
     * arguments the fake MCP server received in its one `tools/call`.
     *
     * @param array<string, mixed> $inputs
     * @param array<mixed>         $writeTools
     *
     * @return array<string, mixed>
     */
    private function callReachingTheServer(string $tool, array $inputs, array $writeTools = self::WRITE_TOOLS): array
    {
        $this->mcp->queueToolResult('done');
        $this->runAgent($tool, $inputs, $writeTools);

        $calls = $this->mcp->getRequests(null, 'tools/call');
        self::assertCount(1, $calls, 'the call reaches the server');
        $params = $calls[0]['request']['params'];
        self::assertSame($tool, $params['name']);
        self::assertSame(['done', false], $this->toolResult(), 'the model gets the server\'s result');

        return $params['arguments'];
    }

    /**
     * Runs the agent with one scripted call of $tool that must be refused:
     * no `tools/call` at all; returns the tool error the model got.
     *
     * @param array<string, mixed> $inputs
     * @param array<mixed>         $writeTools
     */
    private function refusedCall(string $tool, array $inputs, array $writeTools = self::WRITE_TOOLS): string
    {
        $this->runAgent($tool, $inputs, $writeTools);

        self::assertSame([], $this->mcp->getRequests(null, 'tools/call'), 'nothing reaches the server');
        [$text, $error] = $this->toolResult();
        self::assertTrue($error, 'a tool error for the model');

        return $text;
    }

    /**
     * @param array<string, mixed> $inputs
     * @param array<mixed>         $writeTools
     */
    private function runAgent(string $tool, array $inputs, array $writeTools): void
    {
        $this->provider->queueToolCall($tool, $inputs, 'call_'.bin2hex(random_bytes(3)))->queueAnswer(self::ANSWER);

        $result = $this->agent->run(new AnswerAgentRequest(self::AGENT_SLUG, 'Please file an issue.', self::PROJECT_ID, self::TOOL_MAP, null, $writeTools));

        self::assertSame(AnswerAgentOutcome::Answered, $result->outcome, 'a refused call is no failure of the run');
        self::assertSame(self::ANSWER, $result->text);
    }

    /**
     * The result of the one tool call, as the model got it in its second
     * call: text and error flag.
     *
     * @return array{string, bool}
     */
    private function toolResult(): array
    {
        $records = array_values($this->provider->getChatProvider()->getRecorded());
        $last = end($records);
        self::assertNotFalse($last);
        $message = $last->messages[array_key_last($last->messages)];
        self::assertInstanceOf(ToolResultMessage::class, $message);
        $calls = $message->getToolCalls();
        self::assertCount(1, $calls);
        $call = $calls[0];
        self::assertInstanceOf(ToolCall::class, $call);
        $output = $call->getResult();

        return $output instanceof ToolOutput ? [$output->getText(), $output->isError()] : [(string) $output, false];
    }

    /**
     * An enabled agent with one published version on an `anthropic`
     * provider connection, its model in the catalogue, and the two MCP tools
     * of one connection with their input schemas in the catalogue; no gates,
     * rules or variables.
     */
    private function publishAgent(EntityManagerInterface $entityManager): void
    {
        $connection = ProviderConnectionFixtures::anthropic(self::PREFIX.FakeProviderFactory::ANTHROPIC_CONNECTION);
        ProviderConnectionFixtures::persist($entityManager, $connection);
        $model = new ProviderModel($connection, FakeProviderFactory::ANTHROPIC_MODEL);
        $model->setAvailable(true)->setLastError(null)->setEndpointFingerprint(EndpointFingerprint::of($connection));
        $entityManager->persist($model);

        $tracker = new ApiConfiguration()
            ->setName(self::MCP_CONNECTION)
            ->setConfigJson(['mcp' => true, 'type' => 'mcp', 'endpoint_type' => 'rest', 'url' => 'https://tracker.example.com/mcp', 'transport' => 'streamable-http', 'auth_type' => 'none'])
            ->setActive(true);
        $entityManager->persist($tracker);
        $synced = new \DateTimeImmutable('2026-01-01T00:00:00+00:00');
        $entityManager->persist(new McpTool($tracker, self::WRITE_TOOL)->setDescription('Creates an issue')->setSyncedAt($synced)->setInputSchema([
            'type' => 'object',
            'properties' => [
                'project_id' => ['type' => 'string'],
                'target_project_id' => ['type' => 'string'],
                'title' => ['type' => 'string'],
                'description' => ['type' => 'string'],
                'labels' => ['type' => 'array', 'items' => ['type' => 'string']],
                'notes' => ['type' => 'array'],
                'meta' => ['type' => 'object'],
                'weight' => ['type' => 'integer'],
                'confidential' => ['type' => 'boolean'],
                'ref' => ['type' => 'string'],
                'assignee_id' => ['type' => 'string'],
                'draft' => ['type' => 'boolean'],
            ],
            'required' => ['project_id'],
        ]));
        $entityManager->persist(new McpTool($tracker, self::READ_TOOL)->setDescription('Lists issues')->setSyncedAt($synced)->setInputSchema([
            'type' => 'object',
            'properties' => [
                'project_id' => ['type' => 'string'],
                'search' => ['type' => 'string'],
            ],
            'required' => ['project_id'],
        ]));
        $entityManager->flush();

        $agent = new Agent()
            ->setName('Agent '.self::AGENT_SLUG)
            ->setSlug(self::AGENT_SLUG)
            ->setCandidate([
                'instructions' => ['en' => 'You file issues of a project.'],
                'model' => $model->iri(),
                'languages' => ['en'],
                'defaultLanguage' => 'en',
                'mcpTools' => [
                    ['connection' => self::MCP_CONNECTION, 'name' => self::WRITE_TOOL],
                    ['connection' => self::MCP_CONNECTION, 'name' => self::READ_TOOL],
                ],
            ]);
        $entityManager->persist($agent);
        $entityManager->flush();

        $publisher = self::getContainer()->get(AgentPublisher::class);
        self::assertInstanceOf(AgentPublisher::class, $publisher);
        $publisher->publish($agent, 'test-admin');
    }

    private function entityManager(): EntityManagerInterface
    {
        $entityManager = self::getContainer()->get('doctrine.orm.entity_manager');
        self::assertInstanceOf(EntityManagerInterface::class, $entityManager);

        return $entityManager;
    }

    /**
     * Runs the migrations of this variant (the package's included, see
     * {@see NeuronAnswerContextDatabaseTest}) and removes the rows of this
     * class: the agent with its versions and the connections (their
     * catalogue rows cascade).
     */
    private static function cleanUp(): void
    {
        static::ensureKernelShutdown();
        $kernel = static::bootKernel(['environment' => TestKernel::ENV_NEURON]);
        TestDatabase::run($kernel);
        $connection = TestDatabase::connection($kernel);
        $prefix = ['prefix' => self::PREFIX.'%'];
        $connection->executeStatement('UPDATE neuron_agent SET current_version_id = NULL WHERE slug LIKE :prefix', $prefix);
        $connection->executeStatement('DELETE FROM neuron_agent_version WHERE agent_id IN (SELECT id FROM neuron_agent WHERE slug LIKE :prefix)', $prefix);
        $connection->executeStatement('DELETE FROM neuron_agent WHERE slug LIKE :prefix', $prefix);
        $connection->executeStatement('DELETE FROM dmstr_log_entries WHERE object_class = :class', ['class' => Agent::class]);
        $connection->executeStatement('DELETE FROM dmstr_api_configuration WHERE name LIKE :prefix', $prefix);
        static::ensureKernelShutdown();
    }
}
