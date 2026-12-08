<?php

// file generated with AI assistance: Claude Code - 2026-12-08 09:48:03 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\Tests\Unit\Intake;

use Dmstr\Webhook\Adapter\GitlabParser;
use Dmstr\Webhook\Adapter\WebhookRemoteEvent;
use Dmstr\Webhook\Classifier\ClassifyEvent;
use Dmstr\Webhook\Entity\WebhookEndpoint;
use Dmstr\Webhook\Entity\WebhookEvent;
use Dmstr\Webhook\Intake\ActorRateLimiter;
use Dmstr\Webhook\Intake\ClassifierRateLimiter;
use Dmstr\Webhook\Intake\EndpointRateLimiter;
use Dmstr\Webhook\Intake\IntakeOutcome;
use Dmstr\Webhook\Intake\WebhookIntake;
use Dmstr\Webhook\Model\EndpointMode;
use Dmstr\Webhook\Model\IgnoreReason;
use Dmstr\Webhook\Tests\Kernel\ContextTestAdapter;
use Dmstr\Webhook\Tests\Kernel\FilterAttributesTestAdapter;
use Dmstr\Webhook\Tests\Support\GitlabFixtures;
use Dmstr\Webhook\Tests\Support\IntakeCase;
use Dmstr\Webhook\Tests\Support\IntakeHarness;
use Dmstr\Webhook\Tests\Support\IntakeMatrix;
use Monolog\Level;
use PHPUnit\Framework\TestCase;
use Symfony\Component\RemoteEvent\RemoteEvent;

/**
 * The classifier fallback of the intake, without kernel and database
 * ({@see IntakeHarness} with a classifier available): one
 * {@see ClassifyEvent} with the event id only per new event no route rule
 * matched; the hourly classifier budget per endpoint
 * ({@see ClassifierRateLimiter}: consumed once per new event, never by a
 * duplicate, per endpoint, apart from the endpoint and actor limits, free
 * again after the hour); a failed dispatch; the note text in no message, no
 * stored attribute and no log record; the stored attributes are those the
 * route rules see. The single-request cases are rows of
 * {@see IntakeMatrix}.
 */
final class IntakeClassifierUnitTest extends TestCase
{
    private const string MARKER = 'classifier-note-marker-R7wQ2z';
    private const string DSN_MARKER = 'dsn-secret-marker-K3vP9x';

    private IntakeHarness $harness;

    protected function setUp(): void
    {
        $this->harness = new IntakeHarness($this, classifierAvailable: true);
    }

    public function testAnEventWithoutRuleBecomesClassifyingWithOneMessageCarryingItsIdOnly(): void
    {
        $endpoint = $this->classifierEndpoint('classify-one');

        $outcome = $this->send('classify-one', IntakeMatrix::note(attributes: IntakeMatrix::CLASSIFIER_ATTRIBUTES));

        self::assertSame(202, $outcome->statusCode());
        self::assertSame('{"status":"accepted"}', $outcome->toResponse()->getContent());
        self::assertSame([], $outcome->accepted);
        $disposition = $outcome->events[0];
        self::assertSame(WebhookEvent::STATUS_CLASSIFYING, $disposition->status);
        self::assertNull($disposition->reason);
        self::assertNull($disposition->route);
        self::assertNotNull($disposition->eventId);
        $eventId = $disposition->eventId->toRfc4122();

        $row = $this->harness->row($eventId);
        self::assertSame(WebhookEvent::STATUS_CLASSIFYING, $row['status']);
        self::assertNull($row['reason']);
        self::assertNull($row['route'] ?? null);
        self::assertSame(IntakeHarness::sorted(IntakeMatrix::CLASSIFIER_ATTRIBUTES), IntakeHarness::sorted($row['attributes']));
        // Insert plus the one conditional update to `classifying`.
        self::assertCount(2, $this->harness->store->writesOf($eventId));

        self::assertCount(1, $this->harness->bus->messages);
        $message = $this->harness->bus->messages[0];
        self::assertInstanceOf(ClassifyEvent::class, $message);
        self::assertSame(['eventId' => $eventId], get_object_vars($message));
        self::assertSame([], $this->harness->bus->startEventIds());

        $decisions = $this->decisionRecords();
        self::assertCount(1, $decisions);
        self::assertSame([
            'slug' => 'classify-one',
            'event_id' => $eventId,
            'type' => 'note',
            'status' => WebhookEvent::STATUS_CLASSIFYING,
            'reason' => null,
            'route' => null,
            'delivery_id' => null,
        ], $decisions[0]->context);
        self::assertCount(1, $this->harness->store->rowsOf($endpoint));
    }

    public function testADuplicateIsNeitherClassifiedAgainNorCounted(): void
    {
        $endpoint = $this->classifierEndpoint('classify-duplicate', ['classifierRateLimit' => 2]);
        $first = IntakeMatrix::note();

        foreach ([$first, $first, IntakeMatrix::note(), IntakeMatrix::note()] as $body) {
            self::assertSame(202, $this->send('classify-duplicate', $body)->statusCode());
        }

        self::assertSame([
            [WebhookEvent::STATUS_CLASSIFYING, null],
            [WebhookEvent::STATUS_CLASSIFYING, null],
            [WebhookEvent::STATUS_IGNORED, IgnoreReason::ClassifierRateLimited->value],
        ], $this->statuses($endpoint));
        self::assertCount(2, $this->harness->bus->classifyEventIds());
        self::assertSame(2, $this->harness->bus->attempts);
    }

    public function testOverTheLimitTheEventIsIgnoredAtOnceWithoutMessage(): void
    {
        $endpoint = $this->classifierEndpoint('classify-limit', ['classifierRateLimit' => 3]);

        for ($i = 1; $i <= 4; ++$i) {
            self::assertSame(202, $this->send('classify-limit', IntakeMatrix::note())->statusCode(), "event $i");
        }

        $rows = $this->harness->store->rowsOf($endpoint);
        self::assertSame([
            [WebhookEvent::STATUS_CLASSIFYING, null],
            [WebhookEvent::STATUS_CLASSIFYING, null],
            [WebhookEvent::STATUS_CLASSIFYING, null],
            [WebhookEvent::STATUS_IGNORED, IgnoreReason::ClassifierRateLimited->value],
        ], $this->statuses($endpoint));
        self::assertSame(array_map(static fn (array $row): string => (string) $row['id'], \array_slice($rows, 0, 3)), $this->harness->bus->classifyEventIds());
        self::assertSame(3, $this->harness->bus->attempts);
        // Insert plus one update for the rate-limited event too.
        self::assertCount(2, $this->harness->store->writesOf((string) $rows[3]['id']));

        $decisions = $this->decisionRecords();
        self::assertCount(4, $decisions);
        self::assertSame(WebhookEvent::STATUS_IGNORED, $decisions[3]->context['status']);
        self::assertSame(IgnoreReason::ClassifierRateLimited->value, $decisions[3]->context['reason']);
    }

    public function testTheBudgetIsFreeAgainOnceTheHourHasPassed(): void
    {
        $endpoint = $this->classifierEndpoint('classify-window', ['classifierRateLimit' => 1]);

        $this->send('classify-window', IntakeMatrix::note());
        $this->send('classify-window', IntakeMatrix::note());
        // Within the hour: still used up.
        $this->harness->limiterStorage->travel(1800);
        $this->harness->clock->sleep(1800);
        $this->send('classify-window', IntakeMatrix::note());
        // Two hours later, past every sliding window.
        $this->harness->limiterStorage->travel(7200);
        $this->harness->clock->sleep(7200);
        $this->send('classify-window', IntakeMatrix::note());

        self::assertSame([
            [WebhookEvent::STATUS_CLASSIFYING, null],
            [WebhookEvent::STATUS_IGNORED, IgnoreReason::ClassifierRateLimited->value],
            [WebhookEvent::STATUS_IGNORED, IgnoreReason::ClassifierRateLimited->value],
            [WebhookEvent::STATUS_CLASSIFYING, null],
        ], $this->statuses($endpoint));
        self::assertCount(2, $this->harness->bus->classifyEventIds());
    }

    public function testTheBudgetBelongsToTheEndpoint(): void
    {
        $first = $this->classifierEndpoint('classify-first', ['classifierRateLimit' => 1]);
        $second = $this->classifierEndpoint('classify-second', ['classifierRateLimit' => 1]);

        $this->send('classify-first', IntakeMatrix::note());
        $this->send('classify-first', IntakeMatrix::note());
        $this->send('classify-second', IntakeMatrix::note());

        self::assertSame([
            [WebhookEvent::STATUS_CLASSIFYING, null],
            [WebhookEvent::STATUS_IGNORED, IgnoreReason::ClassifierRateLimited->value],
        ], $this->statuses($first));
        self::assertSame([[WebhookEvent::STATUS_CLASSIFYING, null]], $this->statuses($second));
    }

    public function testTheBudgetIsApartFromTheEndpointAndActorLimits(): void
    {
        self::assertNotSame(ClassifierRateLimiter::ID, ActorRateLimiter::ID);
        self::assertNotSame(ClassifierRateLimiter::ID, EndpointRateLimiter::ID);
        // Deliveries per minute 5, events per actor and hour 3, classifier
        // runs per hour 1.
        $endpoint = $this->classifierEndpoint('classify-apart', ['classifierRateLimit' => 1, 'actorRateLimit' => 3, 'rateLimit' => 5]);

        $codes = [];
        for ($i = 1; $i <= 6; ++$i) {
            $codes[] = $this->send('classify-apart', IntakeMatrix::note())->statusCode();
        }

        // The endpoint limit counts every delivery, the classifier did not
        // use it up: five accepted, the sixth rejected.
        self::assertSame([202, 202, 202, 202, 202, 429], $codes);
        // The actor limit counts every passed event; the classifier budget
        // only the first event, which it used up without touching the actor's.
        self::assertSame([
            [WebhookEvent::STATUS_CLASSIFYING, null],
            [WebhookEvent::STATUS_IGNORED, IgnoreReason::ClassifierRateLimited->value],
            [WebhookEvent::STATUS_IGNORED, IgnoreReason::ClassifierRateLimited->value],
            [WebhookEvent::STATUS_IGNORED, IgnoreReason::ActorRateLimited->value],
            [WebhookEvent::STATUS_IGNORED, IgnoreReason::ActorRateLimited->value],
        ], $this->statuses($endpoint));

        // Another actor still has its budget, and the classifier's is used up.
        $this->harness->limiterStorage->travel(120);
        $this->send('classify-apart', IntakeMatrix::note(['id' => '43']));
        self::assertSame([WebhookEvent::STATUS_IGNORED, IgnoreReason::ClassifierRateLimited->value], $this->statuses($endpoint)[5]);
    }

    public function testAFailedDispatchIsLoggedAndTheEventStaysClassifying(): void
    {
        $this->classifierEndpoint('classify-bus-down');
        $this->harness->bus->failWith(new \RuntimeException('Transport down: '.self::DSN_MARKER));

        $outcome = $this->send('classify-bus-down', IntakeMatrix::note(), ['X-Request-Id' => 'req-classify-1']);

        self::assertSame(202, $outcome->statusCode());
        self::assertSame('{"status":"accepted"}', $outcome->toResponse()->getContent());
        $eventId = $outcome->events[0]->eventId;
        self::assertNotNull($eventId);
        self::assertSame(WebhookEvent::STATUS_CLASSIFYING, $outcome->events[0]->status);
        $row = $this->harness->row($eventId);
        self::assertSame(WebhookEvent::STATUS_CLASSIFYING, $row['status']);
        self::assertNull($row['reason']);
        self::assertSame(1, $this->harness->bus->attempts);
        self::assertSame([], $this->harness->bus->messages);

        $warnings = array_values(array_filter(
            $this->harness->log->getRecords(),
            static fn ($record): bool => $record->level->isHigherThan(Level::Info),
        ));
        self::assertCount(1, $warnings);
        self::assertSame(Level::Warning, $warnings[0]->level);
        self::assertSame('webhook', $warnings[0]->channel);
        self::assertSame(WebhookIntake::CLASSIFY_NOT_QUEUED_MESSAGE, $warnings[0]->message);
        self::assertSame([
            'slug' => 'classify-bus-down',
            'event_id' => $eventId->toRfc4122(),
            'delivery_id' => 'req-classify-1',
            'exception_class' => \RuntimeException::class,
        ], $warnings[0]->context);
        self::assertStringNotContainsString(self::DSN_MARKER, $this->logged());
        self::assertStringNotContainsString('payload-must-not-be-logged', $this->logged());
    }

    public function testTheNoteTextIsInNoMessageNoStoredAttributeAndNoLogRecord(): void
    {
        $this->classifierEndpoint('classify-marker');
        $body = ContextTestAdapter::body('marker-'.bin2hex(random_bytes(6)), IntakeMatrix::ANN, IntakeMatrix::CLEAN, IntakeMatrix::CLASSIFIER_ATTRIBUTES, 'note', ['text' => self::MARKER.' @'.IntakeMatrix::BOT_HANDLE]);

        $outcome = $this->send('classify-marker', $body);

        $eventId = $outcome->events[0]->eventId;
        self::assertNotNull($eventId);
        $row = $this->harness->row($eventId);
        self::assertSame(WebhookEvent::STATUS_CLASSIFYING, $row['status']);
        // The text stays in the stored payload only.
        self::assertStringContainsString(self::MARKER, (string) $row['payload']);
        self::assertStringNotContainsString(self::MARKER, json_encode($row['attributes'], \JSON_THROW_ON_ERROR));
        self::assertCount(1, $this->harness->bus->messages);
        self::assertStringNotContainsString(self::MARKER, serialize($this->harness->bus->messages));
        self::assertStringNotContainsString(self::MARKER, $this->logged());
    }

    public function testAGitlabNoteWithoutRuleIsClassifiedWithItsAttributesAndWithoutItsTexts(): void
    {
        $fixture = 'note-merge-request-mention';
        $endpoint = $this->harness->endpoint('classify-gitlab', GitlabParser::SOURCE, GitlabFixtures::TOKEN, EndpointMode::Process, [
            'actorId' => GitlabFixtures::BOT_ID,
            'actorHandle' => GitlabFixtures::BOT_HANDLE,
            'allowedActorIds' => [GitlabFixtures::ANN_ID],
            'classifierAgent' => IntakeMatrix::CLASSIFIER_AGENT,
        ]);
        $this->harness->store->route($endpoint, 'pushes', 'push');

        $outcome = $this->harness->deliver('classify-gitlab', GitlabFixtures::headers($fixture), GitlabFixtures::body($fixture));

        self::assertSame(202, $outcome->statusCode());
        $eventId = $outcome->events[0]->eventId;
        self::assertNotNull($eventId);
        $row = $this->harness->row($eventId);
        self::assertSame(WebhookEvent::STATUS_CLASSIFYING, $row['status']);
        // The attributes the route rules see for the same request.
        $seen = $this->gitlabAttributes($fixture);
        self::assertNotSame([], $seen);
        self::assertSame(IntakeHarness::sorted($seen), IntakeHarness::sorted($row['attributes']));
        self::assertSame([$eventId->toRfc4122()], $this->harness->bus->classifyEventIds());

        $stored = json_encode($row['attributes'], \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE);
        $messages = serialize($this->harness->bus->messages);
        $logged = $this->logged();
        $texts = array_filter(GitlabFixtures::texts(GitlabFixtures::payload($fixture)), static fn (string $text): bool => \strlen($text) >= 8);
        self::assertNotSame([], $texts);
        foreach ($texts as $text) {
            self::assertStringNotContainsString($text, $stored);
            self::assertStringNotContainsString($text, $messages);
            self::assertStringNotContainsString($text, $logged);
        }
    }

    public function testTheStoredAttributesAreWhatTheRouteRulesFilterOn(): void
    {
        // One value of every declared kind.
        $attributes = ['noteable_type' => 'MergeRequest', 'project_id' => 7, 'confidential' => true];
        self::assertSame(array_keys(FilterAttributesTestAdapter::ATTRIBUTES), array_keys(IntakeMatrix::CLASSIFIER_ATTRIBUTES));
        foreach ($attributes as $name => $value) {
            self::assertTrue(FilterAttributesTestAdapter::ATTRIBUTES[$name]->accepts($value), $name);
        }
        $body = IntakeMatrix::note(attributes: $attributes);

        // Without a matching rule the event is classified and stores them ...
        $classified = $this->classifierEndpoint('classify-attributes');
        $this->send('classify-attributes', $body);
        $stored = $this->harness->store->rowsOf($classified)[0]['attributes'];
        self::assertSame(IntakeHarness::sorted($attributes), IntakeHarness::sorted($stored));

        // ... and a rule on exactly the stored values routes the same request.
        $routed = $this->classifierEndpoint('route-attributes');
        $this->harness->store->route($routed, 'exact', 'note', $stored);
        $this->send('route-attributes', $body);
        $row = $this->harness->store->rowsOf($routed)[0];
        self::assertSame(WebhookEvent::STATUS_ROUTED, $row['status']);
        self::assertSame(WebhookEvent::ROUTE_ORIGIN_RULE, $row['route_origin']);
        self::assertSame(IntakeHarness::sorted($stored), IntakeHarness::sorted($row['attributes']));
    }

    public function testAnEventWithoutAttributesStoresNull(): void
    {
        $endpoint = $this->classifierEndpoint('classify-no-attributes');

        $this->send('classify-no-attributes', IntakeMatrix::note());

        $row = $this->harness->store->rowsOf($endpoint)[0];
        self::assertSame(WebhookEvent::STATUS_CLASSIFYING, $row['status']);
        self::assertNull($row['attributes']);
    }

    public function testModeHandlerIsUnchangedWithAClassifierAgent(): void
    {
        $endpoint = $this->classifierEndpoint('classify-handler', mode: EndpointMode::Handler);

        $outcome = $this->harness->deliver('classify-handler', IntakeCase::headers(), IntakeMatrix::note(attributes: IntakeMatrix::CLASSIFIER_ATTRIBUTES));

        self::assertSame(202, $outcome->statusCode());
        self::assertTrue($outcome->events[0]->handOff);
        $row = $this->harness->store->rowsOf($endpoint)[0];
        self::assertNull($row['attributes']);
        self::assertSame(0, $this->harness->bus->attempts);
    }

    /**
     * A context endpoint of the matrix defaults with the classifier agent
     * and one route that matches no note.
     *
     * @param array<string, mixed> $overrides
     */
    private function classifierEndpoint(string $slug, array $overrides = [], EndpointMode $mode = EndpointMode::Process): WebhookEndpoint
    {
        $config = $overrides + ['classifierAgent' => IntakeMatrix::CLASSIFIER_AGENT, 'actorRateLimit' => 1000, 'rateLimit' => 1000] + IntakeMatrix::endpoint();
        unset($config['routes']);
        $endpoint = $this->harness->endpoint($slug, mode: $mode, config: $config);
        $this->harness->store->route($endpoint, 'pushes', 'push');

        return $endpoint;
    }

    /**
     * @param array<string, string> $headers further headers
     */
    private function send(string $slug, string $body, array $headers = []): IntakeOutcome
    {
        return $this->harness->deliver($slug, $headers + IntakeCase::headers(), $body);
    }

    /**
     * The status and reason of every event of the endpoint, oldest first.
     *
     * @return list<array{string, string|null}>
     */
    private function statuses(WebhookEndpoint $endpoint): array
    {
        return array_map(static fn (array $row): array => [(string) $row['status'], $row['reason']], $this->harness->store->rowsOf($endpoint));
    }

    /** @return list<\Monolog\LogRecord> the `info` decision lines */
    private function decisionRecords(): array
    {
        return array_values(array_filter($this->harness->log->getRecords(), static fn ($record): bool => WebhookIntake::DECISION_MESSAGE === $record->message));
    }

    /** Every log record as text: message and context. */
    private function logged(): string
    {
        $logged = '';
        foreach ($this->harness->log->getRecords() as $record) {
            $logged .= $record->message.json_encode($record->context, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE)."\n";
        }

        return $logged;
    }

    /**
     * The attributes of the GitLab adapter's context for the fixture: what
     * the route rules filter on.
     *
     * @return array<string, string|int|bool>
     */
    private function gitlabAttributes(string $fixture): array
    {
        $parsed = new GitlabParser()->parse(GitlabFixtures::request($fixture), GitlabFixtures::TOKEN);
        self::assertInstanceOf(RemoteEvent::class, $parsed);

        return WebhookRemoteEvent::contextOf($parsed)->attributes;
    }
}
