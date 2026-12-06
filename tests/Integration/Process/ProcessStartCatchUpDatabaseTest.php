<?php

// file generated with AI assistance: Claude Code - 2026-12-06 00:10:58 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\Tests\Integration\Process;

use Dmstr\ApiConfiguration\Entity\ApiConfiguration;
use Dmstr\Webhook\Entity\WebhookEvent;
use Dmstr\Webhook\Intake\WebhookIntake;
use Dmstr\Webhook\Process\ProcessEngineCall;
use Dmstr\Webhook\Process\ProcessEngineFailure;
use Dmstr\Webhook\Process\Start\ProcessStartCatchUp;
use Dmstr\Webhook\Process\Start\ProcessStarter;
use Dmstr\Webhook\Process\Start\ProcessStartFailure;
use Dmstr\Webhook\Process\Start\ProcessStartVariables;
use Dmstr\Webhook\Tests\Kernel\TestDatabase;
use Dmstr\Webhook\Tests\Kernel\TestKernel;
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
use Symfony\Component\Uid\Uuid;

/**
 * The catch-up of routed events without process instance
 * ({@see ProcessStartCatchUp}, command `webhook:process:catch-up`) against
 * the database (group `database`, CI only, on PostgreSQL and MySQL), in the
 * kernel with the host's fake engine ({@see TestKernel::ENV_FAKE_ENGINE}):
 * the window between minimum age and age limit (default and configured,
 * {@see TestKernel::ENV_CATCH_UP}), the lease, the statuses that are never
 * selected, the first dispatch and the catch-up in both orders, the
 * instance of a handler that died after the engine started it, the failure
 * handling per category, the minimal host without engine, and the command
 * (dry run, limit, counts, exit codes, no engine text, payload or secret in
 * output, reason or log).
 *
 * Time: the `clock` of the test kernel is frozen ({@see TestKernel::FROZEN_NOW});
 * the age of an event is set through `received_at` relative to it
 * ({@see self::event()}, {@see self::setAge()}). An event the intake stores
 * now carries the real time, later than the frozen one, so it is younger
 * than any minimum age until a test sets its age.
 *
 * Endpoints carry the slug prefix {@see self::PREFIX} and are removed by SQL
 * with their routes and events ({@see TestDatabase::removeEndpoints()}); the
 * connections carry the name prefix {@see self::PREFIX} and are deleted
 * after them.
 */
#[Group('database')]
final class ProcessStartCatchUpDatabaseTest extends KernelTestCase
{
    private const string PREFIX = 'test-process-catch-up-';
    private const string KEY = 'answer-mention';
    private const string AGENT = '/api/agents/reviewer';
    private const string MARKER = 'catch-up-text-marker-Vh4Rn8';
    private const string PLAIN_SECRET = 'catch-up-secret-0123456789abcdefghijklmno';
    private const array FLOWABLE = ['type' => 'flowable', 'endpoint_type' => 'rest', 'base_url' => 'https://flowable.example.com', 'auth_type' => 'basic'];

    private Application $application;
    private string $logFile;
    private int $logOffset;

    protected function setUp(): void
    {
        self::cleanUp();
        $this->boot(TestKernel::ENV_FAKE_ENGINE);
    }

    protected function tearDown(): void
    {
        self::cleanUp();
        parent::tearDown();
    }

    public function testARoutedEventWithoutInstanceInTheWindowIsStartedExactlyOnce(): void
    {
        $connection = $this->connection('once');
        $endpointId = $this->endpoint('once', $connection);
        $routeId = $this->route('once');
        $eventId = $this->event($endpointId, $routeId, 600);

        $first = $this->catchUp()->run();

        self::assertSame(1, $first->selected);
        self::assertSame(1, $first->started);
        self::assertSame([$eventId => 'started'], $first->results);
        self::assertSame([], $first->failed);
        self::assertSame([], $first->retrying);
        self::assertFalse($first->hasFailures());
        $engine = $this->engine();
        self::assertCount(1, $engine->starts);
        $start = $engine->starts[0];
        $row = $this->row($eventId);
        self::assertSame(WebhookEvent::STATUS_STARTED, $row['status']);
        self::assertSame($start['instanceId'], $row['process_instance_id']);
        self::assertSame($row['dedupe_key'], $start['businessKey']);
        self::assertSame(self::KEY, $start['key']);
        self::assertSame($connection->getId()->toRfc4122(), $start['connection']);
        self::assertSame($eventId, $start['variables'][ProcessStartVariables::EVENT_ID]);
        self::assertSame($endpointId, $start['variables'][ProcessStartVariables::ENDPOINT_ID]);
        // Directly through the starter, not through the transport.
        self::assertSame([], $this->drain()->sentEventIds());

        $second = $this->catchUp()->run();

        self::assertSame(0, $second->selected);
        self::assertSame([], $second->results);
        self::assertSame(1, $engine->calls(ProcessEngineCall::Start));
        self::assertSame(1, $engine->calls(ProcessEngineCall::FindInstances));
    }

    public function testTheDefaultWindowIsBoundedByTheMinimumAgeAndTheAgeLimit(): void
    {
        $endpointId = $this->endpoint('window', $this->connection('window'));
        $routeId = $this->route('window');
        $catchUp = $this->catchUp();
        self::assertSame(ProcessStartCatchUp::DEFAULT_MIN_AGE, $catchUp->minAgeSeconds);
        self::assertSame(ProcessStartCatchUp::DEFAULT_MAX_AGE, $catchUp->maxAgeSeconds);

        $ages = [-60, 0, 299, 300, 86400, 86401];
        $events = [];
        foreach ($ages as $age) {
            $events[$age] = $this->event($endpointId, $routeId, $age);
        }

        // Oldest first; both bounds are inclusive.
        self::assertSame([$events[86400], $events[300]], self::ids($catchUp->candidates()));

        $result = $catchUp->run();

        self::assertSame(2, $result->selected);
        self::assertSame(2, $result->started);
        self::assertSame([$events[86400] => 'started', $events[300] => 'started'], $result->results);
        foreach ([-60, 0, 299, 86401] as $age) {
            $row = $this->row($events[$age]);
            self::assertSame(WebhookEvent::STATUS_ROUTED, $row['status'], 'age '.$age);
            self::assertNull($row['process_instance_id'], 'age '.$age);
            self::assertNull($row['start_claimed_at'], 'age '.$age);
        }
        self::assertSame(2, $this->engine()->calls(ProcessEngineCall::Start));
    }

    public function testTheConfiguredWindowIsUsed(): void
    {
        $this->boot(TestKernel::ENV_CATCH_UP);
        $endpointId = $this->endpoint('configured', $this->connection('configured'));
        $routeId = $this->route('configured');
        $catchUp = $this->catchUp();
        self::assertSame(TestKernel::CATCH_UP_MIN_AGE, $catchUp->minAgeSeconds);
        self::assertSame(TestKernel::CATCH_UP_MAX_AGE, $catchUp->maxAgeSeconds);
        // 120 is too young for the default minimum age (300), 3601 within
        // the default age limit (86400): only the configuration decides.
        $events = [];
        foreach ([59, 60, 120, 3600, 3601] as $age) {
            $events[$age] = $this->event($endpointId, $routeId, $age);
        }

        self::assertSame([$events[3600], $events[120], $events[60]], self::ids($catchUp->candidates()));
        $result = $catchUp->run();
        self::assertSame(3, $result->started);
        self::assertSame(WebhookEvent::STATUS_ROUTED, $this->row($events[59])['status']);
        self::assertSame(WebhookEvent::STATUS_ROUTED, $this->row($events[3601])['status']);
    }

    public function testAnUnexpiredClaimIsLeftAndAnExpiredOneIsStartedOnce(): void
    {
        $endpointId = $this->endpoint('lease', $this->connection('lease'));
        $routeId = $this->route('lease');
        $lease = ProcessStarter::LEASE_SECONDS;
        // A running attempt; an attempt that died; one whose claim expires in a second.
        $running = $this->event($endpointId, $routeId, 900, claimAge: 100);
        $died = $this->event($endpointId, $routeId, 800, claimAge: $lease + 1);
        $expiring = $this->event($endpointId, $routeId, 700, claimAge: $lease);

        self::assertSame([$died], self::ids($this->catchUp()->candidates()));
        $first = $this->catchUp()->run();

        self::assertSame([$died => 'started'], $first->results);
        self::assertSame(WebhookEvent::STATUS_STARTED, $this->row($died)['status']);
        self::assertSame(WebhookEvent::STATUS_ROUTED, $this->row($running)['status']);
        self::assertNotNull($this->row($running)['start_claimed_at']);
        self::assertSame(WebhookEvent::STATUS_ROUTED, $this->row($expiring)['status']);
        self::assertSame(0, $this->catchUp()->run()->selected);
        self::assertSame(1, $this->engine()->calls(ProcessEngineCall::Start));

        $this->clock()->sleep(1);

        self::assertSame([$expiring => 'started'], $this->catchUp()->run()->results);
        self::assertSame(WebhookEvent::STATUS_ROUTED, $this->row($running)['status']);
        self::assertSame(2, $this->engine()->calls(ProcessEngineCall::Start));
        self::assertCount(2, $this->engine()->starts);
    }

    public function testTheCatchUpFirstLeavesTheMessageNothingToDo(): void
    {
        $this->endpoint('catch-up-first', $this->connection('catch-up-first'));
        $this->route('catch-up-first');
        $eventId = $this->receive('catch-up-first', 'note-merge-request-mention');
        $drain = $this->drain();
        self::assertSame([$eventId], $drain->sentEventIds());
        // Fresh events belong to the first dispatch.
        self::assertSame([], $this->catchUp()->candidates());
        $this->setAge($eventId, 600);

        self::assertSame([$eventId => 'started'], $this->catchUp()->run()->results);
        self::assertSame(1, $drain->run());

        self::assertSame([], $drain->failures);
        $engine = $this->engine();
        self::assertSame(1, $engine->calls(ProcessEngineCall::Start));
        self::assertCount(1, $engine->instances());
        $row = $this->row($eventId);
        self::assertSame(WebhookEvent::STATUS_STARTED, $row['status']);
        self::assertSame($engine->starts[0]['instanceId'], $row['process_instance_id']);
        self::assertStringContainsString(ProcessStarter::NOTHING_TO_DO_MESSAGE, $this->log());
    }

    public function testTheMessageFirstLeavesTheCatchUpNothingToSelect(): void
    {
        $this->endpoint('message-first', $this->connection('message-first'));
        $this->route('message-first');
        $eventId = $this->receive('message-first', 'note-merge-request-mention');
        $this->setAge($eventId, 600);

        self::assertSame(1, $this->drain()->run());
        self::assertSame(WebhookEvent::STATUS_STARTED, $this->row($eventId)['status']);

        self::assertSame([], $this->catchUp()->candidates());
        self::assertSame(0, $this->catchUp()->run()->selected);
        self::assertSame(1, $this->engine()->calls(ProcessEngineCall::Start));
        self::assertSame(1, $this->engine()->calls(ProcessEngineCall::FindInstances));
        self::assertCount(1, $this->engine()->instances());
    }

    public function testTheInstanceOfAHandlerThatDiedAfterTheEngineStartIsRecorded(): void
    {
        $connection = $this->connection('died');
        $endpointId = $this->endpoint('died', $connection);
        $routeId = $this->route('died');
        $eventId = $this->event($endpointId, $routeId, 900, claimAge: ProcessStarter::LEASE_SECONDS + 1);
        // The engine started the instance; the handler died before it wrote the id.
        $engine = $this->engine();
        $instanceId = $engine->start($connection, self::KEY, $this->row($eventId)['dedupe_key'], [
            ProcessStartVariables::EVENT_ID => $eventId,
            ProcessStartVariables::ENDPOINT_ID => $endpointId,
        ]);

        $result = $this->catchUp()->run();

        self::assertSame([$eventId => 'found_existing'], $result->results);
        self::assertSame(1, $result->foundExisting);
        self::assertSame(0, $result->started);
        self::assertSame(1, $engine->calls(ProcessEngineCall::Start), 'found, not started again');
        $row = $this->row($eventId);
        self::assertSame(WebhookEvent::STATUS_STARTED, $row['status']);
        self::assertSame($instanceId, $row['process_instance_id']);
    }

    public function testOnlyRoutedEventsWithoutInstanceAreSelected(): void
    {
        $connection = $this->connection('statuses');
        $endpointId = $this->endpoint('statuses', $connection);
        $routeId = $this->route('statuses');
        $handlerEndpointId = $this->plainEndpoint('handler', 'handler');

        $others = [
            'handled at a handler endpoint' => $this->event($handlerEndpointId, null, 600, WebhookEvent::STATUS_HANDLED),
            'received at a handler endpoint' => $this->event($handlerEndpointId, null, 600, WebhookEvent::STATUS_RECEIVED),
            'received' => $this->event($endpointId, null, 600, WebhookEvent::STATUS_RECEIVED),
            'ignored' => $this->event($endpointId, null, 600, WebhookEvent::STATUS_IGNORED),
            'started' => $this->event($endpointId, $routeId, 600, WebhookEvent::STATUS_STARTED, instanceId: 'instance-started'),
            'failed' => $this->event($endpointId, $routeId, 600, WebhookEvent::STATUS_FAILED),
            'routed with an instance' => $this->event($endpointId, $routeId, 600, instanceId: 'instance-routed'),
        ];
        $routed = $this->event($endpointId, $routeId, 600);

        self::assertSame([$routed], self::ids($this->catchUp()->candidates()));
        self::assertSame([$routed => 'started'], $this->catchUp()->run()->results);

        foreach ($others as $name => $eventId) {
            self::assertNull($this->row($eventId)['start_claimed_at'], $name);
        }
        self::assertSame(WebhookEvent::STATUS_HANDLED, $this->row($others['handled at a handler endpoint'])['status']);
        self::assertSame(WebhookEvent::STATUS_IGNORED, $this->row($others['ignored'])['status']);
        self::assertSame('instance-started', $this->row($others['started'])['process_instance_id']);
        self::assertSame('instance-routed', $this->row($others['routed with an instance'])['process_instance_id']);
        self::assertSame(1, $this->engine()->calls(ProcessEngineCall::Start));
        self::assertSame(1, $this->engine()->calls(ProcessEngineCall::FindInstances));
    }

    public function testAnUnrecoverableFailureFailsTheEventAtOnce(): void
    {
        $endpointId = $this->endpoint('unrecoverable', $this->connection('unrecoverable'));
        $routeId = $this->route('unrecoverable');
        $eventId = $this->event($endpointId, $routeId, 600);
        $this->engine()->failOn(ProcessEngineCall::Start, ProcessEngineFailure::DefinitionNotDeployed);

        $result = $this->catchUp()->run();

        self::assertSame(['definition_not_deployed' => 1], $result->failed);
        self::assertSame([], $result->retrying);
        self::assertSame([$eventId => 'failed: definition_not_deployed'], $result->results);
        self::assertTrue($result->hasFailures());
        $row = $this->row($eventId);
        self::assertSame(WebhookEvent::STATUS_FAILED, $row['status']);
        self::assertSame(ProcessEngineFailure::DefinitionNotDeployed->value, $row['reason']);
        self::assertNull($row['process_instance_id']);
        self::assertStringContainsString('Webhook process start catch-up gave up', $this->log());

        self::assertSame(0, $this->catchUp()->run()->selected);
        self::assertSame(1, $this->engine()->calls(ProcessEngineCall::Start));
    }

    public function testARetryableFailureLeavesTheEventRoutedForTheNextRun(): void
    {
        $endpointId = $this->endpoint('retryable', $this->connection('retryable'));
        $routeId = $this->route('retryable');
        $eventId = $this->event($endpointId, $routeId, 600);
        $this->engine()->failOn(ProcessEngineCall::Start, ProcessEngineFailure::EngineUnreachable, 1);

        $first = $this->catchUp()->run();

        self::assertSame([], $first->failed);
        self::assertSame(['engine_unreachable' => 1], $first->retrying);
        self::assertSame([$eventId => 'retrying: engine_unreachable'], $first->results);
        self::assertFalse($first->hasFailures());
        $row = $this->row($eventId);
        self::assertSame(WebhookEvent::STATUS_ROUTED, $row['status']);
        self::assertNull($row['reason']);
        self::assertNull($row['start_claimed_at'], 'the starter released its claim');

        // The engine is back: the next run starts it, without waiting for a lease.
        $second = $this->catchUp()->run();

        self::assertSame([$eventId => 'started'], $second->results);
        self::assertSame(WebhookEvent::STATUS_STARTED, $this->row($eventId)['status']);
        self::assertSame(2, $this->engine()->calls(ProcessEngineCall::Start));
        self::assertCount(1, $this->engine()->starts);
    }

    public function testOneFailingEventDoesNotStopTheOthersAndNothingLeaks(): void
    {
        $inactiveId = $this->endpoint('inactive', $this->connection('inactive', active: false));
        $inactiveRoute = $this->route('inactive');
        $crashId = $this->endpoint('crash', $this->connection('crash'));
        $crashRoute = $this->route('crash');
        $fineId = $this->endpoint('fine', $this->connection('fine'));
        $fineRoute = $this->route('fine');
        $payload = '{"note":"'.self::MARKER.'"}';
        $inactive = $this->event($inactiveId, $inactiveRoute, 900, payload: $payload);
        $crash = $this->event($crashId, $crashRoute, 800, payload: $payload);
        $fine = $this->event($fineId, $fineRoute, 700, payload: $payload);
        // The first start call (the inactive connection fails before it)
        // creates the instance and dies with a text of its own.
        $this->engine()->crashAfterNextStart(new \RuntimeException(self::MARKER.' '.GitlabFixtures::TOKEN));

        $run = $this->execute('webhook:process:catch-up', []);

        self::assertSame(Command::FAILURE, $run->getStatusCode(), $run->getDisplay());
        $display = self::flat($run->getDisplay());
        self::assertStringContainsString($inactive.' failed: connection_inactive', $display);
        self::assertStringContainsString($crash.' retrying: start_failed', $display);
        self::assertStringContainsString($fine.' started', $display);
        self::assertStringContainsString('3 event(s): 1 started, 0 found existing, 0 nothing to do, 0 claim lost, 0 not recorded, 1 failed, 1 left for the next run.', $display);
        self::assertSame(WebhookEvent::STATUS_FAILED, $this->row($inactive)['status']);
        self::assertSame(ProcessEngineFailure::ConnectionInactive->value, $this->row($inactive)['reason']);
        self::assertSame(WebhookEvent::STATUS_ROUTED, $this->row($crash)['status']);
        self::assertNull($this->row($crash)['reason']);
        self::assertSame(WebhookEvent::STATUS_STARTED, $this->row($fine)['status']);

        // The crashed one is found by the next run, not started again.
        $again = $this->execute('webhook:process:catch-up', []);

        self::assertSame(Command::SUCCESS, $again->getStatusCode(), $again->getDisplay());
        $display .= ' '.self::flat($again->getDisplay());
        self::assertStringContainsString($crash.' found_existing', $display);
        self::assertStringContainsString('1 event(s): 0 started, 1 found existing, 0 nothing to do, 0 claim lost, 0 not recorded, 0 failed, 0 left for the next run.', $display);
        self::assertSame(WebhookEvent::STATUS_STARTED, $this->row($crash)['status']);
        self::assertSame(2, $this->engine()->calls(ProcessEngineCall::Start));
        self::assertCount(2, $this->engine()->instances());

        // No engine text, payload or secret in the output, a reason or the log.
        $reasons = implode(' ', array_map(fn (string $id): string => (string) $this->row($id)['reason'], [$inactive, $crash, $fine]));
        foreach ([self::MARKER, GitlabFixtures::TOKEN] as $secret) {
            self::assertStringNotContainsString($secret, $display);
            self::assertStringNotContainsString($secret, $reasons);
            self::assertStringNotContainsString($secret, $this->log());
        }
        self::assertStringContainsString('start_failed', $this->log());
    }

    public function testWithoutEngineARoutedEventFailsWithEnginePortMissing(): void
    {
        $this->boot(TestKernel::ENV_MINIMAL);
        $endpointId = $this->plainEndpoint('minimal', 'process');
        $routeId = $this->route('minimal');
        $eventId = $this->event($endpointId, $routeId, 600);

        $result = $this->catchUp()->run();

        self::assertSame([ProcessEngineFailure::EnginePortMissing->value => 1], $result->failed);
        self::assertSame([$eventId => 'failed: engine_port_missing'], $result->results);
        $row = $this->row($eventId);
        self::assertSame(WebhookEvent::STATUS_FAILED, $row['status']);
        self::assertSame(ProcessEngineFailure::EnginePortMissing->value, $row['reason']);
        self::assertNull($row['process_instance_id']);
    }

    public function testTheDryRunListsAndChangesNothing(): void
    {
        $endpointId = $this->endpoint('dry-run', $this->connection('dry-run'));
        $routeId = $this->route('dry-run');
        $older = $this->event($endpointId, $routeId, 900);
        $newer = $this->event($endpointId, $routeId, 600);
        $young = $this->event($endpointId, $routeId, 10);

        $run = $this->execute('webhook:process:catch-up', ['--dry-run' => true]);

        self::assertSame(Command::SUCCESS, $run->getStatusCode(), $run->getDisplay());
        $display = self::flat($run->getDisplay());
        self::assertStringContainsString('Routed events without process instance, received 300 to 86400 seconds ago (dry run):', $display);
        self::assertMatchesRegularExpression('/'.preg_quote($older, '/').'.*'.preg_quote($newer, '/').'/', $display);
        self::assertStringNotContainsString($young, $display);
        self::assertStringContainsString('Dry run: 2 event(s) would be started; nothing was claimed or started.', $display);
        self::assertSame(0, $this->engine()->calls());
        foreach ([$older, $newer, $young] as $eventId) {
            $row = $this->row($eventId);
            self::assertSame(WebhookEvent::STATUS_ROUTED, $row['status']);
            self::assertNull($row['start_claimed_at']);
        }

        // The dry run with a limit lists the oldest.
        $limited = $this->execute('webhook:process:catch-up', ['--dry-run' => true, '--limit' => '1']);
        self::assertSame(Command::SUCCESS, $limited->getStatusCode());
        $display = self::flat($limited->getDisplay());
        self::assertStringContainsString($older, $display);
        self::assertStringNotContainsString($newer, $display);
        self::assertSame(0, $this->engine()->calls());
    }

    public function testTheCommandRespectsTheLimitAndReportsTheCounts(): void
    {
        $endpointId = $this->endpoint('limit', $this->connection('limit'));
        $routeId = $this->route('limit');
        $first = $this->event($endpointId, $routeId, 900);
        $second = $this->event($endpointId, $routeId, 800);
        $third = $this->event($endpointId, $routeId, 700);

        $run = $this->execute('webhook:process:catch-up', ['--limit' => '2']);

        self::assertSame(Command::SUCCESS, $run->getStatusCode(), $run->getDisplay());
        $display = self::flat($run->getDisplay());
        self::assertStringContainsString('Routed events without process instance, received 300 to 86400 seconds ago:', $display);
        self::assertStringContainsString($first.' started', $display);
        self::assertStringContainsString($second.' started', $display);
        self::assertStringNotContainsString($third, $display);
        self::assertStringContainsString('2 event(s): 2 started, 0 found existing, 0 nothing to do, 0 claim lost, 0 not recorded, 0 failed, 0 left for the next run.', $display);
        self::assertSame(WebhookEvent::STATUS_ROUTED, $this->row($third)['status']);
        self::assertSame(2, $this->engine()->calls(ProcessEngineCall::Start));

        $rest = $this->execute('webhook:process:catch-up', []);
        self::assertSame(Command::SUCCESS, $rest->getStatusCode(), $rest->getDisplay());
        self::assertStringContainsString('1 event(s): 1 started,', self::flat($rest->getDisplay()));

        $nothing = $this->execute('webhook:process:catch-up', []);
        self::assertSame(Command::SUCCESS, $nothing->getStatusCode(), $nothing->getDisplay());
        self::assertStringContainsString('No routed event without process instance to catch up.', self::flat($nothing->getDisplay()));
        self::assertSame(3, $this->engine()->calls(ProcessEngineCall::Start));

        foreach (['0', '-1', 'abc', '1.5'] as $invalid) {
            $wrong = $this->execute('webhook:process:catch-up', ['--limit' => $invalid]);
            self::assertSame(Command::FAILURE, $wrong->getStatusCode(), $invalid);
            self::assertStringContainsString('--limit must be a positive integer.', self::flat($wrong->getDisplay()), $invalid);
        }
        self::assertSame(3, $this->engine()->calls(ProcessEngineCall::Start));
    }

    public function testARetryableFailureExitsZeroWithAWarning(): void
    {
        $endpointId = $this->endpoint('warning', $this->connection('warning'));
        $routeId = $this->route('warning');
        $eventId = $this->event($endpointId, $routeId, 600);
        $this->engine()->failOn(ProcessEngineCall::Start, ProcessEngineFailure::EngineError);

        $run = $this->execute('webhook:process:catch-up', []);

        self::assertSame(Command::SUCCESS, $run->getStatusCode(), $run->getDisplay());
        $display = self::flat($run->getDisplay());
        self::assertStringContainsString('[WARNING]', $display);
        self::assertStringContainsString($eventId.' retrying: engine_error', $display);
        self::assertStringContainsString('1 event(s): 0 started, 0 found existing, 0 nothing to do, 0 claim lost, 0 not recorded, 0 failed, 1 left for the next run.', $display);
        self::assertSame(WebhookEvent::STATUS_ROUTED, $this->row($eventId)['status']);
    }

    /**
     * Boots the kernel of $environment for the rest of the test; the log
     * offset starts at the current end of its log file.
     */
    private function boot(string $environment): void
    {
        static::ensureKernelShutdown();
        $kernel = self::bootKernel(['environment' => $environment]);
        self::assertInstanceOf(TestKernel::class, $kernel);
        TestDatabase::migrate($kernel);
        $this->application = new Application($kernel);
        $this->logFile = $kernel->logFile();
        clearstatcache();
        $this->logOffset = is_file($this->logFile) ? (int) filesize($this->logFile) : 0;
    }

    private function catchUp(): ProcessStartCatchUp
    {
        $catchUp = self::getContainer()->get(ProcessStartCatchUp::class);
        self::assertInstanceOf(ProcessStartCatchUp::class, $catchUp);

        return $catchUp;
    }

    private function engine(): FakeProcessEngine
    {
        $engine = self::getContainer()->get(FakeProcessEngine::class);
        self::assertInstanceOf(FakeProcessEngine::class, $engine);

        return $engine;
    }

    private function drain(): TransportDrain
    {
        return new TransportDrain(self::getContainer());
    }

    private function clock(): MockClock
    {
        $clock = self::getContainer()->get('clock');
        self::assertInstanceOf(MockClock::class, $clock);

        return $clock;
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
        $entityManager = self::getContainer()->get('doctrine.orm.entity_manager');
        self::assertInstanceOf(EntityManagerInterface::class, $entityManager);
        $entityManager->persist($connection);
        $entityManager->flush();

        return $connection;
    }

    /**
     * A GitLab endpoint in mode `process` as in the fixture matrix (the bot
     * as own identity, the author of the fixtures on the allowlist), created
     * with the console; its id (RFC 4122).
     */
    private function endpoint(string $name, ApiConfiguration $connection): string
    {
        $create = $this->execute('webhook:endpoint:create', [
            'slug' => self::PREFIX.$name,
            '--source-type' => 'gitlab',
            '--mode' => 'process',
            '--secret' => GitlabFixtures::TOKEN,
            '--actor-id' => GitlabFixtures::BOT_ID,
            '--actor-handle' => GitlabFixtures::BOT_HANDLE,
            '--allowed-actor-ids' => GitlabFixtures::ANN_ID,
            '--flowable-connection' => $connection->getId()->toRfc4122(),
        ]);
        self::assertSame(Command::SUCCESS, $create->getStatusCode(), $create->getDisplay());

        return TestDatabase::endpointId($this->dbal(), self::PREFIX.$name);
    }

    /** A `passthrough` endpoint without connection in $mode, created with the console; its id (RFC 4122). */
    private function plainEndpoint(string $name, string $mode): string
    {
        $create = $this->execute('webhook:endpoint:create', ['slug' => self::PREFIX.$name, '--mode' => $mode, '--secret' => self::PLAIN_SECRET]);
        self::assertSame(Command::SUCCESS, $create->getStatusCode(), $create->getDisplay());

        return TestDatabase::endpointId($this->dbal(), self::PREFIX.$name);
    }

    /** The one catch-all route of the endpoint, created with the console; its id (RFC 4122). */
    private function route(string $endpoint): string
    {
        $create = $this->execute('webhook:route:create', [
            'name' => 'all',
            '--endpoint' => self::PREFIX.$endpoint,
            '--process-definition-key' => self::KEY,
            '--agent' => self::AGENT,
        ]);
        self::assertSame(Command::SUCCESS, $create->getStatusCode(), $create->getDisplay());

        $id = $this->dbal()->fetchOne(
            'SELECT r.id FROM webhook_route r JOIN webhook_endpoint e ON e.id = r.endpoint_id WHERE e.slug = ?',
            [self::PREFIX.$endpoint],
        );
        self::assertNotFalse($id);

        return TestDatabase::uuid($this->dbal(), $id);
    }

    /**
     * An event of the endpoint, inserted through DBAL, received $age seconds
     * before the frozen clock (negative: after it), in $status with the
     * route; with $claimAge a claim that many seconds old, with $instanceId
     * a process instance. Its id (RFC 4122).
     */
    private function event(string $endpointId, ?string $routeId, int $age, string $status = WebhookEvent::STATUS_ROUTED, ?int $claimAge = null, ?string $instanceId = null, string $payload = '{}'): string
    {
        $id = TestDatabase::insertEvent($this->dbal(), $endpointId, 'catch-up-'.bin2hex(random_bytes(6)), $payload);
        $now = $this->clock()->now();
        $this->dbal()->update(WebhookEvent::TABLE, [
            'status' => $status,
            'route' => $routeId,
            'process_instance_id' => $instanceId,
            'start_claimed_at' => null === $claimAge ? null : $now->setTimezone(new \DateTimeZone('UTC'))->modify(\sprintf('-%d seconds', $claimAge)),
        ], ['id' => Uuid::fromString($id)], [
            'id' => 'uuid',
            'start_claimed_at' => Types::DATETIMETZ_IMMUTABLE,
        ]);
        $this->setAge($id, $age);

        return $id;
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

    /** Delivers a GitLab fixture through the kernel's intake; its one routed event (RFC 4122). */
    private function receive(string $endpoint, string $fixture): string
    {
        $request = Request::create('/webhook/'.self::PREFIX.$endpoint, 'POST', server: ['REMOTE_ADDR' => '127.0.0.1'], content: GitlabFixtures::body($fixture));
        foreach (GitlabFixtures::headers($fixture) as $name => $value) {
            $request->headers->set($name, $value);
        }
        $intake = self::getContainer()->get(WebhookIntake::class);
        self::assertInstanceOf(WebhookIntake::class, $intake);
        $outcome = $intake->receive($request, self::PREFIX.$endpoint);

        self::assertSame(202, $outcome->statusCode());
        self::assertCount(1, $outcome->events);
        $eventId = $outcome->events[0]->eventId;
        self::assertNotNull($eventId);
        self::assertSame(WebhookEvent::STATUS_ROUTED, $this->row($eventId->toRfc4122())['status']);

        return $eventId->toRfc4122();
    }

    /**
     * The start columns of an event.
     *
     * @return array{status: string, reason: ?string, dedupe_key: string, process_instance_id: ?string, start_claimed_at: mixed}
     */
    private function row(string $eventId): array
    {
        $row = $this->dbal()->fetchAssociative(
            'SELECT status, reason, dedupe_key, process_instance_id, start_claimed_at FROM webhook_event WHERE id = ?',
            [Uuid::fromString($eventId)],
            ['uuid'],
        );
        self::assertIsArray($row, 'No event '.$eventId);

        /** @var array{status: string, reason: ?string, dedupe_key: string, process_instance_id: ?string, start_claimed_at: mixed} $row */
        return $row;
    }

    /**
     * @param list<Uuid> $ids
     *
     * @return list<string>
     */
    private static function ids(array $ids): array
    {
        return array_map(static fn (Uuid $id): string => $id->toRfc4122(), $ids);
    }

    /** What this test wrote to the log file of the kernel. */
    private function log(): string
    {
        clearstatcache();

        return is_file($this->logFile) ? (string) file_get_contents($this->logFile, false, null, $this->logOffset) : '';
    }

    /**
     * The output as one line: the line prefix `!` of note blocks dropped,
     * every run of white space (line breaks, padding, table spacing) one
     * space.
     */
    private static function flat(string $display): string
    {
        return trim((string) preg_replace('/\s+/', ' ', (string) preg_replace('/^\s*!\s?/m', '', $display)));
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
