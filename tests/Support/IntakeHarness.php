<?php

// file generated with AI assistance: Claude Code - 2026-12-03 20:20:45 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\Tests\Support;

use Dmstr\Webhook\Adapter\Basecamp4Parser;
use Dmstr\Webhook\Adapter\GitlabParser;
use Dmstr\Webhook\Adapter\PassthroughParser;
use Dmstr\Webhook\Adapter\PassthroughPathParser;
use Dmstr\Webhook\Adapter\StandardWebhooksParser;
use Dmstr\Webhook\Adapter\WebhookAdapterInterface;
use Dmstr\Webhook\Adapter\WebhookAdapterRegistry;
use Dmstr\Webhook\Entity\WebhookEndpoint;
use Dmstr\Webhook\Entity\WebhookEvent;
use Dmstr\Webhook\Intake\ActorRateLimiter;
use Dmstr\Webhook\Intake\ClassifierRateLimiter;
use Dmstr\Webhook\Intake\DeliveryHandlerInterface;
use Dmstr\Webhook\Intake\DeliveryHandOff;
use Dmstr\Webhook\Intake\EndpointRateLimiter;
use Dmstr\Webhook\Intake\EventFilter;
use Dmstr\Webhook\Intake\EventStatusTransition;
use Dmstr\Webhook\Intake\EventStore;
use Dmstr\Webhook\Intake\IntakeOutcome;
use Dmstr\Webhook\Intake\IpAllowlistMatcher;
use Dmstr\Webhook\Intake\SlidingWindowLimiter;
use Dmstr\Webhook\Intake\WebhookIntake;
use Dmstr\Webhook\Log\WebhookSecretRedactionProcessor;
use Dmstr\Webhook\Model\EndpointMode;
use Dmstr\Webhook\Routing\EventRouter;
use Dmstr\Webhook\Routing\RouteMatcher;
use Dmstr\Webhook\Tests\Kernel\ActorlessTestAdapter;
use Dmstr\Webhook\Tests\Kernel\ContextTestAdapter;
use Doctrine\ORM\EntityManagerInterface;
use Monolog\Handler\TestHandler;
use Monolog\Logger;
use PHPUnit\Framework\Assert;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\DependencyInjection\ServiceLocator;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Uid\Uuid;

/**
 * The intake with all its real collaborators over an
 * {@see InMemoryWebhookStore}, without kernel and database: adapter
 * registry ({@see self::adapters()}), secrets, IP allowlist, endpoint and
 * actor rate limits (in-memory storage), filter, event store, router, the
 * hand-off with one {@see RecordingDeliveryHandler} (plus any given), the
 * status transition service, the message bus as a {@see RecordingMessageBus}
 * ({@see self::$bus}: the start messages of routed events and the classify
 * messages of classifying events, nothing handled), and the log channel
 * `webhook` as a Monolog {@see TestHandler} behind the redaction processor.
 *
 * The endpoint, actor and classifier limits share one
 * {@see TravellingLimiterStorage} ({@see self::$limiterStorage}; their
 * limiter ids keep the counters apart), so a test can let an hour pass.
 * The intake runs without a classifier available unless the constructor
 * says otherwise; {@see self::receive()}, {@see self::deliver()} and
 * {@see self::check()} (from {@see IntakeCase::$classifierAvailable}) can
 * choose per request, both intakes sharing every collaborator.
 *
 * {@see self::deliver()} does what the HTTP path does: the intake, then the
 * hand-off of {@see IntakeOutcome::$accepted} (the controller and
 * `kernel.terminate`). {@see self::check()} runs one {@see IntakeCase} in
 * one mode and asserts status, reason, route, writes, hand-over, the start
 * message (exactly one for a routed event, none otherwise), the classify
 * message (exactly one for a classifying event, none otherwise), the stored
 * filter attributes (none in mode `handler`) and the duplicate of the same
 * request.
 *
 * The caller sets the trusted proxies of {@see Request} if it needs them.
 */
final class IntakeHarness
{
    /** The frozen server time of the Standard Webhooks adapter. */
    public const string NOW = '2026-11-27 10:00:00 UTC';
    public const int BODY_CAP = 1048576;
    public const int RATE_LIMIT = 60;

    public readonly InMemoryWebhookStore $store;
    public readonly EntityManagerInterface $entityManager;
    public readonly TestHandler $log;
    public readonly MockClock $clock;
    public readonly EventStore $events;
    public readonly EventStatusTransition $transition;
    public readonly ActorRateLimiter $actorRateLimiter;
    public readonly ClassifierRateLimiter $classifierRateLimiter;
    public readonly TravellingLimiterStorage $limiterStorage;
    public readonly RecordingMessageBus $bus;
    /** The intake with the classifier availability of the constructor. */
    public readonly WebhookIntake $intake;
    public readonly DeliveryHandOff $handOff;

    /** @var array<int, WebhookIntake> the intake by classifier availability (1 with, 0 without) */
    private readonly array $intakes;

    /**
     * @param list<DeliveryHandlerInterface>                    $handlers further handlers after the recording one
     * @param array<string, \Closure(): WebhookAdapterInterface> $adapters            further adapters by source
     * @param bool                                              $classifierAvailable whether {@see self::$intake} runs with a classifier available
     */
    public function __construct(TestCase $test, array $handlers = [], array $adapters = [], bool $classifierAvailable = false)
    {
        RecordingDeliveryHandler::reset();
        $this->store = new InMemoryWebhookStore();
        $this->entityManager = $this->store->entityManager($test);
        $this->log = new TestHandler();
        $this->clock = new MockClock(self::NOW);
        $logger = new Logger('webhook', [$this->log], [new WebhookSecretRedactionProcessor()]);

        $this->events = new EventStore($this->entityManager);
        $this->transition = new EventStatusTransition($this->events);
        $this->limiterStorage = new TravellingLimiterStorage();
        $window = new SlidingWindowLimiter($this->limiterStorage);
        $this->actorRateLimiter = new ActorRateLimiter($window);
        $this->classifierRateLimiter = new ClassifierRateLimiter($window);
        $this->bus = new RecordingMessageBus();
        $registry = new WebhookAdapterRegistry(new ServiceLocator($adapters + self::adapters($this->clock)));
        $endpointRateLimiter = new EndpointRateLimiter($window);
        $router = new EventRouter($this->entityManager, new RouteMatcher());
        $intakes = [];
        foreach ([0, 1] as $available) {
            $intakes[$available] = new WebhookIntake(
                $this->entityManager,
                $registry,
                $this->store->secrets,
                new IpAllowlistMatcher(),
                $endpointRateLimiter,
                $this->events,
                new EventFilter(),
                $this->actorRateLimiter,
                $this->classifierRateLimiter,
                $router,
                $this->bus,
                $logger,
                self::BODY_CAP,
                self::RATE_LIMIT,
                1 === $available,
            );
        }
        $this->intakes = $intakes;
        $this->intake = $intakes[$classifierAvailable ? 1 : 0];
        $this->handOff = new DeliveryHandOff([new RecordingDeliveryHandler($this->transition), ...$handlers], $this->transition, $logger);
    }

    /**
     * The adapters of the harness by source: the bundle's five (`gitlab`
     * with the fixtures of {@see GitlabFixtures}) and the test adapters
     * `test_context` and `test_actorless`.
     *
     * @return array<string, \Closure(): WebhookAdapterInterface>
     */
    public static function adapters(MockClock $clock): array
    {
        return [
            Basecamp4Parser::SOURCE => static fn (): Basecamp4Parser => new Basecamp4Parser(),
            GitlabParser::SOURCE => static fn (): GitlabParser => new GitlabParser(),
            PassthroughParser::SOURCE => static fn (): PassthroughParser => new PassthroughParser(),
            PassthroughPathParser::SOURCE => static fn (): PassthroughPathParser => new PassthroughPathParser(),
            StandardWebhooksParser::SOURCE => static fn (): StandardWebhooksParser => new StandardWebhooksParser($clock),
            ContextTestAdapter::SOURCE => static fn (): ContextTestAdapter => new ContextTestAdapter(),
            ActorlessTestAdapter::SOURCE => static fn (): ActorlessTestAdapter => new ActorlessTestAdapter(),
        ];
    }

    /**
     * A stored endpoint with an encrypted secret.
     *
     * @param array<string, mixed> $config further fields by setter name, e.g. `['actorId' => '1000', 'allowedActorIds' => ['42']]`
     */
    public function endpoint(string $slug, string $source = ContextTestAdapter::SOURCE, string $secret = IntakeCase::SECRET, EndpointMode $mode = EndpointMode::Handler, array $config = []): WebhookEndpoint
    {
        $endpoint = new WebhookEndpoint()->setSlug($slug)->setSourceType($source)->setMode($mode->value)->setSecret($secret);
        foreach ($config as $field => $value) {
            $endpoint->{'set'.ucfirst($field)}($value);
        }
        $this->store->secrets->storeNewSecret($endpoint);

        return $this->store->add($endpoint);
    }

    /**
     * The endpoint and routes of a case in a mode; the route ids by name.
     *
     * @return array{WebhookEndpoint, array<string, string>}
     */
    public function endpointFor(IntakeCase $case, EndpointMode $mode, string $slug): array
    {
        $endpoint = $this->endpoint($slug, $case->sourceType(), $case->secret(), $mode, $case->endpointFields());
        $routes = [];
        foreach ($case->routes() as $route) {
            $routes[$route['name']] = $this->store->route($endpoint, $route['name'], $route['eventType'], $route['filters'], $route['priority'], $route['active'])->getId()->toRfc4122();
        }

        return [$endpoint, $routes];
    }

    /**
     * The intake alone (no hand-off); $classifierAvailable chooses the
     * intake, null the one of the constructor.
     *
     * @param array<string, string> $headers
     */
    public function receive(string $slug, array $headers, string $body, ?string $pathSecret = null, string $ip = '127.0.0.1', ?bool $classifierAvailable = null): IntakeOutcome
    {
        $request = Request::create('/webhook/'.$slug, 'POST', server: ['REMOTE_ADDR' => $ip], content: $body);
        foreach ($headers as $name => $value) {
            $request->headers->set($name, $value);
        }

        $intake = null === $classifierAvailable ? $this->intake : $this->intakes[$classifierAvailable ? 1 : 0];

        return $intake->receive($request, $slug, $pathSecret);
    }

    /**
     * The intake and the hand-off of its accepted deliveries, as the HTTP
     * path runs them.
     *
     * @param array<string, string> $headers
     */
    public function deliver(string $slug, array $headers, string $body, ?string $pathSecret = null, string $ip = '127.0.0.1', ?bool $classifierAvailable = null): IntakeOutcome
    {
        $outcome = $this->receive($slug, $headers, $body, $pathSecret, $ip, $classifierAvailable);
        $this->handOff->handOff($outcome->accepted);

        return $outcome;
    }

    /**
     * The row of an event.
     *
     * @return array<string, mixed>
     */
    public function row(Uuid|string $eventId): array
    {
        $id = $eventId instanceof Uuid ? $eventId->toRfc4122() : $eventId;
        Assert::assertArrayHasKey($id, $this->store->rows, 'No event row '.$id);

        return $this->store->rows[$id];
    }

    /**
     * Runs a case in a mode on a fresh endpoint and asserts the HTTP status,
     * the one event row (status, reason, route, raw payload, stored filter
     * attributes) or none, the number of writes, the hand-over (exactly
     * once, payload unchanged) or none, the start and classify messages;
     * then sends the same request again and asserts that the duplicate
     * writes nothing, hands nothing over and dispatches nothing.
     */
    public function check(IntakeCase $case, EndpointMode $mode, string $label = ''): void
    {
        $label = '' === $label ? $mode->value : $label.' ['.$mode->value.']';
        $expected = $case->expectation($mode);
        $slug = 'case-'.$mode->value.'-'.bin2hex(random_bytes(4));
        [$endpoint, $routes] = $this->endpointFor($case, $mode, $slug);
        $before = \count($this->bus->startEventIds());
        $beforeClassify = \count($this->bus->classifyEventIds());

        $outcome = $this->deliver($slug, $case->headers, $case->body, $case->pathSecret, classifierAvailable: $case->classifierAvailable);
        $started = \array_slice($this->bus->startEventIds(), $before);
        $classified = \array_slice($this->bus->classifyEventIds(), $beforeClassify);

        Assert::assertSame($expected->httpStatus, $outcome->statusCode(), $label.': HTTP status');
        if (202 === $expected->httpStatus) {
            Assert::assertSame('{"status":"accepted"}', $outcome->toResponse()->getContent(), $label);
        }
        $rows = $this->store->rowsOf($endpoint);
        $delivered = RecordingDeliveryHandler::deliveriesOf($slug);
        if (null === $expected->status) {
            Assert::assertSame([], $rows, $label.': no event row');
            Assert::assertSame([], $delivered, $label.': nothing handed over');
            Assert::assertSame([], $started, $label.': no start message');
            Assert::assertSame([], $classified, $label.': no classify message');

            return;
        }

        Assert::assertCount(1, $rows, $label.': one event row');
        $row = $rows[0];
        Assert::assertSame($expected->status, $row['status'], $label.': status');
        Assert::assertSame($expected->reason, $row['reason'], $label.': reason');
        Assert::assertSame(null === $expected->route ? null : ($routes[$expected->route] ?? 'unknown route '.$expected->route), $row['route'] ?? null, $label.': route');
        Assert::assertSame($case->body, $row['payload'], $label.': raw payload');
        Assert::assertCount($expected->writes(), $this->store->writesOf((string) $row['id']), $label.': writes');
        // Exactly one start message for a routed event, with its id only.
        Assert::assertSame(WebhookEvent::STATUS_ROUTED === $expected->status ? [(string) $row['id']] : [], $started, $label.': start message');
        // A route chosen here is always chosen by a rule.
        Assert::assertSame(null === $expected->route ? null : WebhookEvent::ROUTE_ORIGIN_RULE, $row['route_origin'] ?? null, $label.': route origin');
        // Exactly one classify message for a classifying event, with its id only.
        Assert::assertSame(WebhookEvent::STATUS_CLASSIFYING === $expected->status ? [(string) $row['id']] : [], $classified, $label.': classify message');
        $attributes = $row['attributes'] ?? null;
        if (EndpointMode::Handler === $mode) {
            Assert::assertNull($attributes, $label.': no attributes in mode handler');
        } elseif (null !== $expected->attributes) {
            Assert::assertSame(self::sorted($expected->attributes), \is_array($attributes) ? self::sorted($attributes) : $attributes, $label.': stored attributes');
        }

        if ($expected->handedOver) {
            Assert::assertCount(1, $delivered, $label.': handed over once');
            Assert::assertSame((string) $row['id'], $delivered[0]->eventId->toRfc4122(), $label);
            Assert::assertSame(self::decoded($case->body), $delivered[0]->event->getPayload(), $label.': payload unchanged');
        } else {
            Assert::assertSame([], $delivered, $label.': nothing handed over');
        }

        // The same request again: a duplicate, nothing written, nothing handed
        // over, no start message.
        $writes = \count($this->store->writes);
        $messages = \count($this->bus->messages);
        $again = $this->deliver($slug, $case->headers, $case->body, $case->pathSecret, classifierAvailable: $case->classifierAvailable);
        Assert::assertSame(202, $again->statusCode(), $label.': duplicate');
        Assert::assertCount(1, $this->store->rowsOf($endpoint), $label.': duplicate, no second row');
        Assert::assertCount($writes, $this->store->writes, $label.': duplicate, no write');
        Assert::assertCount($expected->handedOver ? 1 : 0, RecordingDeliveryHandler::deliveriesOf($slug), $label.': duplicate, no second hand-over');
        Assert::assertTrue($again->events[0]->isDuplicate(), $label.': duplicate disposition');
        Assert::assertCount($messages, $this->bus->messages, $label.': duplicate, no start or classify message');
    }

    /**
     * Attributes sorted by name, for a comparison regardless of key order.
     *
     * @param array<mixed> $attributes
     *
     * @return array<mixed>
     */
    public static function sorted(array $attributes): array
    {
        ksort($attributes);

        return $attributes;
    }

    /**
     * The body as the adapters decode it.
     *
     * @return array<mixed>
     */
    public static function decoded(string $body): array
    {
        try {
            $decoded = json_decode($body, true, 512, \JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return [];
        }

        return \is_array($decoded) ? $decoded : [];
    }
}

// - revised 2026-12-03 (GitLab adapter registered)
// - revised 2026-12-03 (Basecamp 4 adapter registered)
// - revised 2026-12-05 (recording message bus, start message per routed event in check())
// - revised 2026-12-08 (classifier fallback: intake with and without classifier, classifier limiter, shared travelling limiter storage, classify messages and stored attributes in check())
