<?php

// file generated with AI assistance: Claude Code - 2026-12-07 14:20:00 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\Tests\Integration\Answer;

use Dmstr\ApiConfiguration\Entity\ApiConfiguration;
use Dmstr\Flowable\Worker\ExternalWorkerJob;
use Dmstr\Flowable\Worker\ExternalWorkerOutcome;
use Dmstr\Webhook\Answer\Agent\AnswerAgentResult;
use Dmstr\Webhook\Answer\AnswerFailure;
use Dmstr\Webhook\Answer\AnswerHandler;
use Dmstr\Webhook\Answer\ErrorAnswerHandler;
use Dmstr\Webhook\Entity\WebhookEvent;
use Dmstr\Webhook\Model\Reference;
use Dmstr\Webhook\Process\AnswerProcess;
use Dmstr\Webhook\Process\Start\ProcessStartVariables;
use Dmstr\Webhook\Reply\Gitlab\GitlabReplyClient;
use Dmstr\Webhook\Tests\Kernel\TestDatabase;
use Dmstr\Webhook\Tests\Kernel\TestKernel;
use Dmstr\Webhook\Tests\Support\EventReferences;
use Dmstr\Webhook\Tests\Support\FakeAnswerAgent;
use Dmstr\Webhook\Tests\Support\GitlabFixtures;
use Dmstr\Webhook\Tests\Support\GitlabReplyFixtures;
use Dmstr\Webhook\Tests\Support\RecordingGitlabHttpClient;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Uid\Uuid;

/**
 * The answer worker through the real container services against the
 * database (group `database`, CI only, on PostgreSQL and MySQL), in the
 * kernel with the host's agent {@see FakeAnswerAgent} and the recording
 * GitLab transport ({@see TestKernel::ENV_ANSWER}); the jobs are built by
 * hand, as FlowableBundle's runner would hand them over.
 *
 * - A stored GitLab note event in status `started`: one answer, posted as one
 *   reply in the note's discussion, the event `completed` with the note id as
 *   `reply_reference`; the same job again posts nothing and runs no agent.
 * - The agent fails on every attempt: retries below the attempt limit, the
 *   BPMN error at it with the category in `error`; the error answer then
 *   posts one note and ends the event `failed` with the category in `reason`
 *   and `error`.
 * - The event of a waiting process instance was deleted (e.g. by the
 *   retention, {@see \Dmstr\Webhook\Retention\WebhookEventPruner}): the
 *   answer task and the error answer both end with `complete`, without a
 *   post, an agent run or a retry, so the instance ends instead of waiting.
 *
 * Endpoints carry the slug prefix {@see self::PREFIX} and are removed by SQL
 * with their events ({@see TestDatabase::removeEndpoints()}); the reply
 * connections carry the name prefix {@see self::PREFIX} and are deleted
 * after them.
 */
#[Group('database')]
final class AnswerWorkerDatabaseTest extends KernelTestCase
{
    private const string PREFIX = 'test-answer-worker-';
    /** A mention of the bot in a discussion of merge request !12 of project 101. */
    private const string FIXTURE = 'note-merge-request-mention';
    private const string REPLY = 'discussion-reply-merge-request';
    private const string AGENT = '/api/agents/answerer';
    private const string INSTANCE = 'instance-answer-worker';

    private FakeAnswerAgent $agent;
    private RecordingGitlabHttpClient $gitlab;
    private string $endpointId;

    protected function setUp(): void
    {
        self::cleanUp();
        $kernel = self::bootKernel(['environment' => TestKernel::ENV_ANSWER]);
        $container = self::getContainer();
        $agent = $container->get(FakeAnswerAgent::class);
        self::assertInstanceOf(FakeAnswerAgent::class, $agent);
        $this->agent = $agent;
        $gitlab = $container->get(RecordingGitlabHttpClient::class);
        self::assertInstanceOf(RecordingGitlabHttpClient::class, $gitlab);
        $this->gitlab = $gitlab;

        $connection = new ApiConfiguration()
            ->setName(self::PREFIX.'gitlab-'.bin2hex(random_bytes(3)))
            // A plain token: ConfigSecrets::decrypt() passes it unchanged.
            ->setConfigJson([
                'type' => GitlabReplyClient::CONNECTION_TYPE,
                'endpoint_type' => 'rest',
                'base_url' => GitlabReplyFixtures::BASE_URL,
                'token' => GitlabReplyFixtures::TOKEN,
            ])
            ->setActive(true);
        $entityManager = $container->get('doctrine.orm.entity_manager');
        self::assertInstanceOf(EntityManagerInterface::class, $entityManager);
        $entityManager->persist($connection);
        $entityManager->flush();

        $create = new CommandTester(new Application($kernel)->find('webhook:endpoint:create'));
        $create->execute([
            'slug' => self::PREFIX.'gitlab',
            '--source-type' => 'gitlab',
            '--mode' => 'process',
            '--secret' => GitlabFixtures::TOKEN,
            '--reply-connection' => $connection->getId()->toRfc4122(),
        ], ['interactive' => false]);
        self::assertSame(Command::SUCCESS, $create->getStatusCode(), $create->getDisplay());
        $this->endpointId = TestDatabase::endpointId($this->dbal(), self::PREFIX.'gitlab');
    }

    protected function tearDown(): void
    {
        self::cleanUp();
        parent::tearDown();
    }

    public function testOneAnswerIsPostedAndRecordedAndARepeatedJobPostsNothing(): void
    {
        $eventId = $this->startedEvent();
        $this->gitlab->queue(GitlabReplyFixtures::response(self::REPLY));
        $job = self::job(AnswerProcess::ANSWER_TOPIC, $eventId);

        $outcome = $this->handler()->handle($job);

        self::assertSame(ExternalWorkerOutcome::KIND_COMPLETE, $outcome->kind);
        self::assertSame([], $outcome->variables);
        $request = $this->gitlab->single();
        self::assertSame('reply_to_discussion', $request['operation']);
        self::assertStringEndsWith('/discussions/'.self::discussionId().'/notes', $request['path']);
        self::assertSame(['body' => FakeAnswerAgent::ANSWER], $request['body']);

        // The agent ran once, with the question, the event's project and
        // the tool map of the configuration.
        self::assertCount(1, $this->agent->requests);
        $run = $this->agent->requests[0];
        self::assertSame(self::AGENT, $run->agent);
        self::assertSame(GitlabFixtures::payload(self::FIXTURE)['object_attributes']['note'], $run->question);
        self::assertSame((string) GitlabFixtures::PROJECT_ID, $run->projectId);
        self::assertSame(TestKernel::ANSWER_TOOLS, $run->toolProjectArguments);

        $row = $this->row($eventId);
        self::assertSame(WebhookEvent::STATUS_COMPLETED, $row['status']);
        self::assertSame((string) GitlabReplyFixtures::payload(self::REPLY)['id'], $row['reply_reference']);
        self::assertNull($row['reason']);
        self::assertNull($row['error']);
        self::assertNull($row['answer_claimed_at']);
        self::assertSame(1, (int) $row['answer_attempts']);

        // The same job again: nothing to do.
        $again = $this->handler()->handle($job);

        self::assertSame(ExternalWorkerOutcome::KIND_COMPLETE, $again->kind);
        self::assertCount(1, $this->gitlab->requests, 'no second request');
        self::assertCount(1, $this->agent->requests, 'no second run');
        self::assertSame($row, $this->row($eventId));
    }

    public function testAnAgentFailingOnEveryAttemptEndsWithTheErrorAnswer(): void
    {
        $eventId = $this->startedEvent();
        $job = self::job(AnswerProcess::ANSWER_TOPIC, $eventId);
        $this->agent->queue(...array_fill(0, TestKernel::ANSWER_MAX_ATTEMPTS, AnswerAgentResult::failed()));

        for ($attempt = 1; $attempt < TestKernel::ANSWER_MAX_ATTEMPTS; ++$attempt) {
            $outcome = $this->handler()->handle($job);

            self::assertSame(ExternalWorkerOutcome::KIND_FAIL, $outcome->kind, 'attempt '.$attempt);
            self::assertSame(AnswerFailure::AgentFailed->value, $outcome->message);
            self::assertSame('PT'.TestKernel::ANSWER_RETRY_DELAY.'S', $outcome->retryTimeout);
            self::assertGreaterThanOrEqual(1, $outcome->retries);
            $row = $this->row($eventId);
            self::assertSame(WebhookEvent::STATUS_STARTED, $row['status']);
            self::assertNull($row['error'], 'a retry is released without a category');
            self::assertNull($row['answer_claimed_at']);
            self::assertSame($attempt, (int) $row['answer_attempts']);
        }

        $last = $this->handler()->handle($job);

        self::assertSame(ExternalWorkerOutcome::KIND_BPMN_ERROR, $last->kind);
        self::assertSame(AnswerProcess::ERROR_CODE, $last->errorCode);
        self::assertSame([], $last->variables);
        self::assertCount(TestKernel::ANSWER_MAX_ATTEMPTS, $this->agent->requests);
        self::assertSame([], $this->gitlab->requests, 'nothing posted by the answer task');
        $row = $this->row($eventId);
        self::assertSame(WebhookEvent::STATUS_STARTED, $row['status']);
        self::assertSame(AnswerFailure::AgentFailed->value, $row['error']);
        self::assertNull($row['reply_reference']);

        // The error answer, reached through the BPMN error.
        $this->gitlab->queue(GitlabReplyFixtures::response(self::REPLY));
        $outcome = $this->errorHandler()->handle(self::job(AnswerProcess::ERROR_ANSWER_TOPIC, $eventId));

        self::assertSame(ExternalWorkerOutcome::KIND_COMPLETE, $outcome->kind);
        $request = $this->gitlab->single();
        self::assertSame('reply_to_discussion', $request['operation']);
        self::assertIsArray($request['body']);
        self::assertIsString($request['body']['body']);
        self::assertStringContainsString(AnswerFailure::AgentFailed->value, $request['body']['body']);
        self::assertStringContainsString(self::INSTANCE, $request['body']['body']);
        self::assertCount(TestKernel::ANSWER_MAX_ATTEMPTS, $this->agent->requests, 'the error answer runs no agent');

        $row = $this->row($eventId);
        self::assertSame(WebhookEvent::STATUS_FAILED, $row['status']);
        self::assertSame(AnswerFailure::AgentFailed->value, $row['reason']);
        self::assertSame(AnswerFailure::AgentFailed->value, $row['error']);
        self::assertSame((string) GitlabReplyFixtures::payload(self::REPLY)['id'], $row['reply_reference']);
        self::assertNull($row['answer_claimed_at']);
    }

    public function testTheJobsOfADeletedEventCompleteWithoutPostOrRetry(): void
    {
        $eventId = $this->startedEvent();
        $this->dbal()->delete(WebhookEvent::TABLE, ['id' => Uuid::fromString($eventId)], ['id' => 'uuid']);
        self::assertFalse($this->dbal()->fetchOne('SELECT 1 FROM webhook_event WHERE id = ?', [Uuid::fromString($eventId)], ['uuid']));

        $answer = $this->handler()->handle(self::job(AnswerProcess::ANSWER_TOPIC, $eventId));

        self::assertSame(ExternalWorkerOutcome::KIND_COMPLETE, $answer->kind);
        self::assertSame([], $answer->variables);
        self::assertSame([], $this->agent->requests, 'no agent run');
        self::assertSame([], $this->gitlab->requests, 'nothing posted');

        $errorAnswer = $this->errorHandler()->handle(self::job(AnswerProcess::ERROR_ANSWER_TOPIC, $eventId));

        self::assertSame(ExternalWorkerOutcome::KIND_COMPLETE, $errorAnswer->kind);
        self::assertSame([], $errorAnswer->variables);
        self::assertSame([], $this->agent->requests, 'no agent run');
        self::assertSame([], $this->gitlab->requests, 'nothing posted');
        self::assertFalse($this->dbal()->fetchOne('SELECT 1 FROM webhook_event WHERE id = ?', [Uuid::fromString($eventId)], ['uuid']), 'nothing written back');
    }

    private function handler(): AnswerHandler
    {
        $handler = self::getContainer()->get(AnswerHandler::class);
        self::assertInstanceOf(AnswerHandler::class, $handler);

        return $handler;
    }

    private function errorHandler(): ErrorAnswerHandler
    {
        $handler = self::getContainer()->get(ErrorAnswerHandler::class);
        self::assertInstanceOf(ErrorAnswerHandler::class, $handler);

        return $handler;
    }

    /** A job of the topic for the event, as the runner hands it over (flat variables). */
    private static function job(string $topic, string $eventId): ExternalWorkerJob
    {
        return new ExternalWorkerJob(
            id: 'job-'.bin2hex(random_bytes(4)),
            topic: $topic,
            processInstanceId: self::INSTANCE,
            executionId: null,
            elementId: null,
            elementName: null,
            retries: 3,
            variables: [ProcessStartVariables::EVENT_ID => $eventId, ProcessStartVariables::AGENT => self::AGENT],
            raw: [],
        );
    }

    /**
     * The GitLab note event of {@see self::FIXTURE} on the endpoint, stored
     * with its payload and the references the GitLab adapter writes, in
     * status `started` with a process instance; its id (RFC 4122).
     */
    private function startedEvent(): string
    {
        $id = TestDatabase::insertEvent($this->dbal(), $this->endpointId, 'gitlab-note-'.bin2hex(random_bytes(4)), GitlabFixtures::body(self::FIXTURE));
        $this->dbal()->update(
            WebhookEvent::TABLE,
            ['status' => WebhookEvent::STATUS_STARTED, 'process_instance_id' => self::INSTANCE] + EventReferences::gitlabNote(self::FIXTURE, Reference::MERGE_REQUEST, GitlabFixtures::MERGE_REQUEST_IID),
            ['id' => Uuid::fromString($id)],
            ['id' => 'uuid'],
        );

        return $id;
    }

    private static function discussionId(): string
    {
        return (string) GitlabFixtures::payload(self::FIXTURE)['object_attributes']['discussion_id'];
    }

    /**
     * @return array{status: string, reason: ?string, error: ?string, reply_reference: ?string, answer_claimed_at: mixed, answer_attempts: int|string}
     */
    private function row(string $eventId): array
    {
        $row = $this->dbal()->fetchAssociative(
            'SELECT status, reason, error, reply_reference, answer_claimed_at, answer_attempts FROM webhook_event WHERE id = ?',
            [Uuid::fromString($eventId)],
            ['uuid'],
        );
        self::assertIsArray($row, 'No event '.$eventId);

        /** @var array{status: string, reason: ?string, error: ?string, reply_reference: ?string, answer_claimed_at: mixed, answer_attempts: int|string} $row */
        return $row;
    }

    private function dbal(): Connection
    {
        $kernel = self::$kernel;
        self::assertNotNull($kernel);

        return TestDatabase::connection($kernel);
    }

    private static function cleanUp(): void
    {
        static::ensureKernelShutdown();
        $kernel = static::bootKernel(['environment' => TestKernel::ENV_ANSWER]);
        TestDatabase::migrate($kernel);
        $connection = TestDatabase::connection($kernel);
        TestDatabase::removeEndpoints($connection, self::PREFIX);
        $connection->executeStatement('DELETE FROM dmstr_api_configuration WHERE name LIKE ?', [self::PREFIX.'%']);
        static::ensureKernelShutdown();
    }
}

// - revised 2026-12-08 (jobs of a deleted event)
