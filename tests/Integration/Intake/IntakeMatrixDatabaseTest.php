<?php

// file generated with AI assistance: Claude Code - 2026-12-03 20:20:45 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\Tests\Integration\Intake;

use Dmstr\Webhook\Entity\WebhookEvent;
use Dmstr\Webhook\Intake\DeliveryHandOff;
use Dmstr\Webhook\Intake\EventStatusTransition;
use Dmstr\Webhook\Intake\EventStore;
use Dmstr\Webhook\Model\EndpointMode;
use Dmstr\Webhook\Model\IgnoreReason;
use Dmstr\Webhook\Tests\Kernel\ContextTestAdapter;
use Dmstr\Webhook\Tests\Kernel\TestDatabase;
use Dmstr\Webhook\Tests\Support\IntakeCase;
use Dmstr\Webhook\Tests\Support\IntakeExpectation;
use Dmstr\Webhook\Tests\Support\IntakeMatrix;
use Dmstr\Webhook\Tests\Support\RecordingDeliveryHandler;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Uid\Uuid;

/**
 * The endpoint modes in the intake against the database (CI only, on
 * PostgreSQL and MySQL): every row of {@see IntakeMatrix} in both modes,
 * the rate limit per actor, the terminal status set by a delivery handler
 * and by {@see EventStatusTransition} (conditional UPDATE with the id bound
 * as `uuid`), a transition from `routed` through
 * {@see EventStore::transition()}, a throwing handler, and `webhook:deliver`
 * for a `process` endpoint. The same without database: {@see \Dmstr\Webhook\Tests\Unit\Intake\IntakeMatrixUnitTest}
 * and {@see \Dmstr\Webhook\Tests\Unit\Intake\IntakeModesUnitTest}.
 */
#[Group('database')]
final class IntakeMatrixDatabaseTest extends IntakeMatrixDatabaseTestCase
{
    /**
     * @return iterable<string, array{IntakeCase}>
     */
    public static function rows(): iterable
    {
        yield from IntakeMatrix::rows();
    }

    #[DataProvider('rows')]
    public function testModeProcess(IntakeCase $case): void
    {
        $this->check($case, EndpointMode::Process);
    }

    #[DataProvider('rows')]
    public function testModeHandler(IntakeCase $case): void
    {
        $this->check($case, EndpointMode::Handler);
    }

    public function testRateLimitPerActorCountsOnlyNewPassedEvents(): void
    {
        [$slug] = $this->endpointFor($this->processCase(['actorRateLimit' => 2, 'rateLimit' => 100, 'routes' => [['name' => 'notes', 'eventType' => 'note']]]), EndpointMode::Process);
        $first = IntakeMatrix::note(type: 'push');

        foreach ([
            $first,                                                  // no route, uses budget
            $first,                                                  // duplicate, no budget
            IntakeMatrix::note(facts: ['mentionsEndpoint' => false]), // filtered, no budget
            IntakeMatrix::note(IntakeMatrix::STRANGER),              // filtered, no budget
            IntakeMatrix::note(),                                    // routed, budget used up
            IntakeMatrix::note(),                                    // over the budget
        ] as $body) {
            self::assertSame(202, $this->deliver($slug, IntakeCase::headers(), $body)->getStatusCode());
        }

        self::assertSame([
            [WebhookEvent::STATUS_IGNORED, IgnoreReason::NoRoute->value],
            [WebhookEvent::STATUS_IGNORED, IgnoreReason::NotMentioned->value],
            [WebhookEvent::STATUS_IGNORED, IgnoreReason::ActorNotAllowed->value],
            [WebhookEvent::STATUS_ROUTED, null],
            [WebhookEvent::STATUS_IGNORED, IgnoreReason::ActorRateLimited->value],
        ], array_map(static fn (array $row): array => [$row['status'], $row['reason']], $this->eventRows($slug)));
        self::assertSame([], RecordingDeliveryHandler::$deliveries);
    }

    /**
     * @return iterable<string, array{string, string, string|null}>
     */
    public static function handlerBehaviours(): iterable
    {
        yield 'handled' => [RecordingDeliveryHandler::HANDLED, WebhookEvent::STATUS_HANDLED, RecordingDeliveryHandler::REASON];
        yield 'ignored' => [RecordingDeliveryHandler::IGNORED, WebhookEvent::STATUS_IGNORED, RecordingDeliveryHandler::REASON];
        yield 'failed' => [RecordingDeliveryHandler::FAILED, WebhookEvent::STATUS_FAILED, RecordingDeliveryHandler::REASON];
        yield 'throws' => [RecordingDeliveryHandler::THROW, WebhookEvent::STATUS_FAILED, DeliveryHandOff::FAILED_REASON_PREFIX.'RuntimeException'];
        yield 'handled, then throws' => [RecordingDeliveryHandler::HANDLED_THEN_THROW, WebhookEvent::STATUS_HANDLED, null];
    }

    #[DataProvider('handlerBehaviours')]
    public function testTheHandlerSetsTheTerminalStatus(string $behaviour, string $status, ?string $reason): void
    {
        [$slug] = $this->endpointFor($this->processCase(), EndpointMode::Handler);
        RecordingDeliveryHandler::$behaviour[$slug] = $behaviour;

        self::assertSame(202, $this->deliver($slug, IntakeCase::headers(), IntakeMatrix::note())->getStatusCode());

        $rows = $this->eventRows($slug);
        self::assertCount(1, $rows);
        self::assertSame($status, $rows[0]['status']);
        self::assertSame($reason, $rows[0]['reason']);
        self::assertCount(1, RecordingDeliveryHandler::deliveriesOf($slug));

        // A terminal status is final, also for the public service.
        $transition = $this->transition();
        $eventId = TestDatabase::uuid($this->dbal(), $rows[0]['id']);
        self::assertFalse($transition->handled($eventId));
        self::assertFalse($transition->ignored($eventId, 'again'));
        self::assertFalse($transition->failed($eventId));
        self::assertSame($rows, $this->eventRows($slug));
    }

    public function testTheTransitionServiceMovesAReceivedEventOnce(): void
    {
        [$slug] = $this->endpointFor($this->processCase(), EndpointMode::Handler);
        self::assertSame(202, $this->deliver($slug, IntakeCase::headers(), IntakeMatrix::note())->getStatusCode());
        $eventId = TestDatabase::uuid($this->dbal(), $this->eventRows($slug)[0]['id']);
        self::assertSame(WebhookEvent::STATUS_RECEIVED, $this->eventRows($slug)[0]['status']);

        $transition = $this->transition();
        self::assertTrue($transition->handled($eventId, str_repeat('ä', 300)));
        self::assertFalse($transition->failed($eventId, 'late'));

        $row = $this->eventRows($slug)[0];
        self::assertSame(WebhookEvent::STATUS_HANDLED, $row['status']);
        self::assertSame(str_repeat('ä', 255), $row['reason']);
        self::assertNull($row['route']);
    }

    public function testATransitionFromRoutedChangesOnlyARoutedEvent(): void
    {
        [$process, $routes] = $this->endpointFor($this->processCase(), EndpointMode::Process);
        [$handler] = $this->endpointFor($this->processCase(), EndpointMode::Handler);
        self::assertSame(202, $this->deliver($process, IntakeCase::headers(), IntakeMatrix::note())->getStatusCode());
        self::assertSame(202, $this->deliver($handler, IntakeCase::headers(), IntakeMatrix::note())->getStatusCode());
        $routedRows = $this->eventRows($process);
        $receivedRows = $this->eventRows($handler);
        self::assertSame(WebhookEvent::STATUS_ROUTED, $routedRows[0]['status']);
        self::assertSame(WebhookEvent::STATUS_RECEIVED, $receivedRows[0]['status']);
        $routed = Uuid::fromString(TestDatabase::uuid($this->dbal(), $routedRows[0]['id']));
        $received = Uuid::fromString(TestDatabase::uuid($this->dbal(), $receivedRows[0]['id']));

        // The public service never leaves `routed`.
        self::assertFalse($this->transition()->failed($routed, 'x'));
        self::assertSame($routedRows, $this->eventRows($process));

        $store = $this->client->getContainer()->get(EventStore::class);
        self::assertInstanceOf(EventStore::class, $store);
        // A transition from `routed` leaves a `received` event untouched.
        self::assertFalse($store->transition($received, WebhookEvent::STATUS_FAILED, 'x', from: WebhookEvent::STATUS_ROUTED));
        self::assertSame($receivedRows, $this->eventRows($handler));

        // It moves a `routed` event once; the route stays.
        self::assertTrue($store->transition($routed, WebhookEvent::STATUS_FAILED, str_repeat('ä', 300), from: WebhookEvent::STATUS_ROUTED));
        self::assertFalse($store->transition($routed, WebhookEvent::STATUS_STARTED, from: WebhookEvent::STATUS_ROUTED));

        $row = $this->eventRows($process)[0];
        self::assertSame(WebhookEvent::STATUS_FAILED, $row['status']);
        self::assertSame(str_repeat('ä', 255), $row['reason']);
        self::assertSame($routes['all'], $row['route']);
    }

    public function testWebhookDeliverHandsOverNothingForAProcessEndpoint(): void
    {
        [$process, $routes] = $this->endpointFor($this->processCase(), EndpointMode::Process);
        [$handler] = $this->endpointFor($this->processCase(), EndpointMode::Handler);
        $file = tempnam(sys_get_temp_dir(), 'webhook');
        self::assertIsString($file);
        file_put_contents($file, IntakeMatrix::note());
        $header = [ContextTestAdapter::TOKEN_HEADER.': '.IntakeCase::SECRET];

        try {
            $tester = new CommandTester(new Application($this->client->getKernel())->find('webhook:deliver'));
            self::assertSame(0, $tester->execute(['slug' => $process, 'file' => $file, '--header' => $header]));
            self::assertStringContainsString('202 {"status":"accepted"}', $tester->getDisplay());
            self::assertStringContainsString('route='.$routes['all'], $tester->getDisplay());
            self::assertStringContainsString('Endpoint mode "process": nothing is handed over to the delivery handlers.', $tester->getDisplay());

            self::assertSame(0, $tester->execute(['slug' => $handler, 'file' => $file, '--header' => $header]));
            self::assertStringContainsString('Handed over to the delivery handlers: 1 event(s).', $tester->getDisplay());
        } finally {
            unlink($file);
        }

        self::assertSame([[WebhookEvent::STATUS_ROUTED, $routes['all']]], array_map(static fn (array $row): array => [$row['status'], $row['route']], $this->eventRows($process)));
        self::assertSame([], RecordingDeliveryHandler::deliveriesOf($process));
        self::assertCount(1, RecordingDeliveryHandler::deliveriesOf($handler));
    }

    /**
     * A case of the matrix endpoint defaults, for the multi-request tests.
     *
     * @param array<string, mixed> $overrides
     */
    private function processCase(array $overrides = []): IntakeCase
    {
        return IntakeCase::context(IntakeMatrix::endpoint($overrides), '', IntakeExpectation::noEvent(), IntakeExpectation::noEvent());
    }

    private function transition(): EventStatusTransition
    {
        $transition = $this->client->getContainer()->get(EventStatusTransition::class);
        self::assertInstanceOf(EventStatusTransition::class, $transition);

        return $transition;
    }
}
