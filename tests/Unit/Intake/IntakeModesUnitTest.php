<?php

// file generated with AI assistance: Claude Code - 2026-12-03 20:20:45 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\Tests\Unit\Intake;

use Dmstr\Webhook\Command\WebhookDeliverCommand;
use Dmstr\Webhook\Entity\WebhookEndpoint;
use Dmstr\Webhook\Entity\WebhookEvent;
use Dmstr\Webhook\Intake\AcceptedDelivery;
use Dmstr\Webhook\Intake\DeliveryHandlerInterface;
use Dmstr\Webhook\Intake\DeliveryHandOff;
use Dmstr\Webhook\Intake\IntakeOutcome;
use Dmstr\Webhook\Intake\WebhookIntake;
use Dmstr\Webhook\Model\EndpointMode;
use Dmstr\Webhook\Model\IgnoreReason;
use Dmstr\Webhook\Tests\Kernel\ContextTestAdapter;
use Dmstr\Webhook\Tests\Support\IntakeCase;
use Dmstr\Webhook\Tests\Support\IntakeExpectation;
use Dmstr\Webhook\Tests\Support\IntakeHarness;
use Dmstr\Webhook\Tests\Support\IntakeMatrix;
use Dmstr\Webhook\Tests\Support\RecordingDeliveryHandler;
use Monolog\Formatter\LineFormatter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\RemoteEvent\RemoteEvent;
use Symfony\Component\Uid\Uuid;

/**
 * The endpoint modes in the intake, without kernel and database
 * ({@see IntakeHarness}), for the cases that take more than one request:
 * the rate limit per actor (counted only for new events that passed the
 * filter, before routing), duplicates, the hand-over only in the mode
 * `handler` (also through `webhook:deliver` and a hand-made
 * {@see AcceptedDelivery}), the status transitions of a delivery handler
 * and of {@see \Dmstr\Webhook\Intake\EventStatusTransition}, a throwing
 * handler, the endpoint limit next to the actor limit, and the log lines.
 */
final class IntakeModesUnitTest extends TestCase
{
    private IntakeHarness $harness;

    protected function setUp(): void
    {
        $this->harness = new IntakeHarness($this);
    }

    public function testTheTwentyFirstPassedEventWithinAnHourIsRateLimited(): void
    {
        $endpoint = $this->processEndpoint('budget', ['rateLimit' => 1000]);

        for ($i = 1; $i <= 20; ++$i) {
            $this->send('budget', IntakeMatrix::note());
            // Filtered events and duplicates in between use no budget.
            $this->send('budget', IntakeMatrix::note(facts: ['mentionsEndpoint' => false]));
            $this->send('budget', IntakeMatrix::note(IntakeMatrix::STRANGER));
        }
        $duplicate = IntakeMatrix::note();
        $this->send('budget', $duplicate);
        $this->send('budget', $duplicate);

        self::assertSame(['routed' => 20, 'ignored' => 41], $this->statusCounts($endpoint));
        self::assertSame(1, $this->reasonCount($endpoint, IgnoreReason::ActorRateLimited));
        self::assertSame(20, $this->reasonCount($endpoint, IgnoreReason::NotMentioned));
        self::assertSame(20, $this->reasonCount($endpoint, IgnoreReason::ActorNotAllowed));
        // The duplicate of the rate-limited event wrote nothing.
        self::assertCount(61, $this->harness->store->rowsOf($endpoint));
        // Another actor of the allowlist has its own budget.
        $this->send('budget', IntakeMatrix::note(['id' => '43']));
        self::assertSame(['routed' => 21, 'ignored' => 41], $this->statusCounts($endpoint));
        self::assertSame([], RecordingDeliveryHandler::$deliveries);
    }

    public function testAnEventWithoutRouteUsesBudget(): void
    {
        $endpoint = $this->processEndpoint('no-route-budget', ['actorRateLimit' => 2, 'routes' => [['name' => 'notes', 'eventType' => 'note']]]);

        $this->send('no-route-budget', IntakeMatrix::note(type: 'push'));
        $this->send('no-route-budget', IntakeMatrix::note());
        $this->send('no-route-budget', IntakeMatrix::note());

        self::assertSame([
            [WebhookEvent::STATUS_IGNORED, IgnoreReason::NoRoute->value],
            [WebhookEvent::STATUS_ROUTED, null],
            [WebhookEvent::STATUS_IGNORED, IgnoreReason::ActorRateLimited->value],
        ], array_map(static fn (array $row): array => [$row['status'], $row['reason']], $this->harness->store->rowsOf($endpoint)));
    }

    public function testADuplicateIsNeitherRoutedAgainNorCounted(): void
    {
        $endpoint = $this->processEndpoint('dup-process', ['actorRateLimit' => 1]);
        $body = IntakeMatrix::note();

        $first = $this->send('dup-process', $body);
        $second = $this->send('dup-process', $body);

        self::assertCount(1, $this->harness->store->rowsOf($endpoint));
        self::assertSame(WebhookEvent::STATUS_ROUTED, $first->events[0]->status);
        self::assertTrue($second->events[0]->isDuplicate());
        self::assertSame(['insert', 'update'], $this->harness->store->writesOf((string) $first->events[0]->eventId));
        self::assertCount(2, $this->harness->store->writes);
        // The budget of 1 is still unused by the duplicate: the next new event is the one over it.
        $this->send('dup-process', IntakeMatrix::note());
        self::assertSame(IgnoreReason::ActorRateLimited->value, $this->harness->store->rowsOf($endpoint)[1]['reason']);
    }

    public function testAFilteredEventIsWrittenOnceWithItsReason(): void
    {
        $endpoint = $this->processEndpoint('filtered-once');
        $body = IntakeMatrix::note(facts: ['confidential' => true]);

        $outcome = $this->send('filtered-once', $body);
        $this->send('filtered-once', $body);

        $rows = $this->harness->store->rowsOf($endpoint);
        self::assertCount(1, $rows);
        self::assertSame(WebhookEvent::STATUS_IGNORED, $rows[0]['status']);
        self::assertSame('confidential', $rows[0]['reason']);
        self::assertSame(['insert'], $this->harness->store->writesOf((string) $outcome->events[0]->eventId));
        self::assertCount(1, $this->harness->store->writes);
    }

    public function testHandlerModeHandsOverEveryNewEventOnceWithoutLimiterOrRouter(): void
    {
        $endpoint = $this->harness->endpoint('handler-only', mode: EndpointMode::Handler, config: ['actorId' => IntakeMatrix::BOT_ID, 'actorRateLimit' => 1]);
        $bodies = [
            IntakeMatrix::note(),
            IntakeMatrix::note(),
            IntakeMatrix::note(IntakeMatrix::STRANGER, ['systemGenerated' => true, 'mentionsEndpoint' => false]),
            IntakeMatrix::note(null, ['edit' => true, 'confidential' => true]),
        ];

        foreach ($bodies as $body) {
            $this->send('handler-only', $body);
            $this->send('handler-only', $body);
        }
        $own = $this->send('handler-only', IntakeMatrix::note(['id' => IntakeMatrix::BOT_ID]));

        $rows = $this->harness->store->rowsOf($endpoint);
        self::assertCount(5, $rows);
        self::assertSame([WebhookEvent::STATUS_RECEIVED, WebhookEvent::STATUS_RECEIVED, WebhookEvent::STATUS_RECEIVED, WebhookEvent::STATUS_RECEIVED, WebhookEvent::STATUS_IGNORED], array_column($rows, 'status'));
        self::assertSame('own_actor', $rows[4]['reason']);
        self::assertSame([], $own->accepted);
        $deliveries = RecordingDeliveryHandler::deliveriesOf('handler-only');
        self::assertCount(4, $deliveries);
        foreach ($deliveries as $index => $delivery) {
            self::assertSame(IntakeHarness::decoded($bodies[$index]), $delivery->event->getPayload());
            self::assertSame($bodies[$index], $this->harness->row($delivery->eventId)['payload']);
            self::assertSame('/webhook/handler-only', $delivery->source);
            self::assertSame($endpoint, $delivery->endpoint);
        }
        // One insert per new event, no update by the intake.
        self::assertSame(['insert', 'insert', 'insert', 'insert', 'insert'], array_column($this->harness->store->writes, 0));
    }

    public function testProcessEndpointHandsOverNothingEvenWhenADeliveryIsHandedIn(): void
    {
        $endpoint = $this->processEndpoint('no-hand-over');
        $outcome = $this->send('no-hand-over', IntakeMatrix::note());

        self::assertSame([], $outcome->accepted);
        self::assertFalse($outcome->handsOff());
        self::assertSame('process', $outcome->mode);

        // A delivery built by hand for the process endpoint is skipped too.
        $eventId = $outcome->events[0]->eventId;
        self::assertNotNull($eventId);
        $this->harness->handOff->handOff([new AcceptedDelivery($eventId, $endpoint, new RemoteEvent('note', 'x', []), '/webhook/no-hand-over')]);
        // And an endpoint without a valid mode as well.
        $modeless = new WebhookEndpoint()->setSlug('modeless');
        $this->harness->handOff->handOff([new AcceptedDelivery(Uuid::v7(), $modeless, new RemoteEvent('note', 'y', []), '/webhook/modeless')]);

        self::assertSame([], RecordingDeliveryHandler::$deliveries);
        self::assertSame(WebhookEvent::STATUS_ROUTED, $this->harness->row($eventId)['status']);
    }

    public function testWebhookDeliverHandsOverNothingForAProcessEndpointAndSaysSo(): void
    {
        $this->processEndpoint('console-process');
        $this->harness->endpoint('console-handler', mode: EndpointMode::Handler);
        $file = tempnam(sys_get_temp_dir(), 'webhook');
        self::assertIsString($file);
        $command = new CommandTester(new WebhookDeliverCommand($this->harness->intake, $this->harness->handOff));

        try {
            file_put_contents($file, IntakeMatrix::note());
            self::assertSame(0, $command->execute(['slug' => 'console-process', 'file' => $file, '--header' => [ContextTestAdapter::TOKEN_HEADER.': '.IntakeCase::SECRET]]));
            $display = $command->getDisplay();
            self::assertStringContainsString('202 {"status":"accepted"}', $display);
            self::assertMatchesRegularExpression('/^event [0-9a-f-]{36} note routed route=[0-9a-f-]{36}$/m', $display);
            self::assertStringContainsString('Endpoint mode "process": nothing is handed over to the delivery handlers.', $display);
            self::assertSame([], RecordingDeliveryHandler::$deliveries);

            // The same file again: a duplicate.
            self::assertSame(0, $command->execute(['slug' => 'console-process', 'file' => $file, '--header' => [ContextTestAdapter::TOKEN_HEADER.': '.IntakeCase::SECRET]]));
            self::assertStringContainsString('duplicate note (stored before, nothing written)', $command->getDisplay());

            file_put_contents($file, IntakeMatrix::note(IntakeMatrix::STRANGER));
            self::assertSame(0, $command->execute(['slug' => 'console-process', 'file' => $file, '--header' => [ContextTestAdapter::TOKEN_HEADER.': '.IntakeCase::SECRET]]));
            self::assertMatchesRegularExpression('/^event [0-9a-f-]{36} note ignored reason=actor_not_allowed$/m', $command->getDisplay());
            self::assertSame([], RecordingDeliveryHandler::$deliveries);

            // The handler endpoint hands over, once.
            self::assertSame(0, $command->execute(['slug' => 'console-handler', 'file' => $file, '--header' => [ContextTestAdapter::TOKEN_HEADER.': '.IntakeCase::SECRET]]));
            self::assertStringContainsString('Handed over to the delivery handlers: 1 event(s).', $command->getDisplay());
            self::assertSame(0, $command->execute(['slug' => 'console-handler', 'file' => $file, '--header' => [ContextTestAdapter::TOKEN_HEADER.': '.IntakeCase::SECRET]]));
            self::assertStringContainsString('Handed over to the delivery handlers: 0 event(s).', $command->getDisplay());
            self::assertCount(1, RecordingDeliveryHandler::deliveriesOf('console-handler'));

            // A rejection prints the response line only.
            self::assertSame(1, $command->execute(['slug' => 'console-handler', 'file' => $file, '--header' => [ContextTestAdapter::TOKEN_HEADER.': wrong']]));
            self::assertSame('401 {"status":"rejected","reason":"verification_failed"}', trim($command->getDisplay()));
        } finally {
            unlink($file);
        }
    }

    /**
     * @return iterable<string, array{string, string, string|null}>
     */
    public static function handlerTransitions(): iterable
    {
        yield 'handled' => [RecordingDeliveryHandler::HANDLED, WebhookEvent::STATUS_HANDLED, RecordingDeliveryHandler::REASON];
        yield 'ignored (string id)' => [RecordingDeliveryHandler::IGNORED, WebhookEvent::STATUS_IGNORED, RecordingDeliveryHandler::REASON];
        yield 'failed' => [RecordingDeliveryHandler::FAILED, WebhookEvent::STATUS_FAILED, RecordingDeliveryHandler::REASON];
        yield 'throws' => [RecordingDeliveryHandler::THROW, WebhookEvent::STATUS_FAILED, DeliveryHandOff::FAILED_REASON_PREFIX.'RuntimeException'];
        yield 'handled, then throws' => [RecordingDeliveryHandler::HANDLED_THEN_THROW, WebhookEvent::STATUS_HANDLED, null];
        yield 'does nothing' => ['', WebhookEvent::STATUS_RECEIVED, null];
    }

    #[DataProvider('handlerTransitions')]
    public function testTheHandlerSetsTheTerminalStatus(string $behaviour, string $status, ?string $reason): void
    {
        $this->harness->endpoint('transition', mode: EndpointMode::Handler);
        RecordingDeliveryHandler::$behaviour['transition'] = $behaviour;

        $outcome = $this->send('transition', IntakeMatrix::note());

        $eventId = $outcome->events[0]->eventId;
        self::assertNotNull($eventId);
        $row = $this->harness->row($eventId);
        self::assertSame($status, $row['status']);
        self::assertSame($reason, $row['reason']);
        self::assertCount(1, RecordingDeliveryHandler::$deliveries);
        $transitions = \in_array($behaviour, [RecordingDeliveryHandler::THROW, ''], true) ? [] : [true];
        self::assertSame($transitions, RecordingDeliveryHandler::$transitions);
        $throws = \in_array($behaviour, [RecordingDeliveryHandler::THROW, RecordingDeliveryHandler::HANDLED_THEN_THROW], true);
        $records = $this->harness->log->getRecords();
        self::assertCount($throws ? 1 : 0, $records);
        if ($throws) {
            self::assertSame('Webhook delivery hand-off failed in {handler}.', $records[0]->message);
            self::assertSame(['slug', 'event_id', 'handler', 'exception_class'], array_keys($records[0]->context));
            self::assertStringNotContainsString('payload-must-not-be-logged', new LineFormatter()->format($records[0]));
        }

        // A terminal status is final.
        if (WebhookEvent::STATUS_RECEIVED !== $status) {
            self::assertFalse($this->harness->transition->handled($eventId));
            self::assertFalse($this->harness->transition->ignored($eventId->toRfc4122(), 'again'));
            self::assertFalse($this->harness->transition->failed($eventId));
            self::assertSame($status, $this->harness->row($eventId)['status']);
            self::assertSame($reason, $this->harness->row($eventId)['reason']);
        }
    }

    public function testAThrowingHandlerDoesNotStopTheNextOneAndOnlyTheFirstTransitionCounts(): void
    {
        $seen = new \ArrayObject();
        $box = new \stdClass();
        // Runs after the recording handler, which throws for this endpoint.
        $after = new class($seen, $box) implements DeliveryHandlerInterface {
            /** @param \ArrayObject<int, bool> $seen */
            public function __construct(private \ArrayObject $seen, private \stdClass $box)
            {
            }

            public function handle(AcceptedDelivery $delivery): void
            {
                $this->seen->append($this->box->harness->transition->handled($delivery->eventId));
            }
        };
        $harness = new IntakeHarness($this, [$after]);
        $box->harness = $harness;
        $harness->endpoint('two-handlers', mode: EndpointMode::Handler);
        RecordingDeliveryHandler::$behaviour['two-handlers'] = RecordingDeliveryHandler::THROW;

        $outcome = $harness->deliver('two-handlers', IntakeCase::headers(), IntakeMatrix::note());

        self::assertSame([false], $seen->getArrayCopy());
        $eventId = $outcome->events[0]->eventId;
        self::assertNotNull($eventId);
        self::assertSame(WebhookEvent::STATUS_FAILED, $harness->row($eventId)['status']);
        self::assertSame('handler_exception: RuntimeException', $harness->row($eventId)['reason']);
    }

    public function testNoTransitionOutOfAStatusTheIntakeSet(): void
    {
        $this->processEndpoint('intake-final');
        $routed = $this->send('intake-final', IntakeMatrix::note())->events[0]->eventId;
        $ignored = $this->send('intake-final', IntakeMatrix::note(IntakeMatrix::STRANGER))->events[0]->eventId;
        self::assertNotNull($routed);
        self::assertNotNull($ignored);

        foreach ([$routed, $ignored] as $eventId) {
            self::assertFalse($this->harness->transition->handled($eventId));
            self::assertFalse($this->harness->transition->failed($eventId, 'x'));
        }
        self::assertFalse($this->harness->transition->handled(Uuid::v7()), 'unknown event');
        self::assertSame(WebhookEvent::STATUS_ROUTED, $this->harness->row($routed)['status']);
        self::assertSame(WebhookEvent::STATUS_IGNORED, $this->harness->row($ignored)['status']);
        self::assertSame('actor_not_allowed', $this->harness->row($ignored)['reason']);
    }

    public function testTheTransitionClipsTheReasonAndRejectsAnInvalidId(): void
    {
        $this->harness->endpoint('clip', mode: EndpointMode::Handler);
        $eventId = $this->send('clip', IntakeMatrix::note())->events[0]->eventId;
        self::assertNotNull($eventId);

        self::assertTrue($this->harness->transition->failed($eventId->toRfc4122(), str_repeat('ä', 300)));
        self::assertSame(str_repeat('ä', 255), $this->harness->row($eventId)['reason']);

        $this->expectException(\InvalidArgumentException::class);
        $this->harness->transition->handled('not-a-uuid');
    }

    public function testTheEndpointLimitAppliesIndependently(): void
    {
        $endpoint = $this->processEndpoint('both-limits', ['rateLimit' => 3, 'actorRateLimit' => 1]);

        self::assertSame(202, $this->send('both-limits', IntakeMatrix::note())->statusCode());
        // Over the actor budget: still 202, the event is ignored.
        self::assertSame(202, $this->send('both-limits', IntakeMatrix::note())->statusCode());
        self::assertSame(202, $this->send('both-limits', IntakeMatrix::note(facts: ['edit' => true]))->statusCode());
        // The fourth delivery within the minute is over the endpoint limit.
        $limited = $this->send('both-limits', IntakeMatrix::note(['id' => '43']));

        self::assertSame(429, $limited->statusCode());
        self::assertSame(['routed', 'ignored', 'ignored'], array_column($this->harness->store->rowsOf($endpoint), 'status'));
        self::assertSame([null, 'actor_rate_limited', 'edit'], array_column($this->harness->store->rowsOf($endpoint), 'reason'));
    }

    public function testDecisionsAreLoggedWithReasonAndRouteButNoPayload(): void
    {
        $endpoint = $this->processEndpoint('logged');
        $routes = array_values($this->harness->store->routes);

        $routed = $this->send('logged', IntakeMatrix::note(), ['X-Request-Id' => 'req-7']);
        $ignored = $this->send('logged', IntakeMatrix::note(IntakeMatrix::STRANGER));

        $records = $this->harness->log->getRecords();
        self::assertCount(2, $records);
        self::assertSame(WebhookIntake::DECISION_MESSAGE, $records[0]->message);
        self::assertSame([
            'slug' => 'logged',
            'event_id' => $routed->events[0]->eventId?->toRfc4122(),
            'type' => 'note',
            'status' => 'routed',
            'reason' => null,
            'route' => $routes[0]->getId()->toRfc4122(),
            'delivery_id' => 'req-7',
        ], $records[0]->context);
        self::assertSame('ignored', $records[1]->context['status']);
        self::assertSame('actor_not_allowed', $records[1]->context['reason']);
        self::assertSame($ignored->events[0]->eventId?->toRfc4122(), $records[1]->context['event_id']);
        foreach ($records as $record) {
            self::assertSame('info', strtolower($record->level->getName()));
            $line = new LineFormatter()->format($record);
            self::assertStringNotContainsString('payload-must-not-be-logged', $line);
            self::assertStringNotContainsString(IntakeCase::SECRET, $line);
            self::assertStringNotContainsString(IntakeMatrix::ANN['name'], $line);
        }
        self::assertCount(2, $this->harness->store->rowsOf($endpoint));
    }

    /**
     * An endpoint in the mode `process` with the matrix defaults
     * ({@see IntakeMatrix::endpoint()}) and its routes.
     *
     * @param array<string, mixed> $overrides
     */
    private function processEndpoint(string $slug, array $overrides = []): WebhookEndpoint
    {
        [$endpoint] = $this->harness->endpointFor(IntakeCase::context(IntakeMatrix::endpoint($overrides), '', IntakeExpectation::noEvent(), IntakeExpectation::noEvent()), EndpointMode::Process, $slug);

        return $endpoint;
    }

    /**
     * @param array<string, string> $headers
     */
    private function send(string $slug, string $body, array $headers = []): IntakeOutcome
    {
        return $this->harness->deliver($slug, $headers + IntakeCase::headers(), $body);
    }

    /**
     * @return array{routed: int, ignored: int}
     */
    private function statusCounts(WebhookEndpoint $endpoint): array
    {
        $counts = array_count_values(array_column($this->harness->store->rowsOf($endpoint), 'status'));

        return ['routed' => $counts['routed'] ?? 0, 'ignored' => $counts['ignored'] ?? 0];
    }

    private function reasonCount(WebhookEndpoint $endpoint, IgnoreReason $reason): int
    {
        return \count(array_filter($this->harness->store->rowsOf($endpoint), static fn (array $row): bool => $reason->value === $row['reason']));
    }
}
