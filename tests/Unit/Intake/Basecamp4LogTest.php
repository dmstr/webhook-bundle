<?php

// file generated with AI assistance: Claude Code - 2026-12-03 23:05:00 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\Tests\Unit\Intake;

use Dmstr\Webhook\Adapter\AbstractWebhookParser;
use Dmstr\Webhook\Adapter\Basecamp4Parser;
use Dmstr\Webhook\Adapter\VerificationStrategy;
use Dmstr\Webhook\Adapter\WebhookAdapterInterface;
use Dmstr\Webhook\Adapter\WebhookAdapterRegistry;
use Dmstr\Webhook\Adapter\WebhookRemoteEvent;
use Dmstr\Webhook\Entity\WebhookEndpoint;
use Dmstr\Webhook\Entity\WebhookEvent;
use Dmstr\Webhook\Intake\AcceptedDelivery;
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
use Dmstr\Webhook\Model\EndpointMode;
use Dmstr\Webhook\Routing\EventRouter;
use Dmstr\Webhook\Routing\RouteMatcher;
use Dmstr\Webhook\Tests\Support\InMemoryWebhookStore;
use Dmstr\Webhook\Tests\Support\RecordingDeliveryHandler;
use Dmstr\Webhook\Tests\Support\RecordingMessageBus;
use Monolog\Formatter\LineFormatter;
use Monolog\Formatter\NormalizerFormatter;
use Monolog\Handler\TestHandler;
use Monolog\Level;
use Monolog\Logger;
use Monolog\LogRecord;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\ServiceLocator;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\RateLimiter\Storage\InMemoryStorage;
use Symfony\Component\RemoteEvent\RemoteEvent;

/**
 * Basecamp 4 deliveries through the real intake and the real
 * {@see Basecamp4Parser}, with the log channel `webhook` as a Monolog
 * {@see TestHandler} on a logger WITHOUT any processor: the
 * {@see \Dmstr\Webhook\Log\WebhookSecretRedactionProcessor} is not in the
 * path, so these tests fail if the intake, the hand-off or the adapter
 * itself writes the secret path segment, the request path or any text of
 * the payload into a log record. The masking of the processor is covered
 * by its own tests; here it must not be needed.
 *
 * The intake is assembled from the same building blocks as
 * {@see \Dmstr\Webhook\Tests\Support\IntakeHarness}, whose logger has the
 * processor built in. Every record is checked raw: message, context and
 * extra recursively, exceptions with message, previous and trace, requests
 * with their string form and URI, and the record as Monolog's normalizer
 * and line formatter render it. {@see self::testDetectorFlagsALeakingAdapter()}
 * proves that the detector bites.
 */
final class Basecamp4LogTest extends TestCase
{
    private const string SLUG_PREFIX = 'bc4-log-';
    private const string LEAKY_SOURCE = 'test_leaky_path_secret';
    private const int CREATOR_ID = 1049715913;
    private const string REQUEST_ID = 'req-bc4-log-0001';

    /** Distinctive texts of the payload; none may reach a log record. */
    private const array PAYLOAD_MARKERS = [
        'title' => 'TitleMarkerQx71 quarterly kickoff',
        'content' => 'ContentMarkerQx72 agenda for the kickoff',
        'details' => 'DetailsMarkerQx73 moved from draft',
        'bucket name' => 'BucketNameMarkerQx74 Example Project',
        'creator name' => 'CreatorNameMarkerQx75 Jane Example',
        'creator e-mail' => 'creator.marker.qx76@example.com',
        'recording creator name' => 'RecordingCreatorMarkerQx77 John Example',
    ];

    private InMemoryWebhookStore $store;
    private TestHandler $log;
    private Logger $logger;
    private WebhookIntake $intake;
    private DeliveryHandOff $handOff;
    private string $secret;
    private string $wrongSecret;

    /** @var list<DeliveryHandlerInterface> handlers after the recording one */
    private array $extraHandlers = [];

    protected function setUp(): void
    {
        // Path-safe, random-looking and distinctive.
        $this->secret = 'bc4Sec_'.bin2hex(random_bytes(10)).'-Zq.9~';
        $this->wrongSecret = 'bc4Bad_'.bin2hex(random_bytes(10)).'-Wx.7~';
        $this->build();
    }

    /** @return iterable<string, array{EndpointMode}> */
    public static function modes(): iterable
    {
        yield 'process' => [EndpointMode::Process];
        yield 'handler' => [EndpointMode::Handler];
    }

    #[DataProvider('modes')]
    public function testAcceptedDelivery(EndpointMode $mode): void
    {
        $slug = $this->endpointWithRoute($mode);

        $outcome = $this->deliver($slug, self::body(), $this->secret);

        self::assertSame(202, $outcome->statusCode());
        $row = $this->onlyRow($slug);
        self::assertSame(self::body(), $row['payload'], 'the payload passed the intake');
        self::assertSame('basecamp4.message_created', $row['type']);
        if (EndpointMode::Process === $mode) {
            self::assertSame(WebhookEvent::STATUS_ROUTED, $row['status']);
            self::assertNull($row['reason']);
            self::assertSame([], RecordingDeliveryHandler::deliveriesOf($slug));
            $this->assertRecords([['INFO', WebhookIntake::DECISION_MESSAGE, 'routed', null]]);
        } else {
            self::assertSame(WebhookEvent::STATUS_RECEIVED, $row['status']);
            self::assertCount(1, RecordingDeliveryHandler::deliveriesOf($slug));
            // The mode handler writes no line for an accepted delivery.
            $this->assertRecords([]);
        }
        $this->assertNoLeak();
    }

    #[DataProvider('modes')]
    public function testDuplicateDelivery(EndpointMode $mode): void
    {
        $slug = $this->endpointWithRoute($mode);

        $this->deliver($slug, self::body(), $this->secret);
        $records = \count($this->log->getRecords());
        $again = $this->deliver($slug, self::body(), $this->secret);

        self::assertSame(202, $again->statusCode());
        self::assertTrue($again->events[0]->isDuplicate());
        self::assertCount(1, $this->rows($slug));
        self::assertCount(EndpointMode::Handler === $mode ? 1 : 0, RecordingDeliveryHandler::deliveriesOf($slug));
        self::assertCount($records, $this->log->getRecords(), 'a duplicate writes no line');
        $this->assertNoLeak();
    }

    #[DataProvider('modes')]
    public function testWrongSecretIsRejected(EndpointMode $mode): void
    {
        $slug = $this->endpointWithRoute($mode);

        $outcome = $this->deliver($slug, self::body(), $this->wrongSecret);

        self::assertSame(401, $outcome->statusCode());
        self::assertSame([], $this->rows($slug));
        $this->assertRecords([['WARNING', WebhookIntake::REJECTION_MESSAGE, null, 'verification_failed']]);
        $this->assertNoLeak();
    }

    #[DataProvider('modes')]
    public function testMissingSecretSegmentIsRejected(EndpointMode $mode): void
    {
        $slug = $this->endpointWithRoute($mode);

        $outcome = $this->deliver($slug, self::body(), null);

        self::assertSame(401, $outcome->statusCode());
        self::assertSame([], $this->rows($slug));
        $this->assertRecords([['WARNING', WebhookIntake::REJECTION_MESSAGE, null, 'verification_failed']]);
        $this->assertNoLeak();
    }

    public function testUnknownSlugWithSecretInThePath(): void
    {
        $outcome = $this->deliver(self::SLUG_PREFIX.'no-such-hook', self::body(), $this->secret);

        self::assertSame(404, $outcome->statusCode());
        self::assertSame([], $this->store->rows);
        $this->assertRecords([['WARNING', WebhookIntake::REJECTION_MESSAGE, null, 'unknown_endpoint']]);
        $this->assertNoLeak();
    }

    #[DataProvider('modes')]
    public function testDeliveryOfTheEndpointsOwnIdentity(EndpointMode $mode): void
    {
        $slug = $this->endpointWithRoute($mode, ['actorId' => (string) self::CREATOR_ID]);

        $outcome = $this->deliver($slug, self::body(), $this->secret);

        self::assertSame(202, $outcome->statusCode());
        $row = $this->onlyRow($slug);
        self::assertSame(WebhookEvent::STATUS_IGNORED, $row['status']);
        self::assertSame('own_actor', $row['reason']);
        self::assertSame([], RecordingDeliveryHandler::deliveriesOf($slug));
        $this->assertRecords([['INFO', WebhookIntake::DECISION_MESSAGE, 'ignored', 'own_actor']]);
        $this->assertNoLeak();
    }

    #[DataProvider('modes')]
    public function testActorNotAllowed(EndpointMode $mode): void
    {
        $slug = $this->endpointWithRoute($mode, ['allowedActorIds' => ['42']]);

        $outcome = $this->deliver($slug, self::body(), $this->secret);

        self::assertSame(202, $outcome->statusCode());
        $this->assertDecision($slug, $mode, 'actor_not_allowed');
        $this->assertNoLeak();
    }

    #[DataProvider('modes')]
    public function testBodyWithoutIdAndKind(EndpointMode $mode): void
    {
        $slug = $this->endpointWithRoute($mode);
        $payload = self::payload();
        unset($payload['id'], $payload['kind']);
        $body = json_encode($payload, \JSON_THROW_ON_ERROR);

        $outcome = $this->deliver($slug, $body, $this->secret);

        self::assertSame(202, $outcome->statusCode());
        $row = $this->assertDecision($slug, $mode, 'no_route');
        self::assertSame(Basecamp4Parser::TYPE_UNKNOWN, $row['type']);
        self::assertSame($body, $row['payload']);
        $this->assertNoLeak();
    }

    #[DataProvider('modes')]
    public function testBodyThatIsNotJson(EndpointMode $mode): void
    {
        $slug = $this->endpointWithRoute($mode);
        $body = 'kind=message_created&title='.self::PAYLOAD_MARKERS['title'].'&content='.self::PAYLOAD_MARKERS['content'].'&creator='.self::PAYLOAD_MARKERS['creator e-mail'];

        $outcome = $this->deliver($slug, $body, $this->secret);

        self::assertSame(202, $outcome->statusCode());
        // No creator: no actor, which the mode process does not allow.
        $row = $this->assertDecision($slug, $mode, 'actor_not_allowed');
        self::assertSame(Basecamp4Parser::TYPE_UNKNOWN, $row['type']);
        self::assertSame($body, $row['payload']);
        $this->assertNoLeak();
    }

    public function testThrowingDeliveryHandlerLogsNeitherSecretNorPayload(): void
    {
        $this->extraHandlers = [new class($this->secret) implements DeliveryHandlerInterface {
            public function __construct(private readonly string $secret)
            {
            }

            public function handle(AcceptedDelivery $delivery): void
            {
                $payload = $delivery->event->getPayload();
                throw new \RuntimeException('handler failed for /webhook/'.$delivery->endpoint->getSlug().'/'.$this->secret.': '.json_encode($payload));
            }
        }];
        $this->build();
        $slug = $this->endpointWithRoute(EndpointMode::Handler);

        $outcome = $this->deliver($slug, self::body(), $this->secret);

        self::assertSame(202, $outcome->statusCode());
        $row = $this->onlyRow($slug);
        self::assertSame(WebhookEvent::STATUS_FAILED, $row['status']);
        self::assertSame(DeliveryHandOff::FAILED_REASON_PREFIX.'RuntimeException', $row['reason']);
        $records = $this->log->getRecords();
        self::assertCount(1, $records);
        self::assertSame(Level::Error, $records[0]->level);
        self::assertSame(['event_id', 'exception_class', 'handler', 'slug'], self::keys($records[0]->context));
        $this->assertNoLeak();
    }

    /**
     * The self-check: a path secret adapter that logs the secret, the
     * request path, the request object and an exception with payload text
     * through the same recording logger. The detector must flag each of
     * its records, so a green run of the cases above means something.
     */
    public function testDetectorFlagsALeakingAdapter(): void
    {
        $slug = self::SLUG_PREFIX.'leaky';
        $this->endpoint($slug, EndpointMode::Handler, [], self::LEAKY_SOURCE);

        $outcome = $this->deliver($slug, self::body(), $this->secret);

        self::assertSame(202, $outcome->statusCode(), 'the leaking adapter verified the path secret');
        $records = $this->log->getRecords();
        self::assertCount(5, $records);
        $expected = [
            ['secret'],
            ['secret', 'secret (URL-encoded)'],
            ['secret', 'secret (URL-encoded)', 'title', 'content', 'creator e-mail'],
            ['title'],
            ['details'],
        ];
        foreach ($records as $i => $record) {
            $found = $this->leaks($record);
            foreach ($expected[$i] as $label) {
                self::assertContains($label, $found, 'record '.$i.' ('.$record->message.') not flagged for '.$label);
            }
        }

        // A wrong secret presented to the leaking adapter is flagged as well.
        $this->log->reset();
        $this->deliver($slug, self::body(), $this->wrongSecret);
        $flagged = array_merge(...array_map($this->leaks(...), $this->log->getRecords()));
        self::assertContains('wrong secret', $flagged);

        // And a value in `extra`, which no processor of this logger fills.
        $record = new LogRecord(new \DateTimeImmutable(), 'webhook', Level::Info, 'Clean message.', [], ['nested' => ['uri' => '/webhook/x/'.rawurlencode($this->secret)]]);
        self::assertContains('secret (URL-encoded)', $this->leaks($record));

        // A clean record is not flagged.
        self::assertSame([], $this->leaks(new LogRecord(new \DateTimeImmutable(), 'webhook', Level::Info, 'Webhook event {status}.', ['slug' => $slug, 'type' => 'basecamp4.message_created'])));
    }

    private function build(): void
    {
        RecordingDeliveryHandler::reset();
        $this->store = new InMemoryWebhookStore();
        $entityManager = $this->store->entityManager($this);
        $this->log = new TestHandler();
        // Deliberately no processor: the records are checked as written.
        $this->logger = new Logger('webhook', [$this->log]);
        self::assertSame([], $this->logger->getProcessors());

        $logger = $this->logger;
        $events = new EventStore($entityManager);
        $transition = new EventStatusTransition($events);
        $this->intake = new WebhookIntake(
            $entityManager,
            new WebhookAdapterRegistry(new ServiceLocator([
                Basecamp4Parser::SOURCE => static fn (): Basecamp4Parser => new Basecamp4Parser(),
                self::LEAKY_SOURCE => static fn (): WebhookAdapterInterface => self::leakingAdapter($logger),
            ])),
            $this->store->secrets,
            new IpAllowlistMatcher(),
            new EndpointRateLimiter(new SlidingWindowLimiter(new InMemoryStorage())),
            $events,
            new EventFilter(),
            new ActorRateLimiter(new SlidingWindowLimiter(new InMemoryStorage())),
            new ClassifierRateLimiter(new SlidingWindowLimiter(new InMemoryStorage())),
            new EventRouter($entityManager, new RouteMatcher()),
            new RecordingMessageBus(),
            $this->logger,
            1048576,
            60,
        );
        $this->handOff = new DeliveryHandOff([new RecordingDeliveryHandler($transition), ...$this->extraHandlers], $transition, $this->logger);
    }

    /**
     * A path secret adapter that leaks on purpose, built on the same base
     * and check as {@see Basecamp4Parser}.
     */
    private static function leakingAdapter(LoggerInterface $logger): WebhookAdapterInterface
    {
        return new class($logger) extends AbstractWebhookParser {
            public function __construct(private readonly LoggerInterface $logger)
            {
            }

            public function verificationStrategy(): VerificationStrategy
            {
                return VerificationStrategy::PathSecret;
            }

            protected function doParse(Request $request, #[\SensitiveParameter] string $secret): RemoteEvent
            {
                $presented = $request->attributes->get(WebhookIntake::PATH_SECRET_ATTRIBUTE);
                $this->logger->debug('Presented path secret {presented}.', ['presented' => $presented]);
                $this->logger->info('Delivery to {uri}.', ['uri' => $request->getUri()]);
                $this->logger->notice('Delivery received.', ['request' => $request]);
                $payload = self::jsonPayload($request);
                $title = \is_array($payload['recording'] ?? null) ? (string) ($payload['recording']['title'] ?? '') : '';
                $this->logger->warning('Parse problem.', ['exception' => new \RuntimeException('outer', 0, new \LogicException('bad title '.$title))]);
                $this->logger->error('Details: '.json_encode($payload['details'] ?? null));

                self::verifyPathSecret($request, $secret);

                return new WebhookRemoteEvent('leaky.event', 'leaky:'.self::bodyHash($request), $payload);
            }
        };
    }

    /**
     * An endpoint of the source `basecamp4` (or another) with a route for
     * `basecamp4.message_created` and the creator on the allowlist, unless
     * `$config` says otherwise.
     *
     * @param array<string, mixed> $config
     */
    private function endpointWithRoute(EndpointMode $mode, array $config = []): string
    {
        $slug = self::SLUG_PREFIX.$mode->value.'-'.bin2hex(random_bytes(4));
        $endpoint = $this->endpoint($slug, $mode, $config + ['allowedActorIds' => [(string) self::CREATOR_ID]]);
        $this->store->route($endpoint, 'messages', 'basecamp4.message_created');

        return $slug;
    }

    /** @param array<string, mixed> $config */
    private function endpoint(string $slug, EndpointMode $mode, array $config = [], string $source = Basecamp4Parser::SOURCE): WebhookEndpoint
    {
        $endpoint = new WebhookEndpoint()->setSlug($slug)->setSourceType($source)->setMode($mode->value)->setSecret($this->secret);
        foreach ($config as $field => $value) {
            $endpoint->{'set'.ucfirst($field)}($value);
        }
        $this->store->secrets->storeNewSecret($endpoint);

        return $this->store->add($endpoint);
    }

    /**
     * The intake and the hand-off, as the HTTP path runs them, with the
     * request path the controller receives: `/webhook/<slug>/<secret>`.
     */
    private function deliver(string $slug, string $body, ?string $pathSecret): IntakeOutcome
    {
        $path = '/webhook/'.$slug.(null === $pathSecret ? '' : '/'.rawurlencode($pathSecret));
        $request = Request::create('https://hooks.example.com'.$path, 'POST', server: [
            'REMOTE_ADDR' => '127.0.0.1',
            'CONTENT_TYPE' => 'application/json',
            'HTTP_USER_AGENT' => 'Basecamp3 Webhook',
            'HTTP_X_REQUEST_ID' => self::REQUEST_ID,
        ], content: $body);

        $outcome = $this->intake->receive($request, $slug, $pathSecret);
        $this->handOff->handOff($outcome->accepted);

        return $outcome;
    }

    /**
     * The row of the one event of the endpoint in the mode, decided with
     * the reason in the mode `process` and received and handed over in
     * the mode `handler`, which has no actor filter and no routing.
     *
     * @return array<string, mixed>
     */
    private function assertDecision(string $slug, EndpointMode $mode, string $processReason): array
    {
        $row = $this->onlyRow($slug);
        if (EndpointMode::Process === $mode) {
            self::assertSame(WebhookEvent::STATUS_IGNORED, $row['status']);
            self::assertSame($processReason, $row['reason']);
            self::assertSame([], RecordingDeliveryHandler::deliveriesOf($slug));
            $this->assertRecords([['INFO', WebhookIntake::DECISION_MESSAGE, 'ignored', $processReason]]);
        } else {
            self::assertSame(WebhookEvent::STATUS_RECEIVED, $row['status']);
            self::assertNull($row['reason']);
            self::assertCount(1, RecordingDeliveryHandler::deliveriesOf($slug));
            $this->assertRecords([]);
        }

        return $row;
    }

    /**
     * The records of the channel: level, message, status (decision lines)
     * and reason, with the context keys the intake documents.
     *
     * @param list<array{string, string, ?string, ?string}> $expected
     */
    private function assertRecords(array $expected): void
    {
        $records = $this->log->getRecords();
        self::assertCount(\count($expected), $records);
        foreach ($expected as $i => [$level, $message, $status, $reason]) {
            $record = $records[$i];
            self::assertSame('webhook', $record->channel);
            self::assertSame($level, $record->level->getName());
            self::assertSame($message, $record->message);
            self::assertSame([], $record->extra);
            if (WebhookIntake::DECISION_MESSAGE === $message) {
                self::assertSame(['delivery_id', 'event_id', 'reason', 'route', 'slug', 'status', 'type'], self::keys($record->context));
                self::assertSame($status, $record->context['status']);
            } else {
                self::assertSame(['delivery_id', 'ip', 'reason', 'slug'], self::keys($record->context));
            }
            self::assertSame($reason, $record->context['reason']);
            self::assertSame(self::REQUEST_ID, $record->context['delivery_id']);
        }
    }

    /** No record of the channel contains any needle. */
    private function assertNoLeak(): void
    {
        foreach ($this->log->getRecords() as $i => $record) {
            self::assertSame([], $this->leaks($record), 'record '.$i.' ('.$record->message.') leaks');
        }
    }

    /**
     * The labels of the needles found in a raw record: message, context and
     * extra walked recursively, plus the record as the normalizer and the
     * line formatter (with stack traces) render it.
     *
     * @return list<string>
     */
    private function leaks(LogRecord $record): array
    {
        $haystack = implode("\n", [
            $record->message,
            self::text($record->context),
            self::text($record->extra),
            (string) json_encode(new NormalizerFormatter()->format($record), \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE | \JSON_PARTIAL_OUTPUT_ON_ERROR),
            new LineFormatter(null, null, true, true, true)->format($record),
        ]);

        $needles = [
            'secret' => $this->secret,
            'secret (URL-encoded)' => rawurlencode($this->secret),
            'secret (start)' => substr($this->secret, 0, 16),
            'wrong secret' => $this->wrongSecret,
            'wrong secret (URL-encoded)' => rawurlencode($this->wrongSecret),
        ] + self::PAYLOAD_MARKERS;

        $found = [];
        foreach ($needles as $label => $needle) {
            if (str_contains($haystack, $needle) || str_contains($haystack, trim(json_encode($needle, \JSON_THROW_ON_ERROR), '"'))) {
                $found[] = $label;
            }
        }

        return $found;
    }

    /** A value and everything inside it as text. */
    private static function text(mixed $value, int $depth = 0): string
    {
        if ($depth > 20) {
            return '';
        }
        if (null === $value || \is_scalar($value)) {
            return var_export($value, true);
        }
        if (\is_array($value)) {
            $parts = [];
            foreach ($value as $key => $item) {
                $parts[] = $key.' => '.self::text($item, $depth + 1);
            }

            return implode("\n", $parts);
        }
        if ($value instanceof \Throwable) {
            return implode("\n", [$value::class, $value->getMessage(), $value->getFile(), $value->getTraceAsString(), self::text($value->getPrevious(), $depth + 1)]);
        }
        if ($value instanceof Request) {
            return implode("\n", [(string) $value, $value->getUri(), $value->getRequestUri(), $value->getPathInfo(), self::text($value->attributes->all(), $depth + 1)]);
        }
        if ($value instanceof \Stringable) {
            return (string) $value;
        }
        if ($value instanceof \UnitEnum) {
            return $value->name;
        }

        return print_r($value, true);
    }

    /**
     * @param array<string, mixed> $context
     *
     * @return list<string>
     */
    private static function keys(array $context): array
    {
        $keys = array_map('strval', array_keys($context));
        sort($keys);

        return $keys;
    }

    /** @return list<array<string, mixed>> */
    private function rows(string $slug): array
    {
        foreach ($this->store->endpoints as $endpoint) {
            if ($endpoint->getSlug() === $slug) {
                return $this->store->rowsOf($endpoint);
            }
        }
        self::fail('No endpoint '.$slug);
    }

    /** @return array<string, mixed> */
    private function onlyRow(string $slug): array
    {
        $rows = $this->rows($slug);
        self::assertCount(1, $rows);

        return $rows[0];
    }

    private static function body(): string
    {
        return json_encode(self::payload(), \JSON_THROW_ON_ERROR);
    }

    /**
     * A `message_created` delivery in the documented shape, invented values.
     *
     * @return array<string, mixed>
     */
    private static function payload(): array
    {
        return [
            'id' => 9007199254741001,
            'kind' => 'message_created',
            'details' => ['notified_recipient_ids' => [1049715914], 'note' => self::PAYLOAD_MARKERS['details']],
            'created_at' => '2026-01-01T10:00:00.000Z',
            'recording' => [
                'id' => 9007199254741002,
                'status' => 'active',
                'type' => 'Message',
                'title' => self::PAYLOAD_MARKERS['title'],
                'content' => '<div>'.self::PAYLOAD_MARKERS['content'].'</div>',
                'url' => 'https://basecamp.example.com/99999999/buckets/7000001/messages/9007199254741002.json',
                'app_url' => 'https://basecamp.example.com/99999999/buckets/7000001/messages/9007199254741002',
                'bucket' => ['id' => 7000001, 'name' => self::PAYLOAD_MARKERS['bucket name'], 'type' => 'Project'],
                'creator' => ['id' => 1049715915, 'name' => self::PAYLOAD_MARKERS['recording creator name'], 'email_address' => 'recording.creator@example.com'],
            ],
            'creator' => [
                'id' => self::CREATOR_ID,
                'name' => self::PAYLOAD_MARKERS['creator name'],
                'email_address' => self::PAYLOAD_MARKERS['creator e-mail'],
                'personable_type' => 'User',
                'title' => 'Example role',
                'company' => ['id' => 1033447817, 'name' => 'Example Company'],
            ],
        ];
    }
}

// - revised 2026-12-08 (classifier rate limiter of the intake)
