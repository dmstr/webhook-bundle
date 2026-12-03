<?php

// file generated with AI assistance: Claude Code - 2026-11-30 21:46:11 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\Tests\Unit\Intake;

use Dmstr\ApiPlatformUtils\Service\CredentialEncryption;
use Dmstr\Webhook\Adapter\PassthroughParser;
use Dmstr\Webhook\Adapter\PassthroughPathParser;
use Dmstr\Webhook\Adapter\StandardWebhooksParser;
use Dmstr\Webhook\Adapter\WebhookAdapterRegistry;
use Dmstr\Webhook\Entity\WebhookEndpoint;
use Dmstr\Webhook\Entity\WebhookEvent;
use Dmstr\Webhook\Intake\AcceptedDelivery;
use Dmstr\Webhook\Intake\DeliveryHandlerInterface;
use Dmstr\Webhook\Intake\DeliveryHandOff;
use Dmstr\Webhook\Intake\EndpointRateLimiter;
use Dmstr\Webhook\Intake\EventStore;
use Dmstr\Webhook\Intake\IntakeOutcome;
use Dmstr\Webhook\Intake\IpAllowlistMatcher;
use Dmstr\Webhook\Intake\SlidingWindowLimiter;
use Dmstr\Webhook\Intake\WebhookIntake;
use Dmstr\Webhook\Log\WebhookSecretRedactionProcessor;
use Dmstr\Webhook\Model\EndpointMode;
use Dmstr\Webhook\Secret\WebhookEndpointSecrets;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Driver\Exception as DriverException;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\EntityRepository;
use Monolog\Formatter\LineFormatter;
use Monolog\Handler\TestHandler;
use Monolog\Logger;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\DependencyInjection\ServiceLocator;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\RateLimiter\Storage\InMemoryStorage;

/**
 * The intake service without kernel and database: the entity manager,
 * its repository and the DBAL connection are stubs that record the
 * inserts, the log channel is a Monolog TestHandler behind the redaction
 * processor. Covers the fixed check order, the identical 404, the IP
 * allowlist behind a trusted proxy, body cap, rate limit (per endpoint,
 * limit change, only after the IP check), every verification strategy,
 * storing and duplicates, the one rejection line per rejected delivery
 * and the hand-off. The Standard Webhooks adapter runs on a frozen
 * {@see MockClock}, and every signature is built with its time, so the
 * replay cases do not depend on the run time. The same behaviour against the database is
 * {@see \Dmstr\Webhook\Tests\Integration\Intake\WebhookIntakeTest} (group `database`).
 */
final class WebhookIntakeUnitTest extends TestCase
{
    private const string TOKEN = 'intake-token-0123456789abcdefghijklmnop';
    private const string WHSEC = 'whsec_MfKQ9r8GKYqrTwjUPD8ILPZIo2LaLaSw';
    private const string BODY = '{"marker":"payload-must-not-be-logged"}';
    /** The frozen server time of the Standard Webhooks adapter. */
    private const string NOW = '2026-11-27 10:00:00 UTC';

    /** @var array<string, WebhookEndpoint> */
    private array $endpoints = [];
    /** @var list<array<string, mixed>> */
    private array $inserted = [];
    /** @var array<string, true> */
    private array $keys = [];
    private TestHandler $log;
    private WebhookEndpointSecrets $secrets;
    private WebhookIntake $intake;
    private MockClock $clock;

    /** @var array{list<string>, int} */
    private array $trusted;

    protected function setUp(): void
    {
        $this->trusted = [Request::getTrustedProxies(), Request::getTrustedHeaderSet()];
        Request::setTrustedProxies(['127.0.0.1'], Request::HEADER_X_FORWARDED_FOR);

        $this->secrets = new WebhookEndpointSecrets(new CredentialEncryption(random_bytes(\SODIUM_CRYPTO_SECRETBOX_KEYBYTES)));
        $this->log = new TestHandler();
        $this->clock = new MockClock(self::NOW);
        $clock = $this->clock;

        $repository = $this->createStub(EntityRepository::class);
        $repository->method('findOneBy')->willReturnCallback(fn (array $criteria): ?WebhookEndpoint => $this->endpoints[$criteria['slug']] ?? null);

        $connection = $this->createStub(Connection::class);
        $connection->method('insert')->willReturnCallback(function (string $table, array $row): int {
            self::assertSame(WebhookEvent::TABLE, $table);
            $key = $row['endpoint_id'].'|'.$row['dedupe_key'];
            if (isset($this->keys[$key])) {
                throw new UniqueConstraintViolationException($this->createStub(DriverException::class), null);
            }
            $this->keys[$key] = true;
            $this->inserted[] = $row;

            return 1;
        });

        $entityManager = $this->createStub(EntityManagerInterface::class);
        $entityManager->method('getRepository')->willReturn($repository);
        $entityManager->method('getConnection')->willReturn($connection);

        $this->intake = new WebhookIntake(
            $entityManager,
            new WebhookAdapterRegistry(new ServiceLocator([
                'passthrough' => static fn (): PassthroughParser => new PassthroughParser(),
                'passthrough_path' => static fn (): PassthroughPathParser => new PassthroughPathParser(),
                'standard_webhooks' => static fn (): StandardWebhooksParser => new StandardWebhooksParser($clock),
            ])),
            $this->secrets,
            new IpAllowlistMatcher(),
            new EndpointRateLimiter(new SlidingWindowLimiter(new InMemoryStorage())),
            new EventStore($entityManager),
            new Logger('webhook', [$this->log], [new WebhookSecretRedactionProcessor()]),
            1048576,
            60,
        );
    }

    protected function tearDown(): void
    {
        Request::setTrustedProxies(...$this->trusted);
    }

    public function testAcceptedDeliveryIsStoredOnce(): void
    {
        $endpoint = $this->endpoint('ok');

        $outcome = $this->receive('ok', ['X-Webhook-Token' => self::TOKEN]);

        self::assertSame(202, $outcome->statusCode());
        self::assertSame('{"status":"accepted"}', $outcome->toResponse()->getContent());
        self::assertCount(1, $this->inserted);
        $row = $this->inserted[0];
        self::assertEquals($endpoint->getId(), $row['endpoint_id']);
        self::assertSame('/webhook/ok', $row['source']);
        self::assertSame('webhook.passthrough', $row['type']);
        self::assertSame(hash('sha256', self::BODY), $row['dedupe_key']);
        self::assertSame(WebhookEvent::STATUS_RECEIVED, $row['status']);
        self::assertSame(self::BODY, $row['payload']);
        self::assertNull($row['event_time']);
        self::assertCount(1, $outcome->accepted);
        self::assertEquals($row['id'], $outcome->accepted[0]->eventId);
        self::assertSame([], $this->log->getRecords());
    }

    public function testDuplicateIsAcceptedWithTheSameResponseAndNoSecondRow(): void
    {
        $this->endpoint('dup');

        $first = $this->receive('dup', ['X-Webhook-Token' => self::TOKEN]);
        $second = $this->receive('dup', ['X-Webhook-Token' => self::TOKEN]);

        self::assertSame(202, $second->statusCode());
        self::assertSame($first->toResponse()->getContent(), $second->toResponse()->getContent());
        self::assertCount(1, $this->inserted);
        self::assertSame([], $second->accepted);
    }

    public function testUnknownInactiveAndDisabledEndpointsAnswerTheSame404(): void
    {
        $this->endpoint('inactive')->setActive(false);
        $this->endpoint('disabled-source', 'gitlab');

        $responses = [];
        foreach ([['unknown', null], ['unknown', 'some/thing'], ['inactive', null], ['inactive', self::TOKEN], ['disabled-source', null], ['Not A Slug!', null], [str_repeat('a', 101), null]] as [$slug, $secret]) {
            $outcome = $this->receive($slug, ['X-Webhook-Token' => self::TOKEN], self::BODY, $secret);
            self::assertSame(404, $outcome->statusCode());
            $responses[] = $outcome->toResponse()->getContent();
        }

        self::assertCount(1, array_unique($responses));
        self::assertSame([], $this->inserted);
        self::assertRejections(array_fill(0, 7, 'unknown_endpoint'));
    }

    public function testIpAllowlistBehindTheTrustedProxy(): void
    {
        $this->endpoint('ip')->setIpAllowlist(['192.0.2.0/24', '2001:db8::/32']);
        $headers = ['X-Webhook-Token' => self::TOKEN];

        self::assertSame(403, $this->receive('ip', $headers, self::BODY, null, '203.0.113.5')->statusCode());
        // A forged X-Forwarded-For from an untrusted peer is ignored.
        self::assertSame(403, $this->receive('ip', $headers + ['X-Forwarded-For' => '192.0.2.10'], self::BODY, null, '203.0.113.5')->statusCode());
        // From the trusted proxy the forwarded address counts.
        self::assertSame(202, $this->receive('ip', $headers + ['X-Forwarded-For' => '192.0.2.10'], '{"n":1}', null, '127.0.0.1')->statusCode());
        self::assertSame(202, $this->receive('ip', $headers, '{"n":2}', null, '2001:db8::5')->statusCode());
        self::assertSame(403, $this->receive('ip', $headers + ['X-Forwarded-For' => '2001:db9::1'], self::BODY, null, '127.0.0.1')->statusCode());

        self::assertCount(2, $this->inserted);
        self::assertRejections(['ip_not_allowed', 'ip_not_allowed', 'ip_not_allowed']);
        self::assertSame('203.0.113.5', $this->log->getRecords()[1]->context['ip']);
    }

    public function testBodyCap(): void
    {
        $this->endpoint('cap')->setBodyCap(16);
        $headers = ['X-Webhook-Token' => self::TOKEN];

        self::assertSame(413, $this->receive('cap', $headers, str_repeat('x', 17))->statusCode());
        self::assertSame(413, $this->receive('cap', $headers + ['Content-Length' => '100000'], 'x')->statusCode());
        self::assertSame(202, $this->receive('cap', $headers, str_repeat('x', 16))->statusCode());

        self::assertCount(1, $this->inserted);
        self::assertRejections(['body_too_large', 'body_too_large']);
    }

    public function testRateLimitPerEndpointWithLimitChange(): void
    {
        $limited = $this->endpoint('limited')->setRateLimit(2);
        $this->endpoint('other')->setRateLimit(2);
        $headers = ['X-Webhook-Token' => self::TOKEN];

        self::assertSame(202, $this->receive('limited', $headers, '{"n":1}')->statusCode());
        self::assertSame(202, $this->receive('limited', $headers, '{"n":1}')->statusCode());
        $limitedOutcome = $this->receive('limited', $headers, '{"n":2}');
        self::assertSame(429, $limitedOutcome->statusCode());
        self::assertNotNull($limitedOutcome->toResponse()->headers->get('Retry-After'));
        // Another endpoint has its own budget.
        self::assertSame(202, $this->receive('other', $headers, '{"n":3}')->statusCode());
        // A raised limit applies to the next delivery.
        $limited->setRateLimit(5);
        self::assertSame(202, $this->receive('limited', $headers, '{"n":4}')->statusCode());

        self::assertRejections(['rate_limited']);
    }

    public function testOnlyRequestsThatPassTheIpCheckConsumeTheLimit(): void
    {
        $this->endpoint('ip-limit')->setRateLimit(1)->setIpAllowlist(['192.0.2.0/24']);
        $headers = ['X-Webhook-Token' => self::TOKEN];

        for ($i = 0; $i < 3; ++$i) {
            self::assertSame(403, $this->receive('ip-limit', $headers, self::BODY, null, '203.0.113.9')->statusCode());
        }
        self::assertSame(202, $this->receive('ip-limit', $headers, self::BODY, null, '192.0.2.9')->statusCode());
    }

    public function testFailedVerificationsConsumeTheLimit(): void
    {
        $this->endpoint('flood')->setRateLimit(2);

        self::assertSame(401, $this->receive('flood', ['X-Webhook-Token' => 'wrong'])->statusCode());
        self::assertSame(401, $this->receive('flood', ['X-Webhook-Token' => 'wrong'])->statusCode());
        // Documented trade-off: the genuine delivery is now rate limited.
        self::assertSame(429, $this->receive('flood', ['X-Webhook-Token' => self::TOKEN])->statusCode());
    }

    public function testCheckOrder(): void
    {
        $this->endpoint('order')->setBodyCap(8)->setRateLimit(1)->setIpAllowlist(['192.0.2.0/24']);
        $bad = ['X-Webhook-Token' => 'wrong'];
        $big = str_repeat('x', 9);

        self::assertSame(404, $this->receive('order-unknown', $bad, $big, null, '203.0.113.1')->statusCode());
        self::assertSame(403, $this->receive('order', $bad, $big, null, '203.0.113.1')->statusCode());
        self::assertSame(413, $this->receive('order', $bad, $big, null, '192.0.2.1')->statusCode());
        self::assertSame(401, $this->receive('order', $bad, 'x', null, '192.0.2.1')->statusCode());
        self::assertSame(429, $this->receive('order', $bad, 'x', null, '192.0.2.1')->statusCode());

        self::assertRejections(['unknown_endpoint', 'ip_not_allowed', 'body_too_large', 'verification_failed', 'rate_limited']);
        self::assertSame([], $this->inserted);
    }

    /**
     * @return iterable<string, array{string, array<string, string>, string|null}>
     */
    public static function failedVerifications(): iterable
    {
        yield 'token: wrong header token' => ['passthrough', ['X-Webhook-Token' => 'wrong-token-0123456789abcdefghijklmnopq'], null];
        yield 'token: no header' => ['passthrough', [], null];
        yield 'token: right token plus a path segment' => ['passthrough', ['X-Webhook-Token' => self::TOKEN], self::TOKEN];
        yield 'token: secret only as path segment' => ['passthrough', [], self::TOKEN];
        yield 'path: wrong segment' => ['passthrough_path', [], 'wrong-path-secret-0123456789abcdefghijkl'];
        yield 'path: no segment, header token instead' => ['passthrough_path', ['X-Webhook-Token' => self::TOKEN], null];
        yield 'path: secret with a suffix' => ['passthrough_path', [], self::TOKEN.'/x'];
        yield 'standard webhooks: unsigned' => ['standard_webhooks', [], null];
        yield 'standard webhooks: path segment' => ['standard_webhooks', [], self::WHSEC];
    }

    /**
     * @param array<string, string> $headers
     */
    #[DataProvider('failedVerifications')]
    public function testFailedVerification(string $source, array $headers, ?string $pathSecret): void
    {
        $this->endpoint('verify', $source, 'standard_webhooks' === $source ? self::WHSEC : self::TOKEN);

        $outcome = $this->receive('verify', $headers + ['X-Request-Id' => 'req-1'], self::BODY, $pathSecret);

        self::assertSame(401, $outcome->statusCode());
        self::assertSame([], $this->inserted);
        self::assertRejections(['verification_failed']);
        self::assertSame('req-1', $this->log->getRecords()[0]->context['delivery_id']);
    }

    public function testPathStrategyAccepts(): void
    {
        $this->endpoint('path', 'passthrough_path');

        self::assertSame(202, $this->receive('path', [], self::BODY, self::TOKEN)->statusCode());
        self::assertSame('webhook.passthrough_path', $this->inserted[0]['type']);
    }

    public function testStandardWebhooksAcceptsAndDedupesByMessageId(): void
    {
        $this->endpoint('std', 'standard_webhooks', self::WHSEC);
        $body = '{"type":"invoice.paid","timestamp":"2026-11-27T10:00:00Z"}';

        foreach ([$body, $body.' '] as $sent) {
            $timestamp = $this->now();
            $outcome = $this->receive('std', [
                'webhook-id' => 'msg_42',
                'webhook-timestamp' => (string) $timestamp,
                'webhook-signature' => StandardWebhooksParser::sign(self::WHSEC, 'msg_42', $timestamp, $sent),
            ], $sent);
            self::assertSame(202, $outcome->statusCode());
        }

        self::assertCount(1, $this->inserted);
        self::assertSame('msg_42', $this->inserted[0]['dedupe_key']);
        self::assertSame('invoice.paid', $this->inserted[0]['type']);
        self::assertEquals(new \DateTimeImmutable('2026-11-27T10:00:00Z'), $this->inserted[0]['event_time']);
    }

    /**
     * @return iterable<string, array{int|string}>
     */
    public static function replayAttempts(): iterable
    {
        yield 'too old' => [-301];
        yield 'too new' => [301];
        yield 'malformed' => ['2026-11-27T10:00:00Z'];
    }

    #[DataProvider('replayAttempts')]
    public function testStandardWebhooksReplayWindowAndMalformedTimestamp(int|string $timestamp): void
    {
        $this->endpoint('replay', 'standard_webhooks', self::WHSEC);
        $signedAt = $this->now() + (\is_int($timestamp) ? $timestamp : 0);
        $sent = \is_int($timestamp) ? (string) $signedAt : $timestamp;

        $outcome = $this->receive('replay', [
            'webhook-id' => 'msg_r',
            'webhook-timestamp' => $sent,
            'webhook-signature' => StandardWebhooksParser::sign(self::WHSEC, 'msg_r', $signedAt, self::BODY),
        ]);

        self::assertSame(401, $outcome->statusCode());
        self::assertSame([], $this->inserted);
        self::assertRejections(['verification_failed']);
        self::assertSame('msg_r', $this->log->getRecords()[0]->context['delivery_id']);
    }

    /**
     * The window is inclusive to the second: 300 s before or after the
     * frozen server time is accepted, 301 s is not.
     */
    public function testStandardWebhooksReplayWindowBoundary(): void
    {
        $this->endpoint('window', 'standard_webhooks', self::WHSEC);
        $expected = [-301 => 401, -300 => 202, 300 => 202, 301 => 401];

        foreach ($expected as $offset => $status) {
            $timestamp = $this->now() + $offset;
            $outcome = $this->receive('window', [
                'webhook-id' => 'msg_'.$offset,
                'webhook-timestamp' => (string) $timestamp,
                'webhook-signature' => StandardWebhooksParser::sign(self::WHSEC, 'msg_'.$offset, $timestamp, self::BODY),
            ]);
            self::assertSame($status, $outcome->statusCode(), (string) $offset);
        }

        self::assertSame(['msg_-300', 'msg_300'], array_column($this->inserted, 'dedupe_key'));
        self::assertRejections(['verification_failed', 'verification_failed']);
    }

    public function testRejectionLineHasExactlyTheContextKeysAndNoSecretOrPayload(): void
    {
        $this->endpoint('line', 'passthrough_path');

        $this->receive('line', ['X-Gitlab-Event-UUID' => 'gitlab-uuid-1', 'X-Webhook-Token' => self::TOKEN], self::BODY, 'wrong-'.self::TOKEN);

        $records = $this->log->getRecords();
        self::assertCount(1, $records);
        self::assertSame('webhook', $records[0]->channel);
        self::assertSame(['slug' => 'line', 'ip' => '127.0.0.1', 'reason' => 'verification_failed', 'delivery_id' => 'gitlab-uuid-1'], $records[0]->context);
        $line = new LineFormatter()->format($records[0]);
        self::assertStringNotContainsString(self::TOKEN, $line);
        self::assertStringNotContainsString('payload-must-not-be-logged', $line);
    }

    public function testDeliveryIdIsNullWithoutAKnownHeader(): void
    {
        $this->receive('nobody', ['X-Webhook-Token' => self::TOKEN]);

        self::assertNull($this->log->getRecords()[0]->context['delivery_id']);
    }

    public function testHandOffRunsEveryHandlerAndLogsFailures(): void
    {
        $this->endpoint('handoff');
        $outcome = $this->receive('handoff', ['X-Webhook-Token' => self::TOKEN]);
        $seen = new \ArrayObject();
        $failing = new class implements DeliveryHandlerInterface {
            public function handle(AcceptedDelivery $delivery): void
            {
                throw new \RuntimeException('boom');
            }
        };
        $recording = new class($seen) implements DeliveryHandlerInterface {
            /** @param \ArrayObject<int, AcceptedDelivery> $seen */
            public function __construct(private \ArrayObject $seen)
            {
            }

            public function handle(AcceptedDelivery $delivery): void
            {
                $this->seen->append($delivery);
            }
        };
        $log = new TestHandler();

        new DeliveryHandOff([$failing, $recording], new Logger('webhook', [$log]))->handOff($outcome->accepted);

        self::assertCount(1, $seen);
        self::assertSame($outcome->accepted[0], $seen[0]);
        self::assertCount(1, $log->getRecords());
        self::assertSame('RuntimeException', $log->getRecords()[0]->context['exception_class']);
    }

    /** The frozen server time in Unix seconds. */
    private function now(): int
    {
        return $this->clock->now()->getTimestamp();
    }

    private function endpoint(string $slug, string $source = 'passthrough', string $secret = self::TOKEN): WebhookEndpoint
    {
        // Mode handler: every new event goes to the delivery handlers.
        $endpoint = new WebhookEndpoint()->setSlug($slug)->setSourceType($source)->setMode(EndpointMode::Handler->value)->setSecret($secret);
        $this->secrets->storeNewSecret($endpoint);

        return $this->endpoints[$slug] = $endpoint;
    }

    /**
     * @param array<string, string> $headers
     */
    private function receive(string $slug, array $headers, string $body = self::BODY, ?string $pathSecret = null, string $ip = '127.0.0.1'): IntakeOutcome
    {
        $request = Request::create('/webhook/'.$slug, 'POST', server: ['REMOTE_ADDR' => $ip], content: $body);
        foreach ($headers as $name => $value) {
            $request->headers->set($name, $value);
        }

        return $this->intake->receive($request, $slug, $pathSecret);
    }

    /**
     * @param list<string> $reasons
     */
    private function assertRejections(array $reasons): void
    {
        $records = $this->log->getRecords();
        self::assertSame($reasons, array_map(static fn ($record): string => $record->context['reason'], $records));
        foreach ($records as $record) {
            self::assertSame(['slug', 'ip', 'reason', 'delivery_id'], array_keys($record->context));
            self::assertSame(WebhookIntake::REJECTION_MESSAGE, $record->message);
        }
    }
}

// - revised 2026-12-03 (endpoints in mode handler)
