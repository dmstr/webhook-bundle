<?php

// file generated with AI assistance: Claude Code - 2026-12-05 23:58:00 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\Tests\Integration\Process;

use Dmstr\ApiConfiguration\Entity\ApiConfiguration;
use Dmstr\Webhook\Entity\WebhookEvent;
use Dmstr\Webhook\Intake\WebhookIntake;
use Dmstr\Webhook\Model\Reference;
use Dmstr\Webhook\Process\ProcessEngineCall;
use Dmstr\Webhook\Process\ProcessEngineFailure;
use Dmstr\Webhook\Process\Start\ProcessStarter;
use Dmstr\Webhook\Process\Start\ProcessStartFailedException;
use Dmstr\Webhook\Process\Start\ProcessStartFailure;
use Dmstr\Webhook\Process\Start\ProcessStartOutcome;
use Dmstr\Webhook\Process\Start\ProcessStartVariables;
use Dmstr\Webhook\Process\Start\StartProcess;
use Dmstr\Webhook\Process\Start\UnrecoverableProcessStartException;
use Dmstr\Webhook\Tests\Kernel\TestDatabase;
use Dmstr\Webhook\Tests\Kernel\TestKernel;
use Dmstr\Webhook\Tests\Support\EventReferences;
use Dmstr\Webhook\Tests\Support\FakeProcessEngine;
use Dmstr\Webhook\Tests\Support\GitlabFixtures;
use Dmstr\Webhook\Tests\Support\TransportDrain;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\ErrorDetailsStamp;
use Symfony\Component\Uid\Uuid;

/**
 * The process start of a routed event against the database (group
 * `database`, CI only, on PostgreSQL and MySQL), in the kernel with the
 * host's fake engine ({@see TestKernel::ENV_FAKE_ENGINE}): the intake only
 * queues one {@see StartProcess} on the transport `webhook` and never calls
 * the engine; a real Messenger worker ({@see TransportDrain}) runs the
 * handler, which claims, looks up, starts and records. Covered: one
 * instance per mention with exactly the allowed variables, the same
 * delivery, a resend and a second message giving one instance, the console
 * twin, two endpoints on one connection, the repair after a crash between
 * start and record, the retry of a transient failure without waiting for
 * the lease, every failure category ending `failed`, and no engine text in
 * an exception, a stamp or the log file.
 *
 * Endpoints carry the slug prefix {@see self::PREFIX} and are removed by SQL
 * with their routes and events ({@see TestDatabase::removeEndpoints()}); the
 * connections carry the name prefix {@see self::PREFIX} and are deleted
 * after them.
 */
#[Group('database')]
final class ProcessStartDatabaseTest extends KernelTestCase
{
    private const string PREFIX = 'test-process-start-';
    private const string KEY = 'answer-mention';
    private const string AGENT = '/api/agents/reviewer';
    private const string MARKER = 'engine-text-marker-Qz7Lm3';
    private const array FLOWABLE = ['type' => 'flowable', 'endpoint_type' => 'rest', 'base_url' => 'https://flowable.example.com', 'auth_type' => 'basic'];

    private Application $application;
    private FakeProcessEngine $engine;
    private TransportDrain $drain;
    private string $logFile;
    private int $logOffset;

    protected function setUp(): void
    {
        self::cleanUp();
        $kernel = self::bootKernel(['environment' => TestKernel::ENV_FAKE_ENGINE]);
        self::assertInstanceOf(TestKernel::class, $kernel);
        $this->application = new Application($kernel);
        $engine = self::getContainer()->get(FakeProcessEngine::class);
        self::assertInstanceOf(FakeProcessEngine::class, $engine);
        $this->engine = $engine;
        $this->drain = new TransportDrain(self::getContainer());
        $this->logFile = $kernel->logFile();
        clearstatcache();
        $this->logOffset = is_file($this->logFile) ? (int) filesize($this->logFile) : 0;
    }

    protected function tearDown(): void
    {
        self::cleanUp();
        parent::tearDown();
    }

    /** @return iterable<string, array{string, string, int}> */
    public static function mentions(): iterable
    {
        yield 'mention on a merge request' => ['note-merge-request-mention', Reference::MERGE_REQUEST, GitlabFixtures::MERGE_REQUEST_IID];
        yield 'mention on an issue' => ['note-issue-mention', Reference::ISSUE, GitlabFixtures::ISSUE_IID];
    }

    #[DataProvider('mentions')]
    public function testTheIntakeQueuesAndTheWorkerStartsOneInstanceWithTheAllowedVariables(string $fixture, string $targetKind, int $targetIid): void
    {
        $connection = $this->connection('main');
        $endpointId = $this->endpoint('mention', $connection);
        $routeId = $this->route('mention', ['language=en', 'depth=2', ProcessStartVariables::EVENT_ID.'=spoofed']);

        $eventId = $this->receive('mention', $fixture);

        // The request only queued the start.
        self::assertSame(0, $this->engine->calls());
        self::assertSame(WebhookEvent::STATUS_ROUTED, $this->event($eventId)['status']);
        self::assertSame([$eventId], $this->drain->sentEventIds());

        self::assertSame(1, $this->drain->run());

        self::assertSame([], $this->drain->failures);
        self::assertCount(1, $this->engine->starts);
        $start = $this->engine->starts[0];
        $event = $this->event($eventId);
        self::assertSame(WebhookEvent::STATUS_STARTED, $event['status']);
        self::assertNull($event['reason']);
        self::assertSame($routeId, $event['route']);
        self::assertSame($start['instanceId'], $event['process_instance_id']);
        self::assertSame($connection->getId()->toRfc4122(), $start['connection']);
        self::assertSame(self::KEY, $start['key']);
        self::assertSame($event['dedupe_key'], $start['businessKey']);

        $references = EventReferences::gitlabNote($fixture, $targetKind, $targetIid);
        self::assertSame([
            'language' => 'en',
            'depth' => 2,
            'webhookEventId' => $eventId,
            'webhookEndpointId' => $endpointId,
            'webhookProjectKind' => $references['project_kind'],
            'webhookProjectId' => $references['project_id'],
            'webhookTargetKind' => $references['target_kind'],
            'webhookTargetId' => $references['target_id'],
            'webhookNoteKind' => $references['note_kind'],
            'webhookNoteId' => $references['note_id'],
            'webhookDiscussionKind' => $references['discussion_kind'],
            'webhookDiscussionId' => $references['discussion_id'],
            'webhookAgent' => self::AGENT,
        ], $start['variables']);
        EventReferences::assertNoGitlabText($start['variables'], $fixture);
        self::assertSame(1, $this->engine->calls(ProcessEngineCall::FindInstances));
        self::assertSame(1, $this->engine->calls(ProcessEngineCall::Start));
    }

    public function testTheSameDeliveryAResendAndASecondMessageStartOneInstance(): void
    {
        $this->endpoint('once', $this->connection('once'));
        $this->route('once');

        $eventId = $this->receive('once', 'note-merge-request-mention');
        self::assertSame(202, $this->intake('once', 'note-merge-request-mention'));
        self::assertSame(202, $this->intake('once', 'note-merge-request-mention-resend'));
        self::assertSame([$eventId], $this->drain->sentEventIds(), 'one message for the three deliveries');
        $this->drain->run();

        // The same message again, e.g. from a catch-up or a redelivery.
        $bus = self::getContainer()->get('messenger.default_bus');
        self::assertInstanceOf(MessageBusInterface::class, $bus);
        $bus->dispatch(new StartProcess($eventId));
        self::assertSame(1, $this->drain->run());

        self::assertCount(1, $this->engine->starts);
        self::assertSame(1, $this->engine->calls(ProcessEngineCall::Start));
        self::assertSame(WebhookEvent::STATUS_STARTED, $this->event($eventId)['status']);
        self::assertSame($this->engine->starts[0]['instanceId'], $this->event($eventId)['process_instance_id']);
        self::assertSame([], $this->drain->failures);

        // The starter itself: nothing to do for a started event.
        self::assertSame(ProcessStartOutcome::NothingToDo, $this->starter()->start($eventId));
        self::assertSame(1, $this->engine->calls(ProcessEngineCall::Start));
    }

    public function testTheConsoleTwinQueuesTheSameStart(): void
    {
        $this->endpoint('console', $this->connection('console'));
        $this->route('console');
        $fixture = 'note-merge-request-mention';
        $headers = [];
        foreach (GitlabFixtures::headers($fixture) as $name => $value) {
            $headers[] = $name.': '.$value;
        }
        $file = tempnam(sys_get_temp_dir(), 'webhook');
        self::assertIsString($file);

        try {
            file_put_contents($file, GitlabFixtures::body($fixture));
            $deliver = $this->execute('webhook:deliver', ['slug' => self::PREFIX.'console', 'file' => $file, '--header' => $headers]);
        } finally {
            unlink($file);
        }

        self::assertSame(Command::SUCCESS, $deliver->getStatusCode(), $deliver->getDisplay());
        self::assertSame(0, $this->engine->calls());
        $sent = $this->drain->sentEventIds();
        self::assertCount(1, $sent);
        self::assertSame(1, $this->drain->run());
        self::assertSame(WebhookEvent::STATUS_STARTED, $this->event($sent[0])['status']);
        self::assertCount(1, $this->engine->starts);
    }

    public function testTwoEndpointsOnOneConnectionStartOneInstanceEach(): void
    {
        $connection = $this->connection('shared');
        $first = $this->endpoint('first', $connection);
        $this->route('first');
        $second = $this->endpoint('second', $connection);
        $this->route('second');

        $firstEvent = $this->receive('first', 'note-merge-request-mention');
        $secondEvent = $this->receive('second', 'note-merge-request-mention');
        self::assertSame(2, $this->drain->run());

        // Same connection, definition and business key: the endpoint
        // variable tells the instances apart.
        self::assertCount(2, $this->engine->starts);
        self::assertSame($this->engine->starts[0]['businessKey'], $this->engine->starts[1]['businessKey']);
        self::assertSame([$first, $second], array_map(static fn (array $start): mixed => $start['variables'][ProcessStartVariables::ENDPOINT_ID], $this->engine->starts));
        self::assertSame($this->engine->starts[0]['instanceId'], $this->event($firstEvent)['process_instance_id']);
        self::assertSame($this->engine->starts[1]['instanceId'], $this->event($secondEvent)['process_instance_id']);
        self::assertNotSame($this->event($firstEvent)['process_instance_id'], $this->event($secondEvent)['process_instance_id']);
    }

    public function testAnInstanceStartedBeforeACrashIsFoundAndRecordedByTheRetry(): void
    {
        $this->endpoint('crash', $this->connection('crash'));
        $this->route('crash');
        $this->engine->crashAfterNextStart(new \RuntimeException(self::MARKER));

        $eventId = $this->receive('crash', 'note-merge-request-mention');
        $this->drain->run();

        // The instance exists, the event does not know it yet; the claim was
        // released, so the retry does not wait for the lease.
        self::assertCount(1, $this->engine->instances());
        self::assertCount(1, $this->drain->failures);
        self::assertTrue($this->drain->failures[0]['willRetry']);
        $event = $this->event($eventId);
        self::assertSame(WebhookEvent::STATUS_ROUTED, $event['status']);
        self::assertNull($event['process_instance_id']);
        self::assertNull($event['start_claimed_at']);
        $this->assertNoMarker();

        $this->drain->advance();
        self::assertSame(1, $this->drain->run());

        self::assertCount(1, $this->engine->starts, 'found, not started again');
        $event = $this->event($eventId);
        self::assertSame(WebhookEvent::STATUS_STARTED, $event['status']);
        self::assertSame($this->engine->starts[0]['instanceId'], $event['process_instance_id']);
        self::assertCount(1, $this->drain->failures);
        $this->assertNoMarker();
    }

    public function testATransientFailureIsRetriedWithoutWaitingForTheLease(): void
    {
        $this->endpoint('transient', $this->connection('transient'));
        $this->route('transient');
        $this->engine->failOn(ProcessEngineCall::Start, ProcessEngineFailure::EngineUnreachable, 2);

        $eventId = $this->receive('transient', 'note-merge-request-mention');
        $waited = 0;
        $this->drain->run();
        for ($round = 0; $round < 2; ++$round) {
            $this->drain->advance(60);
            $waited += 60;
            $this->drain->run();
        }

        self::assertLessThan(ProcessStarter::LEASE_SECONDS, $waited);
        self::assertCount(2, $this->drain->failures);
        foreach ($this->drain->failures as $failure) {
            self::assertTrue($failure['willRetry']);
        }
        self::assertSame(3, $this->engine->calls(ProcessEngineCall::Start));
        self::assertCount(1, $this->engine->starts);
        self::assertSame(WebhookEvent::STATUS_STARTED, $this->event($eventId)['status']);
    }

    /**
     * The failure, the category the event ends with, and the attempts until
     * Messenger gives up (one for an unrecoverable category; one and three
     * retries of the default retry strategy otherwise).
     *
     * @return iterable<string, array{string, string, int}>
     */
    public static function failures(): iterable
    {
        yield 'no connection' => ['no connection', ProcessEngineFailure::ConnectionMissing->value, 1];
        yield 'connection of another type' => ['wrong type', ProcessEngineFailure::ConnectionWrongType->value, 1];
        yield 'inactive connection' => ['inactive', ProcessEngineFailure::ConnectionInactive->value, 1];
        yield 'definition not deployed' => ['not deployed', ProcessEngineFailure::DefinitionNotDeployed->value, 1];
        yield 'start rejected' => ['rejected', ProcessEngineFailure::EngineRejected->value, 1];
        yield 'engine unreachable' => ['unreachable', ProcessEngineFailure::EngineUnreachable->value, 4];
        yield 'engine error' => ['error', ProcessEngineFailure::EngineError->value, 4];
    }

    #[DataProvider('failures')]
    public function testEveryFailureCategoryEndsFailedWithItsReason(string $failure, string $category, int $attempts): void
    {
        $connection = match ($failure) {
            'no connection' => null,
            'wrong type' => $this->connection('other', ['type' => 'example', 'endpoint_type' => 'rest']),
            'inactive' => $this->connection('inactive', active: false),
            default => $this->connection('failing'),
        };
        $this->endpoint('failing', $connection);
        $this->route('failing');
        match ($failure) {
            'not deployed' => $this->engine->failOn(ProcessEngineCall::Start, ProcessEngineFailure::DefinitionNotDeployed),
            'rejected' => $this->engine->failOn(ProcessEngineCall::Start, ProcessEngineFailure::EngineRejected),
            'unreachable' => $this->engine->failOn(ProcessEngineCall::Start, ProcessEngineFailure::EngineUnreachable),
            'error' => $this->engine->failOn(ProcessEngineCall::Start, ProcessEngineFailure::EngineError),
            default => null,
        };

        $eventId = $this->receive('failing', 'note-merge-request-mention');
        for ($round = 0; $round < 6; ++$round) {
            $this->drain->run();
            $this->drain->advance(60);
        }

        $event = $this->event($eventId);
        self::assertSame(WebhookEvent::STATUS_FAILED, $event['status']);
        self::assertSame($category, $event['reason']);
        self::assertNull($event['process_instance_id']);
        self::assertSame([], $this->engine->starts);
        self::assertCount($attempts, $this->drain->failures);
        foreach ($this->drain->failures as $index => $attempt) {
            self::assertSame($index < $attempts - 1, $attempt['willRetry'], 'attempt '.($index + 1));
            self::assertInstanceOf(HandlerFailedException::class, $attempt['throwable']);
            $wrapped = $attempt['throwable']->getPrevious();
            self::assertInstanceOf(ProcessStartFailedException::class, $wrapped);
            self::assertSame($category, $wrapped->category);
            self::assertSame(1 === $attempts, $wrapped instanceof UnrecoverableProcessStartException);
            self::assertNull($wrapped->getPrevious());
        }
        self::assertStringContainsString($category, $this->log());
    }

    public function testAnEventWhoseRouteWentAwayFailsAtOnce(): void
    {
        $this->endpoint('changed', $this->connection('changed'));
        $routeId = $this->route('changed');
        $eventId = $this->receive('changed', 'note-merge-request-mention');
        // The route went away after the routing (and out of the identity map).
        $this->dbal()->executeStatement('DELETE FROM webhook_route WHERE id = ?', [Uuid::fromString($routeId)], ['uuid']);
        $this->entityManager()->clear();

        $this->drain->run();

        self::assertSame(WebhookEvent::STATUS_FAILED, $this->event($eventId)['status']);
        self::assertSame(ProcessStartFailure::ROUTE_MISSING, $this->event($eventId)['reason']);
        self::assertCount(1, $this->drain->failures);
        self::assertSame(0, $this->engine->calls());
    }

    /** The test kernel's process start, for direct calls. */
    private function starter(): ProcessStarter
    {
        $starter = self::getContainer()->get(ProcessStarter::class);
        self::assertInstanceOf(ProcessStarter::class, $starter);

        return $starter;
    }

    /**
     * A connection named with {@see self::PREFIX}, persisted.
     *
     * @param array<string, mixed> $config
     */
    private function connection(string $name, array $config = self::FLOWABLE, bool $active = true): ApiConfiguration
    {
        $connection = new ApiConfiguration()
            ->setName(self::PREFIX.$name.'-'.bin2hex(random_bytes(3)))
            ->setConfigJson($config)
            ->setActive($active);
        $entityManager = $this->entityManager();
        $entityManager->persist($connection);
        $entityManager->flush();

        return $connection;
    }

    private function entityManager(): EntityManagerInterface
    {
        $entityManager = self::getContainer()->get('doctrine.orm.entity_manager');
        self::assertInstanceOf(EntityManagerInterface::class, $entityManager);

        return $entityManager;
    }

    /**
     * A GitLab endpoint in mode `process` as in the fixture matrix (the bot
     * as own identity, the author of the fixtures on the allowlist), created
     * with the console; its id (RFC 4122).
     */
    private function endpoint(string $name, ?ApiConfiguration $connection): string
    {
        $input = [
            'slug' => self::PREFIX.$name,
            '--source-type' => 'gitlab',
            '--mode' => 'process',
            '--secret' => GitlabFixtures::TOKEN,
            '--actor-id' => GitlabFixtures::BOT_ID,
            '--actor-handle' => GitlabFixtures::BOT_HANDLE,
            '--allowed-actor-ids' => GitlabFixtures::ANN_ID,
        ];
        if (null !== $connection) {
            $input['--flowable-connection'] = $connection->getId()->toRfc4122();
        }
        $create = $this->execute('webhook:endpoint:create', $input);
        self::assertSame(Command::SUCCESS, $create->getStatusCode(), $create->getDisplay());

        return TestDatabase::endpointId($this->dbal(), self::PREFIX.$name);
    }

    /**
     * The one catch-all route of the endpoint, created with the console;
     * its id (RFC 4122).
     *
     * @param list<string> $variables
     */
    private function route(string $endpoint, array $variables = []): string
    {
        $input = [
            'name' => 'all',
            '--endpoint' => self::PREFIX.$endpoint,
            '--process-definition-key' => self::KEY,
            '--agent' => self::AGENT,
        ];
        if ([] !== $variables) {
            $input['--variable'] = $variables;
        }
        $create = $this->execute('webhook:route:create', $input);
        self::assertSame(Command::SUCCESS, $create->getStatusCode(), $create->getDisplay());

        $id = $this->dbal()->fetchOne(
            'SELECT r.id FROM webhook_route r JOIN webhook_endpoint e ON e.id = r.endpoint_id WHERE e.slug = ?',
            [self::PREFIX.$endpoint],
        );
        self::assertNotFalse($id);

        return TestDatabase::uuid($this->dbal(), $id);
    }

    /** Delivers a GitLab fixture through the kernel's intake; its one routed event (RFC 4122). */
    private function receive(string $endpoint, string $fixture): string
    {
        $outcome = $this->intakeService()->receive(self::request($endpoint, $fixture), self::PREFIX.$endpoint);

        self::assertSame(202, $outcome->statusCode());
        self::assertCount(1, $outcome->events);
        $eventId = $outcome->events[0]->eventId;
        self::assertNotNull($eventId);
        self::assertSame(WebhookEvent::STATUS_ROUTED, $this->event($eventId->toRfc4122())['status']);

        return $eventId->toRfc4122();
    }

    /** Delivers a GitLab fixture through the kernel's intake; the HTTP status. */
    private function intake(string $endpoint, string $fixture): int
    {
        return $this->intakeService()->receive(self::request($endpoint, $fixture), self::PREFIX.$endpoint)->statusCode();
    }

    /** The request of a GitLab fixture, as the HTTP path hands it to the intake. */
    private static function request(string $endpoint, string $fixture): Request
    {
        $request = Request::create('/webhook/'.self::PREFIX.$endpoint, 'POST', server: ['REMOTE_ADDR' => '127.0.0.1'], content: GitlabFixtures::body($fixture));
        foreach (GitlabFixtures::headers($fixture) as $name => $value) {
            $request->headers->set($name, $value);
        }

        return $request;
    }

    private function intakeService(): WebhookIntake
    {
        $intake = self::getContainer()->get(WebhookIntake::class);
        self::assertInstanceOf(WebhookIntake::class, $intake);

        return $intake;
    }

    /**
     * The start columns of an event.
     *
     * @return array{status: string, reason: ?string, route: ?string, dedupe_key: string, process_instance_id: ?string, start_claimed_at: mixed}
     */
    private function event(string $eventId): array
    {
        $row = $this->dbal()->fetchAssociative(
            'SELECT status, reason, route, dedupe_key, process_instance_id, start_claimed_at FROM webhook_event WHERE id = ?',
            [Uuid::fromString($eventId)],
            ['uuid'],
        );
        self::assertIsArray($row, 'No event '.$eventId);

        /** @var array{status: string, reason: ?string, route: ?string, dedupe_key: string, process_instance_id: ?string, start_claimed_at: mixed} $row */
        return $row;
    }

    /** The marker of the engine text is nowhere: not in an exception, a stamp of the transport or the log file. */
    private function assertNoMarker(): void
    {
        foreach ($this->drain->failures as $failure) {
            for ($throwable = $failure['throwable']; null !== $throwable; $throwable = $throwable->getPrevious()) {
                self::assertStringNotContainsString(self::MARKER, $throwable->getMessage());
            }
        }
        foreach ($this->drain->transport()->getSent() as $envelope) {
            foreach ($envelope->all(ErrorDetailsStamp::class) as $stamp) {
                self::assertInstanceOf(ErrorDetailsStamp::class, $stamp);
                self::assertStringNotContainsString(self::MARKER, $stamp->getExceptionMessage());
                self::assertStringNotContainsString(self::MARKER, (string) $stamp->getFlattenException()?->getAsString());
            }
        }
        self::assertStringNotContainsString(self::MARKER, $this->log());
    }

    /** What this test wrote to the log file of the kernel. */
    private function log(): string
    {
        clearstatcache();

        return is_file($this->logFile) ? (string) file_get_contents($this->logFile, false, null, $this->logOffset) : '';
    }

    /**
     * @param array<string, mixed> $input
     */
    private function execute(string $name, array $input): CommandTester
    {
        $tester = new CommandTester($this->application->find($name));
        $tester->execute($input, ['interactive' => false]);

        return $tester;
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
        $kernel = static::bootKernel(['environment' => TestKernel::ENV_FAKE_ENGINE]);
        TestDatabase::migrate($kernel);
        $connection = TestDatabase::connection($kernel);
        TestDatabase::removeEndpoints($connection, self::PREFIX);
        $connection->executeStatement('DELETE FROM dmstr_api_configuration WHERE name LIKE ?', [self::PREFIX.'%']);
        static::ensureKernelShutdown();
    }
}
