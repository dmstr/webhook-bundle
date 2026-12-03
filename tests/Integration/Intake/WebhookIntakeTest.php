<?php

// file generated with AI assistance: Claude Code - 2026-11-30 21:46:11 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\Tests\Integration\Intake;

use ApiPlatform\Symfony\Bundle\Test\ApiTestCase;
use ApiPlatform\Symfony\Bundle\Test\Client;
use Dmstr\Webhook\Adapter\StandardWebhooksParser;
use Dmstr\Webhook\Entity\WebhookEvent;
use Dmstr\Webhook\Tests\Kernel\TestDatabase;
use Dmstr\Webhook\Tests\Kernel\TestKernel;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Uid\Uuid;

/**
 * The intake `POST /webhook/{slug}/{secret?}` and its console twin against
 * the database (CI only): every success criterion and adversarial
 * expectation of the intake. Each rejection leaves no event row and
 * exactly one `webhook` line in the test log without secret and payload;
 * duplicates (sequential and against a pre-inserted colliding row) answer
 * the same 202 and leave the EntityManager open; the secret never reaches
 * the test log, including the RouterListener's "Matched route" record.
 *
 * Standard Webhooks signatures are built with the time of the frozen
 * `clock` service of the test kernel ({@see TestKernel::frozenNow()}), never
 * with the run time, so the replay window is checked to the second.
 *
 * Endpoints carry the slug prefix {@see PREFIX} plus a random suffix (the
 * filesystem rate-limiter pool persists across tests); their events go
 * with them (ON DELETE CASCADE). The queries are portable between
 * PostgreSQL and MySQL ({@see TestDatabase}).
 */
#[Group('database')]
final class WebhookIntakeTest extends ApiTestCase
{
    protected static ?bool $alwaysBootKernel = true;

    private const string PREFIX = 'test-webhook-intake-';
    private const string ENDPOINTS = '/api/admin/webhook_endpoints';
    private const string PAYLOAD_MARKER = 'payload-must-not-be-logged';

    private Client $client;
    private int $logOffset = 0;

    protected function setUp(): void
    {
        self::cleanUp();
        $this->client = static::createClient();
        $this->markLog();
    }

    protected function tearDown(): void
    {
        self::cleanUp();
        parent::tearDown();
    }

    public function testAcceptedDeliveryAndSequentialDuplicate(): void
    {
        $token = self::token();
        $slug = $this->endpoint('accept', ['secret' => $token]);
        $body = self::body();

        $first = $this->deliver($slug, $body, ['X-Webhook-Token' => $token]);
        self::assertSame(202, $first->getStatusCode(), (string) $first->getContent());
        self::assertSame(['status' => 'accepted'], json_decode((string) $first->getContent(), true));
        self::assertSame(1, $this->events($slug));
        $this->assertEntityManagerOpen();

        $row = $this->dbal()->fetchAssociative('SELECT e.* FROM webhook_event e JOIN webhook_endpoint p ON p.id = e.endpoint_id WHERE p.slug = ?', [$slug]);
        self::assertIsArray($row);
        self::assertSame('/webhook/'.$slug, $row['source']);
        self::assertSame('webhook.passthrough', $row['type']);
        self::assertSame(WebhookEvent::STATUS_RECEIVED, $row['status']);
        self::assertSame(hash('sha256', $body), $row['dedupe_key']);
        self::assertSame($body, $row['payload']);
        self::assertNull($row['event_time']);
        self::assertTrue(Uuid::isValid(TestDatabase::uuid($this->dbal(), $row['id'])));

        $second = $this->deliver($slug, $body, ['X-Webhook-Token' => $token]);
        self::assertSame(202, $second->getStatusCode());
        self::assertSame($first->getContent(), $second->getContent());
        self::assertSame(1, $this->events($slug));
        $this->assertEntityManagerOpen();
        self::assertSame(0, $this->rejectionLines());
    }

    public function testDuplicateAgainstAPreInsertedCollidingRow(): void
    {
        $token = self::token();
        $slug = $this->endpoint('race', ['secret' => $token]);
        $body = self::body();
        // The row a concurrent delivery inserted between our lookup and insert.
        TestDatabase::insertEvent($this->dbal(), $this->endpointId($slug), hash('sha256', $body));

        $response = $this->deliver($slug, $body, ['X-Webhook-Token' => $token]);

        self::assertSame(202, $response->getStatusCode(), (string) $response->getContent());
        self::assertSame(['status' => 'accepted'], json_decode((string) $response->getContent(), true));
        self::assertSame(1, $this->events($slug));
        $this->assertEntityManagerOpen();
        // The connection still works after the violation.
        $again = $this->deliver($slug, self::body(), ['X-Webhook-Token' => $token]);
        self::assertSame(202, $again->getStatusCode());
        self::assertSame(2, $this->events($slug));
    }

    public function testUnknownAndInactiveSlugsAnswerTheSame404(): void
    {
        $token = self::token();
        $inactive = $this->endpoint('inactive', ['secret' => $token, 'active' => false]);
        $unknown = self::PREFIX.'unknown-'.bin2hex(random_bytes(4));

        $responses = [
            $this->deliver($unknown, self::body(), ['X-Webhook-Token' => $token]),
            $this->deliver($unknown, self::body(), [], $token),
            $this->deliver($inactive, self::body(), ['X-Webhook-Token' => $token]),
            $this->deliver($inactive, self::body(), [], $token),
        ];

        foreach ($responses as $response) {
            self::assertSame(404, $response->getStatusCode());
            self::assertSame($responses[0]->getContent(), $response->getContent());
        }
        self::assertSame(0, $this->events($inactive));
        self::assertSame(4, $this->rejectionLines('unknown_endpoint'));
        $this->assertNoSecretInLog($token);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function failedVerifications(): iterable
    {
        yield 'wrong header token' => ['token'];
        yield 'header token endpoint with a path segment' => ['token-with-segment'];
        yield 'wrong path secret' => ['path'];
        yield 'path endpoint without segment' => ['path-missing'];
        yield 'wrong Standard Webhooks signature' => ['signature'];
        yield 'Standard Webhooks timestamp too old' => ['replay-old'];
        yield 'Standard Webhooks timestamp too new' => ['replay-new'];
        yield 'malformed Standard Webhooks timestamp' => ['malformed'];
    }

    #[DataProvider('failedVerifications')]
    public function testFailedVerificationIs401WithoutEvent(string $case): void
    {
        $token = self::token();
        $whsec = 'whsec_'.base64_encode(random_bytes(32));
        $body = self::body();
        $time = TestKernel::frozenNow();

        [$source, $secret, $headers, $pathSecret] = match ($case) {
            'token' => ['passthrough', $token, ['X-Webhook-Token' => self::token()], null],
            'token-with-segment' => ['passthrough', $token, ['X-Webhook-Token' => $token], $token],
            'path' => ['passthrough_path', $token, [], self::token()],
            'path-missing' => ['passthrough_path', $token, ['X-Webhook-Token' => $token], null],
            'signature' => ['standard_webhooks', $whsec, self::signed('whsec_'.base64_encode(random_bytes(32)), 'msg_1', $time, $body), null],
            'replay-old' => ['standard_webhooks', $whsec, self::signed($whsec, 'msg_1', $time - 301, $body), null],
            'replay-new' => ['standard_webhooks', $whsec, self::signed($whsec, 'msg_1', $time + 301, $body), null],
            'malformed' => ['standard_webhooks', $whsec, ['webhook-timestamp' => 'now'] + self::signed($whsec, 'msg_1', $time, $body), null],
        };
        $slug = $this->endpoint('verify', ['sourceType' => $source, 'secret' => $secret]);

        $response = $this->deliver($slug, $body, $headers, $pathSecret);

        self::assertSame(401, $response->getStatusCode(), (string) $response->getContent());
        self::assertSame(0, $this->events($slug));
        self::assertSame(1, $this->rejectionLines('verification_failed'));
        $this->assertNoSecretInLog($token, $whsec);
    }

    public function testEveryStrategyAccepts(): void
    {
        $token = self::token();
        $whsec = 'whsec_'.base64_encode(random_bytes(32));
        $header = $this->endpoint('header', ['secret' => $token]);
        $path = $this->endpoint('path', ['sourceType' => 'passthrough_path', 'secret' => $token]);
        $standard = $this->endpoint('standard', ['sourceType' => 'standard_webhooks', 'secret' => $whsec]);
        $body = '{"type":"invoice.paid","timestamp":"2026-11-27T10:00:00Z","marker":"'.self::PAYLOAD_MARKER.'"}';

        self::assertSame(202, $this->deliver($header, $body, ['X-Webhook-Token' => $token])->getStatusCode());
        self::assertSame(202, $this->deliver($path, $body, [], $token)->getStatusCode());
        self::assertSame(202, $this->deliver($standard, $body, self::signed($whsec, 'msg_std', TestKernel::frozenNow(), $body))->getStatusCode());
        // Same message id, new attempt: a duplicate.
        self::assertSame(202, $this->deliver($standard, $body, self::signed($whsec, 'msg_std', TestKernel::frozenNow() + 1, $body))->getStatusCode());

        self::assertSame(1, $this->events($header));
        self::assertSame(1, $this->events($path));
        self::assertSame(1, $this->events($standard));
        $row = $this->dbal()->fetchAssociative('SELECT e.* FROM webhook_event e JOIN webhook_endpoint p ON p.id = e.endpoint_id WHERE p.slug = ?', [$standard]);
        self::assertIsArray($row);
        self::assertSame('msg_std', $row['dedupe_key']);
        self::assertSame('invoice.paid', $row['type']);
        self::assertNotNull($row['event_time']);
        $this->assertNoSecretInLog($token, $whsec);
    }

    /**
     * Dedupe keys are compared exactly on every database: two Standard
     * Webhooks deliveries whose message ids differ only in letter case are
     * two events (on MySQL the column has a binary collation, see
     * `Dmstr\Webhook\Migrations\Version20261201180000`), and a repeated id
     * is still a duplicate answered with the same 202.
     */
    public function testDedupeKeysThatDifferOnlyInLetterCaseAreTwoEvents(): void
    {
        $whsec = 'whsec_'.base64_encode(random_bytes(32));
        $slug = $this->endpoint('case', ['sourceType' => 'standard_webhooks', 'secret' => $whsec]);
        $now = TestKernel::frozenNow();

        foreach (['msg_CaseKey', 'msg_casekey', 'msg_CaseKey'] as $attempt => $messageId) {
            $body = self::body();
            $response = $this->deliver($slug, $body, self::signed($whsec, $messageId, $now + $attempt, $body));
            self::assertSame(202, $response->getStatusCode(), $messageId);
            self::assertSame(['status' => 'accepted'], json_decode((string) $response->getContent(), true));
        }

        self::assertSame(2, $this->events($slug));
        $keys = $this->dbal()->fetchFirstColumn('SELECT e.dedupe_key FROM webhook_event e JOIN webhook_endpoint p ON p.id = e.endpoint_id WHERE p.slug = ?', [$slug]);
        sort($keys);
        self::assertSame(['msg_CaseKey', 'msg_casekey'], $keys);
        $this->assertEntityManagerOpen();
    }

    /**
     * A body of the maximum body cap (1 MiB, the bundle default) is stored
     * byte for byte, multibyte characters included: the payload column is
     * TEXT on PostgreSQL and LONGTEXT on MySQL (a MySQL TEXT ends at
     * 64 KiB). Read back with plain DBAL and through a cleared
     * EntityManager; compared by length and hash, so a failure does not
     * print a mebibyte.
     */
    public function testAPayloadOfOneMebibyteIsStoredCompletely(): void
    {
        $token = self::token();
        $slug = $this->endpoint('mebibyte', ['secret' => $token]);
        $head = '{"marker":"'.self::PAYLOAD_MARKER.'","text":"äöü € ';
        $tail = '"}';
        $padding = 1048576 - \strlen($head) - \strlen($tail);
        $body = $head.substr(str_repeat(bin2hex(random_bytes(32)), intdiv($padding, 64) + 1), 0, $padding).$tail;
        self::assertSame(1048576, \strlen($body));

        $response = $this->deliver($slug, $body, ['X-Webhook-Token' => $token]);
        self::assertSame(202, $response->getStatusCode(), (string) $response->getContent());
        self::assertSame(1, $this->events($slug));

        $stored = $this->dbal()->fetchOne('SELECT e.payload FROM webhook_event e JOIN webhook_endpoint p ON p.id = e.endpoint_id WHERE p.slug = ?', [$slug]);
        self::assertIsString($stored);
        self::assertSame(\strlen($body), \strlen($stored));
        self::assertSame(hash('sha256', $body), hash('sha256', $stored));

        /** @var EntityManagerInterface $entityManager */
        $entityManager = $this->client->getContainer()->get('doctrine.orm.entity_manager');
        $entityManager->clear();
        $event = $entityManager->getRepository(WebhookEvent::class)->findOneBy(['dedupeKey' => hash('sha256', $body)]);
        self::assertInstanceOf(WebhookEvent::class, $event);
        self::assertSame(\strlen($body), \strlen($event->getPayload()));
        self::assertSame(hash('sha256', $body), hash('sha256', $event->getPayload()));
    }

    /**
     * The replay window is inclusive: a timestamp exactly 300 s before or
     * after the frozen server time is accepted, one more second is not.
     */
    public function testReplayWindowBoundaryToTheSecond(): void
    {
        $whsec = 'whsec_'.base64_encode(random_bytes(32));
        $slug = $this->endpoint('window', ['sourceType' => 'standard_webhooks', 'secret' => $whsec]);
        $now = TestKernel::frozenNow();

        foreach ([-300, 300] as $offset) {
            $body = self::body();
            self::assertSame(202, $this->deliver($slug, $body, self::signed($whsec, 'msg_in_'.$offset, $now + $offset, $body))->getStatusCode(), (string) $offset);
        }
        foreach ([-301, 301] as $offset) {
            $body = self::body();
            self::assertSame(401, $this->deliver($slug, $body, self::signed($whsec, 'msg_out_'.$offset, $now + $offset, $body))->getStatusCode(), (string) $offset);
        }

        self::assertSame(2, $this->events($slug));
        self::assertSame(2, $this->rejectionLines('verification_failed'));
        $this->assertNoSecretInLog($whsec);
    }

    public function testIpAllowlistWithCidrV4AndV6AndForgedForwardedFor(): void
    {
        $token = self::token();
        $slug = $this->endpoint('ip', ['secret' => $token, 'ipAllowlist' => ['192.0.2.0/24', '2001:db8::/32']]);
        $open = $this->endpoint('ip-open', ['secret' => $token]);
        $headers = ['X-Webhook-Token' => $token];

        // Through the trusted proxy (framework.trusted_proxies 127.0.0.1 of the test kernel).
        self::assertSame(202, $this->deliver($slug, self::body(), $headers + ['X-Forwarded-For' => '192.0.2.10'])->getStatusCode());
        self::assertSame(202, $this->deliver($slug, self::body(), $headers + ['X-Forwarded-For' => '2001:db8::7'])->getStatusCode());
        self::assertSame(403, $this->deliver($slug, self::body(), $headers + ['X-Forwarded-For' => '198.51.100.1'])->getStatusCode());
        self::assertSame(403, $this->deliver($slug, self::body(), $headers + ['X-Forwarded-For' => '2001:db9::1'])->getStatusCode());
        // A forged X-Forwarded-For from an untrusted peer is ignored.
        self::assertSame(403, $this->deliver($slug, self::body(), $headers + ['X-Forwarded-For' => '192.0.2.10'], null, '203.0.113.5')->getStatusCode());
        // An empty list filters nothing.
        self::assertSame(202, $this->deliver($open, self::body(), $headers, null, '203.0.113.5')->getStatusCode());

        self::assertSame(2, $this->events($slug));
        self::assertSame(3, $this->rejectionLines('ip_not_allowed'));
    }

    public function testBodyCap(): void
    {
        $token = self::token();
        $slug = $this->endpoint('cap', ['secret' => $token, 'bodyCap' => 64]);

        self::assertSame(413, $this->deliver($slug, str_repeat('x', 65), ['X-Webhook-Token' => $token])->getStatusCode());
        self::assertSame(202, $this->deliver($slug, str_repeat('y', 64), ['X-Webhook-Token' => $token])->getStatusCode());

        self::assertSame(1, $this->events($slug));
        self::assertSame(1, $this->rejectionLines('body_too_large'));
    }

    public function testRateLimitPerEndpointAndLimitChange(): void
    {
        $token = self::token();
        $slug = $this->endpoint('limit', ['secret' => $token, 'rateLimit' => 2]);
        $other = $this->endpoint('limit-other', ['secret' => $token, 'rateLimit' => 2]);
        $headers = ['X-Webhook-Token' => $token];

        self::assertSame(202, $this->deliver($slug, self::body(), $headers)->getStatusCode());
        self::assertSame(202, $this->deliver($slug, self::body(), $headers)->getStatusCode());
        $limited = $this->deliver($slug, self::body(), $headers);
        self::assertSame(429, $limited->getStatusCode());
        self::assertNotNull($limited->headers->get('Retry-After'));
        self::assertSame(202, $this->deliver($other, self::body(), $headers)->getStatusCode());

        $patch = $this->api('PATCH', self::ENDPOINTS.'/'.$this->endpointId($slug), ['rateLimit' => 10]);
        self::assertSame(200, $patch->getStatusCode(), (string) $patch->getContent());
        self::assertSame(202, $this->deliver($slug, self::body(), $headers)->getStatusCode());

        self::assertSame(3, $this->events($slug));
        self::assertSame(1, $this->rejectionLines('rate_limited'));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function otherMethods(): iterable
    {
        foreach (['GET', 'PUT', 'PATCH', 'DELETE'] as $method) {
            yield $method => [$method];
        }
    }

    #[DataProvider('otherMethods')]
    public function testOtherMethodsNeverReachTheIntake(string $method): void
    {
        $token = self::token();
        $slug = $this->endpoint('method', ['secret' => $token, 'sourceType' => 'passthrough_path']);

        $this->client->getKernelBrowser()->request($method, '/webhook/'.$slug, server: ['HTTP_X_WEBHOOK_TOKEN' => $token]);
        self::assertSame(405, $this->client->getKernelBrowser()->getResponse()->getStatusCode());
        $this->client->getKernelBrowser()->request($method, '/webhook/'.$slug.'/'.$token);
        self::assertSame(405, $this->client->getKernelBrowser()->getResponse()->getStatusCode());
        $this->client->getKernelBrowser()->request($method, '/webhook/');
        self::assertSame(404, $this->client->getKernelBrowser()->getResponse()->getStatusCode());

        self::assertSame(0, $this->events($slug));
        self::assertSame(0, $this->rejectionLines());
        $this->assertNoSecretInLog($token);
    }

    public function testNoSecretInTheWholeTestLog(): void
    {
        $pathSecret = self::token();
        $headerToken = self::token();
        $path = $this->endpoint('log-path', ['sourceType' => 'passthrough_path', 'secret' => $pathSecret]);
        $header = $this->endpoint('log-header', ['secret' => $headerToken]);

        self::assertSame(202, $this->deliver($path, self::body(), [], $pathSecret)->getStatusCode());
        self::assertSame(401, $this->deliver($path, self::body(), [], $pathSecret.'x')->getStatusCode());
        self::assertSame(401, $this->deliver($header, self::body(), ['X-Webhook-Token' => $headerToken], $pathSecret)->getStatusCode());
        self::assertSame(202, $this->deliver($header, self::body(), ['X-Webhook-Token' => $headerToken, 'X-Gitlab-Token' => $headerToken])->getStatusCode());
        self::assertSame(401, $this->deliver($header, self::body(), ['X-Webhook-Token' => $headerToken.'x'])->getStatusCode());
        $this->client->getKernelBrowser()->request('GET', '/webhook/'.$path.'/'.$pathSecret);

        $log = $this->logSince();
        self::assertStringContainsString('Matched route', $log, 'The request channel is not in the test log.');
        self::assertStringContainsString('/webhook/'.$path.'/********', $log);
        $this->assertNoSecretInLog($pathSecret, $headerToken);
        self::assertSame(3, $this->rejectionLines('verification_failed'));
    }

    public function testConsoleTwin(): void
    {
        $token = self::token();
        $slug = $this->endpoint('console', ['secret' => $token, 'ipAllowlist' => ['192.0.2.0/24']]);
        $path = $this->endpoint('console-path', ['sourceType' => 'passthrough_path', 'secret' => $token]);
        $file = tempnam(sys_get_temp_dir(), 'webhook');
        self::assertIsString($file);
        file_put_contents($file, self::body());

        try {
            $accepted = $this->console(['slug' => $slug, 'file' => $file, '--header' => ['X-Webhook-Token: '.$token], '--ip' => '192.0.2.4']);
            self::assertSame(0, $accepted->getStatusCode());
            self::assertStringContainsString('202 {"status":"accepted"}', $accepted->getDisplay());

            $duplicate = $this->console(['slug' => $slug, 'file' => $file, '--header' => ['X-Webhook-Token: '.$token], '--ip' => '192.0.2.4']);
            self::assertSame(0, $duplicate->getStatusCode());

            $forbidden = $this->console(['slug' => $slug, 'file' => $file, '--header' => ['X-Webhook-Token: '.$token, 'X-Forwarded-For: 192.0.2.4']]);
            self::assertSame(1, $forbidden->getStatusCode());
            self::assertStringContainsString('403', $forbidden->getDisplay());

            $wrong = $this->console(['slug' => $slug, 'file' => $file, '--header' => ['X-Webhook-Token: nope'], '--ip' => '192.0.2.4']);
            self::assertSame(1, $wrong->getStatusCode());
            self::assertStringContainsString('401', $wrong->getDisplay());

            $viaPath = $this->console(['slug' => $path, 'file' => $file, '--secret' => $token]);
            self::assertSame(0, $viaPath->getStatusCode());
        } finally {
            unlink($file);
        }

        self::assertSame(1, $this->events($slug));
        self::assertSame(1, $this->events($path));
        self::assertSame(1, $this->rejectionLines('ip_not_allowed'));
        self::assertSame(1, $this->rejectionLines('verification_failed'));
        $this->assertNoSecretInLog($token);
    }

    /**
     * @param array<string, mixed> $input
     */
    private function console(array $input): CommandTester
    {
        $tester = new CommandTester(new Application($this->client->getKernel())->find('webhook:deliver'));
        $tester->execute($input);

        return $tester;
    }

    /**
     * An endpoint created through the admin API; its slug. The source type
     * is `passthrough` and the mode `handler` (every new event goes to the
     * delivery handlers) unless $fields names others.
     *
     * @param array<string, mixed> $fields
     */
    private function endpoint(string $name, array $fields): string
    {
        $slug = self::PREFIX.$name.'-'.bin2hex(random_bytes(4));
        // Resolved before the union: in `$a + $b` the left operand wins, so a
        // default on the left would override the requested source type.
        $sourceType = $fields['sourceType'] ?? 'passthrough';
        $response = $this->api('POST', self::ENDPOINTS, ['slug' => $slug, 'sourceType' => $sourceType] + $fields + ['mode' => 'handler']);
        self::assertSame(201, $response->getStatusCode(), (string) $response->getContent());
        $created = json_decode((string) $response->getContent(), true, 512, \JSON_THROW_ON_ERROR);
        self::assertSame($sourceType, $created['sourceType'] ?? null, 'The endpoint was created with another source type.');

        return $slug;
    }

    private function endpointId(string $slug): string
    {
        return TestDatabase::endpointId($this->dbal(), $slug);
    }

    /**
     * An admin API request as `test-admin` (ROLE_ADMIN); PATCH as merge patch.
     *
     * @param array<string, mixed> $json
     */
    private function api(string $method, string $uri, array $json): Response
    {
        $this->client->getKernelBrowser()->request($method, $uri, server: [
            'HTTP_ACCEPT' => 'application/ld+json',
            'CONTENT_TYPE' => 'PATCH' === $method ? 'application/merge-patch+json' : 'application/ld+json',
        ], content: json_encode($json, \JSON_THROW_ON_ERROR));

        return $this->client->getKernelBrowser()->getResponse();
    }

    /**
     * One delivery `POST /webhook/{slug}[/{secret}]` from $remoteAddr.
     *
     * @param array<string, string> $headers
     */
    private function deliver(string $slug, string $body, array $headers, ?string $pathSecret = null, string $remoteAddr = '127.0.0.1'): Response
    {
        $server = ['REMOTE_ADDR' => $remoteAddr, 'CONTENT_TYPE' => 'application/json'];
        foreach ($headers as $name => $value) {
            $server['HTTP_'.strtoupper(str_replace('-', '_', $name))] = $value;
        }
        $uri = '/webhook/'.$slug.(null !== $pathSecret ? '/'.$pathSecret : '');
        $this->client->getKernelBrowser()->request('POST', $uri, server: $server, content: $body);

        return $this->client->getKernelBrowser()->getResponse();
    }

    /**
     * @return array<string, string>
     */
    private static function signed(string $secret, string $id, int $timestamp, string $body): array
    {
        return [
            'webhook-id' => $id,
            'webhook-timestamp' => (string) $timestamp,
            'webhook-signature' => StandardWebhooksParser::sign($secret, $id, $timestamp, $body),
        ];
    }

    private static function token(): string
    {
        return bin2hex(random_bytes(20));
    }

    private static function body(): string
    {
        return json_encode(['marker' => self::PAYLOAD_MARKER, 'n' => bin2hex(random_bytes(8))], \JSON_THROW_ON_ERROR);
    }

    private function events(string $slug): int
    {
        return (int) $this->dbal()->fetchOne('SELECT count(*) FROM webhook_event e JOIN webhook_endpoint p ON p.id = e.endpoint_id WHERE p.slug = ?', [$slug]);
    }

    private function assertEntityManagerOpen(): void
    {
        /** @var EntityManagerInterface $entityManager */
        $entityManager = $this->client->getContainer()->get('doctrine.orm.entity_manager');
        self::assertTrue($entityManager->isOpen());
    }

    private function logFile(): string
    {
        $logsDir = $this->client->getContainer()->getParameter('kernel.logs_dir');
        self::assertIsString($logsDir);

        return $logsDir.'/test.log';
    }

    private function markLog(): void
    {
        clearstatcache();
        $this->logOffset = is_file($this->logFile()) ? (int) filesize($this->logFile()) : 0;
    }

    /** The test log written since setUp(). */
    private function logSince(): string
    {
        clearstatcache();
        if (!is_file($this->logFile())) {
            return '';
        }

        return (string) file_get_contents($this->logFile(), false, null, $this->logOffset);
    }

    /** Rejection lines on the channel `webhook` since setUp(), optionally of one reason. */
    private function rejectionLines(?string $reason = null): int
    {
        $count = 0;
        foreach (explode("\n", $this->logSince()) as $line) {
            if (str_contains($line, 'webhook.WARNING: Webhook delivery rejected') && (null === $reason || str_contains($line, '"reason":"'.$reason.'"'))) {
                self::assertStringContainsString('"delivery_id":', $line);
                self::assertStringNotContainsString(self::PAYLOAD_MARKER, $line);
                ++$count;
            }
        }

        return $count;
    }

    /** Neither secret anywhere in the test log file (not only the part of this test). */
    private function assertNoSecretInLog(string ...$secrets): void
    {
        clearstatcache();
        $log = is_file($this->logFile()) ? (string) file_get_contents($this->logFile()) : '';
        foreach ($secrets as $secret) {
            self::assertStringNotContainsString($secret, $log);
            self::assertStringNotContainsString(substr($secret, 6), $log);
        }
        self::assertStringNotContainsString(self::PAYLOAD_MARKER, $this->webhookLines());
    }

    private function webhookLines(): string
    {
        return implode("\n", array_filter(explode("\n", $this->logSince()), static fn (string $line): bool => str_contains($line, 'webhook.')));
    }

    private function dbal(): Connection
    {
        /** @var Connection $connection */
        $connection = $this->client->getContainer()->get('doctrine.dbal.default_connection');

        return $connection;
    }

    private static function cleanUp(): void
    {
        TestDatabase::migrate(static::$kernel ?? static::bootKernel());
        if (null === static::$kernel) {
            static::bootKernel();
        }
        /** @var Connection $database */
        $database = static::getContainer()->get('doctrine.dbal.default_connection');
        TestDatabase::removeEndpoints($database, self::PREFIX);
        static::ensureKernelShutdown();
    }
}

// - revised 2026-12-03 (endpoints in mode handler)
