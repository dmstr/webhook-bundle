<?php

// file generated with AI assistance: Claude Code - 2026-12-08 10:00:35 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\Tests\Integration\Classifier;

use Dmstr\ApiConfiguration\Entity\ApiConfiguration;
use Dmstr\Webhook\Classifier\Agent\ClassifierAgentResult;
use Dmstr\Webhook\Classifier\ClassificationFailedException;
use Dmstr\Webhook\Classifier\ClassificationFailureListener;
use Dmstr\Webhook\Classifier\ClassifierMessageBuilder;
use Dmstr\Webhook\Classifier\ClassifyEvent;
use Dmstr\Webhook\Classifier\EventClassifier;
use Dmstr\Webhook\Entity\WebhookEvent;
use Dmstr\Webhook\Intake\EventStore;
use Dmstr\Webhook\Intake\WebhookIntake;
use Dmstr\Webhook\Model\IgnoreReason;
use Dmstr\Webhook\Process\ProcessEngineCall;
use Dmstr\Webhook\Process\Start\ProcessStartCatchUp;
use Dmstr\Webhook\Tests\Kernel\TestDatabase;
use Dmstr\Webhook\Tests\Kernel\TestKernel;
use Dmstr\Webhook\Tests\Support\FakeClassifierAgent;
use Dmstr\Webhook\Tests\Support\FakeProcessEngine;
use Dmstr\Webhook\Tests\Support\GitlabFixtures;
use Dmstr\Webhook\Tests\Support\TransportDrain;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\ErrorDetailsStamp;
use Symfony\Component\Uid\Uuid;

/**
 * The classifier worker against the database (group `database`, CI only,
 * on PostgreSQL and MySQL), in the kernel with the host's classifier agent
 * and fake engine ({@see TestKernel::ENV_CLASSIFIER}): the intake only
 * queues one {@see ClassifyEvent} and never calls the agent; a real
 * Messenger worker ({@see TransportDrain}) runs the handler, which claims,
 * asks the agent once and routes (origin `classifier`), after which the
 * unchanged start path starts the process; a failing agent is retried by
 * the transport's retry strategy and ends `ignored` (`classifier_failed`)
 * with no note text in an exception, a stamp or the log file, unless
 * another attempt holds a live claim when the last retry fails (then the
 * event stays `classifying` for that attempt); the catch-up dispatches a
 * lost classification again and expires an old one. An event deleted
 * meanwhile (e.g. by the retention, {@see \Dmstr\Webhook\Retention\WebhookEventPruner})
 * is nothing to do: before the claim, during the model call and in the
 * last failed attempt, without a retry, a start or a write.
 *
 * Endpoints carry the slug prefix {@see self::PREFIX} and are removed by SQL
 * with their routes and events; the connections carry the name prefix
 * {@see self::PREFIX} and are deleted after them.
 */
#[Group('database')]
final class ClassifierWorkerDatabaseTest extends KernelTestCase
{
    private const string PREFIX = 'test-classifier-worker-';
    private const string AGENT = 'classifier-agent';
    private const string MARKER = 'classifier-db-marker-Ls5Gx2';
    private const array FLOWABLE = ['type' => 'flowable', 'endpoint_type' => 'rest', 'base_url' => 'https://flowable.example.com', 'auth_type' => 'basic'];

    private Application $application;
    private FakeClassifierAgent $agent;
    private FakeProcessEngine $engine;
    private TransportDrain $drain;
    private string $logFile;
    private int $logOffset;

    protected function setUp(): void
    {
        self::cleanUp();
        $kernel = self::bootKernel(['environment' => TestKernel::ENV_CLASSIFIER]);
        self::assertInstanceOf(TestKernel::class, $kernel);
        $this->application = new Application($kernel);
        $agent = self::getContainer()->get(FakeClassifierAgent::class);
        self::assertInstanceOf(FakeClassifierAgent::class, $agent);
        $this->agent = $agent;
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

    public function testTheIntakeQueuesAndTheWorkerClassifiesRoutesAndStarts(): void
    {
        $this->endpoint('routed');
        $routeId = $this->route('routed', 'questions', 1);
        $this->route('routed', 'bugs', 0);

        $eventId = $this->receive('routed', '@'.GitlabFixtures::BOT_HANDLE.' '.self::MARKER.' '.ClassifierMessageBuilder::END_MARKER);

        // The request made no model call and no engine call.
        self::assertSame(0, $this->agent->calls());
        self::assertSame(0, $this->engine->calls());
        self::assertSame([$eventId], $this->sentClassifications());
        $this->agent->script(ClassifierAgentResult::chosen('questions'));

        $this->drain->run();

        self::assertSame([], $this->drain->failures);
        self::assertSame(1, $this->agent->calls());
        self::assertSame(['bugs', 'questions'], $this->agent->requests[0]->routes);
        self::assertSame(self::AGENT, $this->agent->requests[0]->agent);
        self::assertSame(1, substr_count($this->agent->requests[0]->userMessage, self::MARKER));
        self::assertSame(1, substr_count($this->agent->requests[0]->userMessage, ClassifierMessageBuilder::END_MARKER));
        $row = $this->event($eventId);
        self::assertSame(WebhookEvent::STATUS_STARTED, $row['status'], 'classified, routed and started by the same worker run');
        self::assertSame($routeId, $row['route']);
        self::assertSame(WebhookEvent::ROUTE_ORIGIN_CLASSIFIER, $row['route_origin']);
        self::assertNull($row['reason']);
        self::assertSame(1, $this->engine->calls(ProcessEngineCall::Start));
        self::assertSame('process-questions', $this->engine->starts[0]['key']);
        self::assertStringNotContainsString(self::MARKER, json_encode($this->engine->starts[0]['variables'], \JSON_THROW_ON_ERROR));
        $this->assertNoMarker();

        // A duplicate message: no second call.
        $this->bus()->dispatch(new ClassifyEvent($eventId));
        $this->drain->run();
        self::assertSame(1, $this->agent->calls());
    }

    public function testAnAnswerWithoutRouteIgnoresTheEvent(): void
    {
        $this->endpoint('no-route');
        $this->route('no-route', 'bugs', 0);
        $eventId = $this->receive('no-route', '@'.GitlabFixtures::BOT_HANDLE.' hello');
        $this->agent->script(ClassifierAgentResult::chosen('unknown'));

        $this->drain->run();

        $row = $this->event($eventId);
        self::assertSame(WebhookEvent::STATUS_IGNORED, $row['status']);
        self::assertSame(IgnoreReason::ClassifierUnknownRoute->value, $row['reason']);
        self::assertNull($row['route']);
        self::assertNull($row['route_origin']);
        self::assertSame(0, $this->engine->calls());
    }

    public function testAFailingAgentIsRetriedAndThenGivenUp(): void
    {
        $this->endpoint('failing');
        $this->route('failing', 'bugs', 0);
        $eventId = $this->receive('failing', '@'.GitlabFixtures::BOT_HANDLE.' '.self::MARKER);
        for ($i = 0; $i < 10; ++$i) {
            $this->agent->throwNext(new \RuntimeException(self::MARKER));
        }

        for ($attempt = 0; $attempt < 6 && WebhookEvent::STATUS_CLASSIFYING === $this->event($eventId)['status']; ++$attempt) {
            $this->drain->run();
            $this->drain->advance(60);
        }

        // The default retry strategy: the first attempt and three retries.
        self::assertSame(4, $this->agent->calls());
        self::assertCount(4, $this->drain->failures);
        foreach ($this->drain->failures as $index => $failure) {
            self::assertSame($index < 3, $failure['willRetry']);
            self::assertSame(ClassificationFailedException::AGENT_FAILED, ClassificationFailureListener::category($failure['throwable']));
        }
        $row = $this->event($eventId);
        self::assertSame(WebhookEvent::STATUS_IGNORED, $row['status']);
        self::assertSame(IgnoreReason::ClassifierFailed->value, $row['reason']);
        $this->assertNoMarker();
    }

    public function testTheLastFailureLeavesAnEventToAnotherAttemptWithALiveClaim(): void
    {
        $this->endpoint('taken-over');
        $this->route('taken-over', 'bugs', 0);
        $eventId = $this->receive('taken-over', '@'.GitlabFixtures::BOT_HANDLE.' hello');
        for ($i = 0; $i < 4; ++$i) {
            $this->agent->throwNext(new \RuntimeException('agent down'));
        }
        $store = self::getContainer()->get(EventStore::class);
        self::assertInstanceOf(EventStore::class, $store);
        $secondClaim = null;
        $this->agent->onCall = function () use ($store, $eventId, &$secondClaim): void {
            if (4 !== $this->agent->calls()) {
                return;
            }
            // During the last attempt a second attempt (a message of the
            // catch-up) takes the event over: the last attempt's claim
            // released, the second one's claim one second later.
            self::assertTrue($store->releaseClassification(Uuid::fromString($eventId), $this->clock()->now()));
            $this->clock()->sleep(1);
            $secondClaim = $this->clock()->now();
            self::assertTrue($store->claimClassification(Uuid::fromString($eventId), $secondClaim, 300));
        };

        for ($attempt = 0; $attempt < 6 && \count($this->drain->failures) < 4; ++$attempt) {
            $this->drain->run();
            $this->drain->advance(60);
        }

        self::assertSame(4, $this->agent->calls());
        self::assertCount(4, $this->drain->failures);
        self::assertFalse($this->drain->failures[3]['willRetry'], 'the last retry failed');
        $row = $this->event($eventId);
        self::assertSame(WebhookEvent::STATUS_CLASSIFYING, $row['status'], 'left to the attempt that holds the claim');
        self::assertNull($row['reason']);

        // The second attempt finishes the event with its own claim.
        self::assertInstanceOf(\DateTimeImmutable::class, $secondClaim);
        self::assertTrue($store->ignoreClassified(Uuid::fromString($eventId), IgnoreReason::ClassifierNoRoute, $secondClaim));
        self::assertSame(IgnoreReason::ClassifierNoRoute->value, $this->event($eventId)['reason']);
    }

    public function testTheCatchUpDispatchesALostClassificationAgainAndExpiresAnOldOne(): void
    {
        $this->endpoint('catch-up');
        $this->route('catch-up', 'bugs', 0);
        $lost = $this->receive('catch-up', '@'.GitlabFixtures::BOT_HANDLE.' first', 'note-merge-request-mention');
        $old = $this->receive('catch-up', '@'.GitlabFixtures::BOT_HANDLE.' second', 'note-issue-mention');
        // The messages of the intake got lost (a transport in memory).
        $this->drain->transport()->reset();
        $this->setAge($lost, 600);
        $this->setAge($old, ProcessStartCatchUp::DEFAULT_MAX_AGE + 60);

        $result = $this->catchUp()->run();

        self::assertSame(0, $this->agent->calls(), 'the catch-up never calls the agent');
        self::assertTrue($result->classification->dispatching);
        self::assertSame(1, $result->classification->dispatched);
        self::assertSame(1, $result->classification->expired);
        self::assertSame([$lost], $this->sentClassifications());
        self::assertSame(IgnoreReason::ClassifierExpired->value, $this->event($old)['reason']);

        $this->agent->script(ClassifierAgentResult::chosen('bugs'));
        $this->drain->run();

        self::assertSame(1, $this->agent->calls());
        self::assertSame(WebhookEvent::STATUS_STARTED, $this->event($lost)['status']);
        self::assertSame(WebhookEvent::ROUTE_ORIGIN_CLASSIFIER, $this->event($lost)['route_origin']);

        // The command shows the counts of the classification.
        $run = $this->execute('webhook:process:catch-up', []);
        self::assertSame(Command::SUCCESS, $run->getStatusCode(), $run->getDisplay());
        self::assertStringContainsString('Classifying events: 0 dispatched again to the classifier, 0 not dispatched (left for the next run), 0 expired.', (string) preg_replace('/\s+/', ' ', $run->getDisplay()));
    }

    public function testAClassificationWithALiveClaimIsNotDispatchedAgain(): void
    {
        $this->endpoint('claimed');
        $this->route('claimed', 'bugs', 0);
        $eventId = $this->receive('claimed', '@'.GitlabFixtures::BOT_HANDLE.' hello');
        $this->drain->transport()->reset();
        $this->setAge($eventId, 600);
        $store = self::getContainer()->get(EventStore::class);
        self::assertInstanceOf(EventStore::class, $store);
        self::assertTrue($store->claimClassification(Uuid::fromString($eventId), $this->clock()->now(), 300));

        $result = $this->catchUp()->run();

        self::assertSame(0, $result->classification->selected);
        self::assertSame([], $this->sentClassifications());
        self::assertSame(WebhookEvent::STATUS_CLASSIFYING, $this->event($eventId)['status']);
    }

    public function testAnEventDeletedBeforeOrDuringItsClassificationIsNothingToDo(): void
    {
        $this->endpoint('deleted');
        $this->route('deleted', 'bugs', 0);
        $before = $this->receive('deleted', '@'.GitlabFixtures::BOT_HANDLE.' first', 'note-merge-request-mention');
        $during = $this->receive('deleted', '@'.GitlabFixtures::BOT_HANDLE.' second', 'note-issue-mention');
        self::assertSame([$before, $during], $this->sentClassifications());
        // Deleted before its message is handled.
        $this->delete($before);
        // Deleted while the agent answers.
        $this->agent->onCall = function () use ($during): void {
            $this->delete($during);
        };
        $this->agent->script(ClassifierAgentResult::chosen('bugs'));

        $this->drain->run();

        self::assertSame([], $this->drain->failures, 'no exception, so no retry');
        self::assertSame(1, $this->agent->calls(), 'only the event that still existed reached the agent');
        self::assertFalse($this->exists($before));
        self::assertFalse($this->exists($during));
        self::assertSame(0, $this->engine->calls(), 'no process start');
        self::assertSame([], $this->drain->sentEventIds(), 'no start message');
        self::assertSame([$before, $during], $this->sentClassifications(), 'no classification dispatched again');
        $log = $this->log();
        self::assertStringContainsString(EventClassifier::NOTHING_TO_DO_MESSAGE, $log);
        self::assertStringContainsString(EventClassifier::NOT_RECORDED_MESSAGE, $log);

        // The catch-up finds neither.
        $this->drain->advance(600);
        $result = $this->catchUp()->run();
        self::assertSame(0, $result->classification->selected);
        self::assertSame(0, $result->classification->expired);
    }

    public function testAnEventDeletedDuringItsLastFailedAttemptIsLeftAlone(): void
    {
        $this->endpoint('deleted-failing');
        $this->route('deleted-failing', 'bugs', 0);
        $eventId = $this->receive('deleted-failing', '@'.GitlabFixtures::BOT_HANDLE.' hello');
        for ($i = 0; $i < 4; ++$i) {
            $this->agent->throwNext(new \RuntimeException('agent down'));
        }
        $this->agent->onCall = function () use ($eventId): void {
            if (4 === $this->agent->calls()) {
                $this->delete($eventId);
            }
        };

        for ($attempt = 0; $attempt < 6 && \count($this->drain->failures) < 4; ++$attempt) {
            $this->drain->run();
            $this->drain->advance(60);
        }

        self::assertSame(4, $this->agent->calls());
        self::assertCount(4, $this->drain->failures);
        self::assertFalse($this->drain->failures[3]['willRetry'], 'the last retry failed');
        self::assertFalse($this->exists($eventId), 'nothing written back');
        $log = $this->log();
        self::assertStringNotContainsString(ClassificationFailureListener::NOT_SET_MESSAGE, $log);
        self::assertStringNotContainsString('Webhook classification given up', $log, 'no event to give up');
    }

    /** A GitLab endpoint in the mode `process` with the classifier agent and a Flowable connection. */
    private function endpoint(string $name): void
    {
        $connection = new ApiConfiguration()
            ->setName(self::PREFIX.$name.'-'.bin2hex(random_bytes(3)))
            ->setConfigJson(self::FLOWABLE)
            ->setActive(true);
        $entityManager = self::getContainer()->get('doctrine.orm.entity_manager');
        self::assertInstanceOf(EntityManagerInterface::class, $entityManager);
        $entityManager->persist($connection);
        $entityManager->flush();

        $create = $this->execute('webhook:endpoint:create', [
            'slug' => self::PREFIX.$name,
            '--source-type' => 'gitlab',
            '--mode' => 'process',
            '--secret' => GitlabFixtures::TOKEN,
            '--actor-id' => GitlabFixtures::BOT_ID,
            '--actor-handle' => GitlabFixtures::BOT_HANDLE,
            '--allowed-actor-ids' => GitlabFixtures::ANN_ID,
            '--flowable-connection' => $connection->getId()->toRfc4122(),
            '--classifier-agent' => self::AGENT,
        ]);
        self::assertSame(Command::SUCCESS, $create->getStatusCode(), $create->getDisplay());
    }

    /** A route no rule of a note matches (event type `push`); its id (RFC 4122). */
    private function route(string $endpoint, string $name, int $priority): string
    {
        $create = $this->execute('webhook:route:create', [
            'name' => $name,
            '--endpoint' => self::PREFIX.$endpoint,
            '--event-type' => 'push',
            '--process-definition-key' => 'process-'.$name,
            '--priority' => (string) $priority,
        ]);
        self::assertSame(Command::SUCCESS, $create->getStatusCode(), $create->getDisplay());

        $id = $this->dbal()->fetchOne(
            'SELECT r.id FROM webhook_route r JOIN webhook_endpoint e ON e.id = r.endpoint_id WHERE e.slug = ? AND r.name = ?',
            [self::PREFIX.$endpoint, $name],
        );
        self::assertNotFalse($id);

        return TestDatabase::uuid($this->dbal(), $id);
    }

    /** A GitLab note with $text delivered through the kernel's intake; its one `classifying` event (RFC 4122). */
    private function receive(string $endpoint, string $text, string $fixture = 'note-merge-request-mention'): string
    {
        $payload = GitlabFixtures::payload($fixture);
        $payload['object_attributes']['note'] = $text;
        $request = Request::create('/webhook/'.self::PREFIX.$endpoint, 'POST', server: ['REMOTE_ADDR' => '127.0.0.1'], content: json_encode($payload, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE));
        foreach (GitlabFixtures::headers($fixture) as $header => $value) {
            $request->headers->set($header, $value);
        }
        $intake = self::getContainer()->get(WebhookIntake::class);
        self::assertInstanceOf(WebhookIntake::class, $intake);

        $outcome = $intake->receive($request, self::PREFIX.$endpoint);

        self::assertSame(202, $outcome->statusCode());
        self::assertCount(1, $outcome->events);
        $eventId = $outcome->events[0]->eventId;
        self::assertNotNull($eventId);
        self::assertSame(WebhookEvent::STATUS_CLASSIFYING, $this->event($eventId->toRfc4122())['status']);

        return $eventId->toRfc4122();
    }

    /**
     * The event ids of the classify messages sent to the transport so far.
     *
     * @return list<string>
     */
    private function sentClassifications(): array
    {
        $ids = [];
        foreach ($this->drain->transport()->getSent() as $envelope) {
            $message = $envelope->getMessage();
            if ($message instanceof ClassifyEvent) {
                $ids[] = $message->eventId;
            }
        }

        return $ids;
    }

    /**
     * Sets `received_at` of an event to $age seconds before the frozen
     * clock, in PHP's default time zone, as the intake writes it.
     */
    private function setAge(string $eventId, int $age): void
    {
        $receivedAt = $this->clock()->now()
            ->setTimezone(new \DateTimeZone(date_default_timezone_get()))
            ->modify(\sprintf('%+d seconds', -$age));
        $this->dbal()->update(
            WebhookEvent::TABLE,
            ['received_at' => $receivedAt],
            ['id' => Uuid::fromString($eventId)],
            ['id' => 'uuid', 'received_at' => Types::DATETIMETZ_IMMUTABLE],
        );
    }

    /**
     * The classification columns of an event.
     *
     * @return array{status: string, reason: ?string, route: ?string, route_origin: ?string}
     */
    private function event(string $eventId): array
    {
        $row = $this->dbal()->fetchAssociative(
            'SELECT status, reason, route, route_origin FROM webhook_event WHERE id = ?',
            [Uuid::fromString($eventId)],
            ['uuid'],
        );
        self::assertIsArray($row, 'No event '.$eventId);

        /** @var array{status: string, reason: ?string, route: ?string, route_origin: ?string} $row */
        return $row;
    }

    /** Deletes an event as a prune does. */
    private function delete(string $eventId): void
    {
        $this->dbal()->delete(WebhookEvent::TABLE, ['id' => Uuid::fromString($eventId)], ['id' => 'uuid']);
    }

    private function exists(string $eventId): bool
    {
        return false !== $this->dbal()->fetchOne('SELECT 1 FROM webhook_event WHERE id = ?', [Uuid::fromString($eventId)], ['uuid']);
    }

    /** The log file written since the start of the test. */
    private function log(): string
    {
        clearstatcache();

        return is_file($this->logFile) ? (string) file_get_contents($this->logFile, false, null, $this->logOffset) : '';
    }

    /** The marker of the note text is nowhere: not in an exception, a stamp of the transport or the log file. */
    private function assertNoMarker(): void
    {
        foreach ($this->drain->failures as $failure) {
            for ($throwable = $failure['throwable']; null !== $throwable; $throwable = $throwable->getPrevious()) {
                self::assertStringNotContainsString(self::MARKER, $throwable->getMessage());
            }
        }
        foreach ($this->drain->transport()->getSent() as $envelope) {
            self::assertStringNotContainsString(self::MARKER, serialize($envelope->getMessage()));
            foreach ($envelope->all(ErrorDetailsStamp::class) as $stamp) {
                self::assertInstanceOf(ErrorDetailsStamp::class, $stamp);
                self::assertStringNotContainsString(self::MARKER, $stamp->getExceptionMessage());
                self::assertStringNotContainsString(self::MARKER, (string) $stamp->getFlattenException()?->getAsString());
            }
        }
        clearstatcache();
        $log = is_file($this->logFile) ? (string) file_get_contents($this->logFile, false, null, $this->logOffset) : '';
        self::assertStringNotContainsString(self::MARKER, $log);
    }

    private function catchUp(): ProcessStartCatchUp
    {
        $catchUp = self::getContainer()->get(ProcessStartCatchUp::class);
        self::assertInstanceOf(ProcessStartCatchUp::class, $catchUp);

        return $catchUp;
    }

    private function clock(): MockClock
    {
        $clock = self::getContainer()->get('clock');
        self::assertInstanceOf(MockClock::class, $clock);

        return $clock;
    }

    private function bus(): MessageBusInterface
    {
        $bus = self::getContainer()->get('messenger.default_bus');
        self::assertInstanceOf(MessageBusInterface::class, $bus);

        return $bus;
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
        $kernel = static::bootKernel(['environment' => TestKernel::ENV_CLASSIFIER]);
        TestDatabase::migrate($kernel);
        $connection = TestDatabase::connection($kernel);
        TestDatabase::removeEndpoints($connection, self::PREFIX);
        $connection->executeStatement('DELETE FROM dmstr_api_configuration WHERE name LIKE ?', [self::PREFIX.'%']);
        static::ensureKernelShutdown();
    }
}

// - revised 2026-12-08 (the last failure leaves an event with a live claim to that attempt)
// - revised 2026-12-08 (an event deleted before, during and in the last failed attempt of its classification)
