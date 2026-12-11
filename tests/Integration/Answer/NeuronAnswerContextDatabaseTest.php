<?php

// file generated with AI assistance: Claude Code - 2026-12-10 23:54:34 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\Tests\Integration\Answer;

use Dmstr\ApiConfiguration\Entity\ApiConfiguration;
use Dmstr\Flowable\Worker\ExternalWorkerJob;
use Dmstr\Flowable\Worker\ExternalWorkerOutcome;
use Dmstr\NeuronAiBundle\Agent\AgentPublisher;
use Dmstr\NeuronAiBundle\Entity\Agent;
use Dmstr\NeuronAiBundle\Entity\Refs\ProviderModel;
use Dmstr\NeuronAiBundle\Provider\EndpointFingerprint;
use Dmstr\NeuronAiBundle\Testing\FakeProviderFactory;
use Dmstr\NeuronAiBundle\Testing\ProviderConnectionFixtures;
use Dmstr\Webhook\Answer\Agent\AnswerAgentInterface;
use Dmstr\Webhook\Answer\Agent\AnswerTargetContext;
use Dmstr\Webhook\Answer\Agent\Neuron\NeuronAnswerAgent;
use Dmstr\Webhook\Answer\AnswerHandler;
use Dmstr\Webhook\Entity\WebhookEvent;
use Dmstr\Webhook\Model\Reference;
use Dmstr\Webhook\Process\AnswerProcess;
use Dmstr\Webhook\Process\Start\ProcessStartVariables;
use Dmstr\Webhook\Reply\Gitlab\GitlabReplyClient;
use Dmstr\Webhook\Tests\Kernel\TestDatabase;
use Dmstr\Webhook\Tests\Kernel\TestKernel;
use Dmstr\Webhook\Tests\Support\EventReferences;
use Dmstr\Webhook\Tests\Support\GitlabFixtures;
use Dmstr\Webhook\Tests\Support\GitlabReplyFixtures;
use Dmstr\Webhook\Tests\Support\NeuronAiBundleForm;
use Dmstr\Webhook\Tests\Support\RecordingGitlabHttpClient;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use NeuronAI\Chat\Messages\ContentBlocks\TextContent;
use NeuronAI\Chat\Messages\UserMessage;
use NeuronAI\Testing\RequestRecord;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Uid\Uuid;

/**
 * The target context end to end, from a job of the answer handler to the
 * recorded call of the model provider, in the kernel with the bundle's own
 * Neuron agent ({@see TestKernel::ENV_NEURON}): dmstr/neuron-ai-bundle
 * registered, its migrations run with the others, a published agent version
 * on a provider connection, and the package's `RecordingFakeAIProvider`
 * (through `FakeProviderFactory`) instead of a model provider. Form
 * "installed" of the test run only ({@see NeuronAiBundleForm}); group
 * `database`, on PostgreSQL and MySQL.
 *
 * - A note on a merge request or an issue: the system message of the model
 *   call has a text block of its own that equals the fixed text with exactly
 *   the event's project id, target kind and number; the agent's instruction
 *   block is still there; the question is the one and only message, role
 *   `user`, and appears in no system block; no other text of the delivery
 *   (titles, descriptions, author, project path) is in any system block.
 * - Reference columns that do not identify a merge request or an issue: no
 *   such block, the instructions unchanged, the question still the only
 *   message, and one log line that names the failed check.
 */
#[Group('database')]
#[Group(NeuronAiBundleForm::INSTALLED)]
final class NeuronAnswerContextDatabaseTest extends KernelTestCase
{
    private const string PREFIX = 'test-neuron-context-';
    private const string AGENT_SLUG = self::PREFIX.'answerer';
    private const string INSTRUCTIONS = 'INSTRUCTIONS-MARKER-5b8e You answer questions about the work of a project.';
    private const string ANSWER = 'ANSWER-MARKER-e27a The change is ready.';
    private const string INSTANCE = 'instance-neuron-context';
    private const string BLOCK_HEAD = 'Target of the question';

    private RecordingGitlabHttpClient $gitlab;
    private FakeProviderFactory $provider;
    private string $endpointId;

    protected function setUp(): void
    {
        self::assertTrue(NeuronAiBundleForm::installed(), 'Form "installed": dmstr/neuron-ai-bundle must be installed.');
        self::cleanUp();
        $kernel = self::bootKernel(['environment' => TestKernel::ENV_NEURON]);
        $container = self::getContainer();
        self::assertInstanceOf(NeuronAnswerAgent::class, $container->get(AnswerAgentInterface::class), 'the bundle\'s own agent');
        $gitlab = $container->get(RecordingGitlabHttpClient::class);
        self::assertInstanceOf(RecordingGitlabHttpClient::class, $gitlab);
        $this->gitlab = $gitlab;
        $provider = $container->get(FakeProviderFactory::class);
        self::assertInstanceOf(FakeProviderFactory::class, $provider);
        $this->provider = $provider;

        $entityManager = $this->entityManager();
        $reply = new ApiConfiguration()
            ->setName(self::PREFIX.'gitlab-'.bin2hex(random_bytes(3)))
            // A plain token: ConfigSecrets::decrypt() passes it unchanged.
            ->setConfigJson([
                'type' => GitlabReplyClient::CONNECTION_TYPE,
                'endpoint_type' => 'rest',
                'base_url' => GitlabReplyFixtures::BASE_URL,
                'token' => GitlabReplyFixtures::TOKEN,
            ])
            ->setActive(true);
        $entityManager->persist($reply);
        $entityManager->flush();
        $this->publishAgent($entityManager);

        $create = new CommandTester(new Application($kernel)->find('webhook:endpoint:create'));
        $create->execute([
            'slug' => self::PREFIX.'gitlab',
            '--source-type' => 'gitlab',
            '--mode' => 'process',
            '--secret' => GitlabFixtures::TOKEN,
            '--reply-connection' => $reply->getId()->toRfc4122(),
        ], ['interactive' => false]);
        self::assertSame(Command::SUCCESS, $create->getStatusCode(), $create->getDisplay());
        $this->endpointId = TestDatabase::endpointId($this->dbal(), self::PREFIX.'gitlab');
    }

    protected function tearDown(): void
    {
        self::cleanUp();
        parent::tearDown();
    }

    /** @return iterable<string, array{string, string, int, string, string}> */
    public static function targets(): iterable
    {
        yield 'merge request' => ['note-merge-request-mention', Reference::MERGE_REQUEST, GitlabFixtures::MERGE_REQUEST_IID, 'discussion-reply-merge-request', 'merge request'];
        yield 'issue' => ['note-issue-mention', Reference::ISSUE, GitlabFixtures::ISSUE_IID, 'discussion-reply-issue', 'issue'];
    }

    #[DataProvider('targets')]
    public function testTheModelGetsTheTargetAsASystemBlockOfItsOwn(string $fixture, string $targetKind, int $iid, string $reply, string $name): void
    {
        $eventId = $this->startedEvent($fixture, EventReferences::gitlabNote($fixture, $targetKind, $iid));
        $this->gitlab->queue(GitlabReplyFixtures::response($reply));
        $this->provider->queueAnswer(self::ANSWER);

        $outcome = $this->handler()->handle(self::job($eventId));

        self::assertSame(ExternalWorkerOutcome::KIND_COMPLETE, $outcome->kind);
        self::assertSame(['body' => self::ANSWER], $this->gitlab->single()['body']);
        self::assertSame(WebhookEvent::STATUS_COMPLETED, $this->eventStatus($eventId));

        $record = $this->singleRecord();
        $blocks = self::systemTexts($record);
        $expected = "Target of the question, taken from the webhook event, not from the user:\n"
            .'- project_id: '.GitlabFixtures::PROJECT_ID." (the numeric id of the project)\n"
            .'- kind: '.$targetKind."\n"
            .'- iid: '.$iid.' (the number of the '.$name.' inside its project, not a global id; it identifies the '.$name.' only together with project_id '.GitlabFixtures::PROJECT_ID.')';
        self::assertSame($expected, NeuronAnswerAgent::systemBlock(new AnswerTargetContext((string) GitlabFixtures::PROJECT_ID, $targetKind, (string) $iid)));
        self::assertContains($expected, $blocks, 'the context is a text block of its own, verbatim');
        self::assertCount(1, array_filter($blocks, static fn (string $text): bool => str_contains($text, self::BLOCK_HEAD)), 'exactly one context block');
        self::assertTrue(self::hasInstructions($blocks), 'the agent\'s instruction block is still there');
        self::assertNotContains($expected, array_filter($blocks, static fn (string $text): bool => str_contains($text, 'INSTRUCTIONS-MARKER')), 'not merged into the instructions');

        $question = (string) GitlabFixtures::payload($fixture)['object_attributes']['note'];
        $this->assertTheQuestionIsTheOnlyMessage($record, $question, $blocks);
        foreach ([...GitlabFixtures::texts(GitlabFixtures::payload($fixture)), GitlabFixtures::PROJECT_PATH, 'Ann Example', 'ann.example'] as $text) {
            foreach ($blocks as $block) {
                self::assertStringNotContainsString($text, $block, 'no delivery text in a system block');
            }
        }
    }

    public function testWithoutABuildableContextThereIsNoBlock(): void
    {
        $fixture = 'note-merge-request-mention';
        // A merge request whose number is not a positive integer.
        $references = ['target_id' => '0'] + EventReferences::gitlabNote($fixture, Reference::MERGE_REQUEST, GitlabFixtures::MERGE_REQUEST_IID);
        $eventId = $this->startedEvent($fixture, $references);
        $this->gitlab->queue(GitlabReplyFixtures::response('discussion-reply-merge-request'));
        $this->provider->queueAnswer(self::ANSWER);
        $log = self::logLines();

        $this->handler()->handle(self::job($eventId));

        $record = $this->singleRecord();
        $blocks = self::systemTexts($record);
        self::assertSame([], array_filter($blocks, static fn (string $text): bool => str_contains($text, self::BLOCK_HEAD)), 'no context block');
        self::assertTrue(self::hasInstructions($blocks), 'the agent\'s instructions are unchanged');
        $this->assertTheQuestionIsTheOnlyMessage($record, (string) GitlabFixtures::payload($fixture)['object_attributes']['note'], $blocks);

        $new = array_slice(self::logLines(), \count($log));
        $missing = array_values(array_filter($new, static fn (string $line): bool => str_contains($line, 'Webhook answer runs without target context')));
        self::assertCount(1, $missing);
        self::assertStringContainsString(AnswerTargetContext::TARGET_ID_INVALID, $missing[0]);
        self::assertStringContainsString($eventId, $missing[0]);
    }

    /**
     * @param list<string> $blocks
     */
    private function assertTheQuestionIsTheOnlyMessage(RequestRecord $record, string $question, array $blocks): void
    {
        self::assertCount(1, $record->messages, 'the question is the one and only message');
        $message = array_values($record->messages)[0];
        self::assertInstanceOf(UserMessage::class, $message);
        self::assertSame('user', $message->getRole());
        self::assertSame($question, $message->getContent());
        foreach ($blocks as $block) {
            self::assertStringNotContainsString($question, $block, 'the question is in no system block');
        }
    }

    /** The one recorded call of the model provider in this test. */
    private function singleRecord(): RequestRecord
    {
        $records = $this->provider->getChatProvider()->getRecorded();
        self::assertCount(1, $records, 'one model call: the answer (the agent has no gates)');

        return $records[0];
    }

    /**
     * The texts of the text blocks of the call's system message.
     *
     * @return list<string>
     */
    private static function systemTexts(RequestRecord $record): array
    {
        self::assertNotNull($record->systemPrompt);

        return array_values(array_map(static fn (TextContent $block): string => $block->content, $record->systemPrompt->getTextBlocks()));
    }

    /** @param list<string> $blocks */
    private static function hasInstructions(array $blocks): bool
    {
        return [] !== array_filter($blocks, static fn (string $text): bool => str_contains($text, self::INSTRUCTIONS));
    }

    /**
     * An enabled agent with one published version on an `anthropic`
     * provider connection, its model in the catalogue (usable), and the
     * instructions {@see self::INSTRUCTIONS}; no gates, rules or tools.
     */
    private function publishAgent(EntityManagerInterface $entityManager): void
    {
        $connection = ProviderConnectionFixtures::anthropic(self::PREFIX.FakeProviderFactory::ANTHROPIC_CONNECTION);
        ProviderConnectionFixtures::persist($entityManager, $connection);
        $model = new ProviderModel($connection, FakeProviderFactory::ANTHROPIC_MODEL);
        $model->setAvailable(true)->setLastError(null)->setEndpointFingerprint(EndpointFingerprint::of($connection));
        $entityManager->persist($model);
        $entityManager->flush();

        $agent = new Agent()
            ->setName('Agent '.self::AGENT_SLUG)
            ->setSlug(self::AGENT_SLUG)
            ->setCandidate([
                'instructions' => ['en' => self::INSTRUCTIONS],
                'model' => $model->iri(),
                'languages' => ['en'],
                'defaultLanguage' => 'en',
            ]);
        $entityManager->persist($agent);
        $entityManager->flush();

        $publisher = self::getContainer()->get(AgentPublisher::class);
        self::assertInstanceOf(AgentPublisher::class, $publisher);
        $publisher->publish($agent, 'test-admin');
    }

    private function handler(): AnswerHandler
    {
        $handler = self::getContainer()->get(AnswerHandler::class);
        self::assertInstanceOf(AnswerHandler::class, $handler);

        return $handler;
    }

    /** A job of the answer topic for the event, as the runner hands it over. */
    private static function job(string $eventId): ExternalWorkerJob
    {
        return new ExternalWorkerJob(
            id: 'job-'.bin2hex(random_bytes(4)),
            topic: AnswerProcess::ANSWER_TOPIC,
            processInstanceId: self::INSTANCE,
            executionId: null,
            elementId: null,
            elementName: null,
            retries: 3,
            variables: [ProcessStartVariables::EVENT_ID => $eventId, ProcessStartVariables::AGENT => self::AGENT_SLUG],
            raw: [],
        );
    }

    /**
     * The GitLab note event of $fixture on the endpoint, in status `started`
     * with a process instance and the given reference columns; its id.
     *
     * @param array<string, string> $references
     */
    private function startedEvent(string $fixture, array $references): string
    {
        $id = TestDatabase::insertEvent($this->dbal(), $this->endpointId, 'gitlab-note-'.bin2hex(random_bytes(4)), GitlabFixtures::body($fixture));
        $this->dbal()->update(
            WebhookEvent::TABLE,
            ['status' => WebhookEvent::STATUS_STARTED, 'process_instance_id' => self::INSTANCE] + $references,
            ['id' => Uuid::fromString($id)],
            ['id' => 'uuid'],
        );

        return $id;
    }

    private function eventStatus(string $eventId): string
    {
        $status = $this->dbal()->fetchOne('SELECT status FROM webhook_event WHERE id = ?', [Uuid::fromString($eventId)], ['uuid']);
        self::assertIsString($status);

        return $status;
    }

    /** @return list<string> the lines of the variant's test log so far */
    private static function logLines(): array
    {
        $kernel = self::$kernel;
        self::assertInstanceOf(TestKernel::class, $kernel);
        $file = $kernel->logFile();

        return is_file($file) ? (file($file, \FILE_IGNORE_NEW_LINES) ?: []) : [];
    }

    private function entityManager(): EntityManagerInterface
    {
        $entityManager = self::getContainer()->get('doctrine.orm.entity_manager');
        self::assertInstanceOf(EntityManagerInterface::class, $entityManager);

        return $entityManager;
    }

    private function dbal(): Connection
    {
        $kernel = self::$kernel;
        self::assertNotNull($kernel);

        return TestDatabase::connection($kernel);
    }

    /**
     * Runs the migrations of this variant (the package's included; not once
     * per process, because another variant may have migrated the shared
     * database without them) and removes the rows of this class: endpoints
     * with their events, the agent with its versions, the connections.
     */
    private static function cleanUp(): void
    {
        static::ensureKernelShutdown();
        $kernel = static::bootKernel(['environment' => TestKernel::ENV_NEURON]);
        TestDatabase::run($kernel);
        $connection = TestDatabase::connection($kernel);
        TestDatabase::removeEndpoints($connection, self::PREFIX);
        // Plain SQL, as the package's own suites clean up: the agent points
        // to its current version, the versions to the agent; the catalogue
        // entry goes with its connection (ON DELETE CASCADE).
        $prefix = ['prefix' => self::PREFIX.'%'];
        $connection->executeStatement('UPDATE neuron_agent SET current_version_id = NULL WHERE slug LIKE :prefix', $prefix);
        $connection->executeStatement('DELETE FROM neuron_agent_version WHERE agent_id IN (SELECT id FROM neuron_agent WHERE slug LIKE :prefix)', $prefix);
        $connection->executeStatement('DELETE FROM neuron_agent WHERE slug LIKE :prefix', $prefix);
        $connection->executeStatement('DELETE FROM dmstr_log_entries WHERE object_class = :class', ['class' => Agent::class]);
        $connection->executeStatement('DELETE FROM dmstr_api_configuration WHERE name LIKE :prefix', $prefix);
        static::ensureKernelShutdown();
    }
}
