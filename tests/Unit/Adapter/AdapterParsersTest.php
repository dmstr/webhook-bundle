<?php

// file generated with AI assistance: Claude Code - 2026-11-30 21:46:11 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\Tests\Unit\Adapter;

use Dmstr\Webhook\Adapter\PassthroughParser;
use Dmstr\Webhook\Adapter\PassthroughPathParser;
use Dmstr\Webhook\Adapter\StandardWebhooksParser;
use Dmstr\Webhook\Adapter\VerificationStrategy;
use Dmstr\Webhook\Adapter\WebhookRemoteEvent;
use Dmstr\Webhook\Intake\WebhookIntake;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Webhook\Exception\RejectWebhookException;

/**
 * The three adapters as plain request parsers, without kernel and
 * database: verification strategy, credential check, dedupe key, type and
 * event time; Standard Webhooks with its replay window and malformed
 * timestamps.
 *
 * The Standard Webhooks parser runs on a frozen {@see MockClock} at
 * {@see self::NOW}, and every signature is built with that time, so the
 * replay window is checked to the second and independent of the run time.
 * Only the system-time fallback (no clock) uses `time()`.
 */
final class AdapterParsersTest extends TestCase
{
    private const string TOKEN = 'parser-token-0123456789abcdefghijklmnop';
    private const string WHSEC = 'whsec_MfKQ9r8GKYqrTwjUPD8ILPZIo2LaLaSw';
    private const string BODY = '{"type":"invoice.paid","timestamp":"2026-11-27T10:00:00Z","data":{"n":1}}';
    /** The frozen server time (2026-11-27 10:00:00 UTC) in Unix seconds. */
    private const int NOW = 1795773600;

    public function testStrategies(): void
    {
        self::assertSame(VerificationStrategy::HeaderToken, new PassthroughParser()->verificationStrategy());
        self::assertSame(VerificationStrategy::PathSecret, new PassthroughPathParser()->verificationStrategy());
        self::assertSame(VerificationStrategy::StandardWebhooks, new StandardWebhooksParser()->verificationStrategy());
    }

    public function testPassthroughAcceptsTheTokenAndHashesTheBody(): void
    {
        $event = new PassthroughParser()->parse(self::request(['X-Webhook-Token' => self::TOKEN]), self::TOKEN);

        self::assertInstanceOf(WebhookRemoteEvent::class, $event);
        self::assertSame(hash('sha256', self::BODY), $event->getId());
        self::assertSame('webhook.passthrough', $event->getName());
        self::assertSame('invoice.paid', $event->getPayload()['type']);
        self::assertNull($event->getTime());
    }

    public function testPassthroughWithANonJsonBodyHasAnEmptyPayload(): void
    {
        $event = new PassthroughParser()->parse(self::request(['X-Webhook-Token' => self::TOKEN], 'plain text'), self::TOKEN);

        self::assertInstanceOf(WebhookRemoteEvent::class, $event);
        self::assertSame([], $event->getPayload());
        self::assertSame(hash('sha256', 'plain text'), $event->getId());
    }

    /**
     * @return iterable<string, array{array<string, string>}>
     */
    public static function badTokens(): iterable
    {
        yield 'missing' => [[]];
        yield 'wrong' => [['X-Webhook-Token' => 'wrong-token-0123456789abcdefghijklmnopq']];
        yield 'prefix' => [['X-Webhook-Token' => substr(self::TOKEN, 0, -1)]];
        yield 'other header' => [['X-Gitlab-Token' => self::TOKEN]];
    }

    /**
     * @param array<string, string> $headers
     */
    #[DataProvider('badTokens')]
    public function testPassthroughRejectsAWrongToken(array $headers): void
    {
        $this->expectException(RejectWebhookException::class);
        new PassthroughParser()->parse(self::request($headers), self::TOKEN);
    }

    public function testPassthroughRejectsGet(): void
    {
        $this->expectException(RejectWebhookException::class);
        new PassthroughParser()->parse(Request::create('/webhook/x', 'GET', server: ['HTTP_X_WEBHOOK_TOKEN' => self::TOKEN]), self::TOKEN);
    }

    public function testPathSecret(): void
    {
        $request = self::request();
        $request->attributes->set(WebhookIntake::PATH_SECRET_ATTRIBUTE, self::TOKEN);
        $event = new PassthroughPathParser()->parse($request, self::TOKEN);
        self::assertInstanceOf(WebhookRemoteEvent::class, $event);
        self::assertSame(hash('sha256', self::BODY), $event->getId());
        self::assertSame('webhook.passthrough_path', $event->getName());

        foreach ([null, '', 'wrong-path-secret-0123456789abcdefghijkl'] as $presented) {
            $request = self::request(['X-Webhook-Token' => self::TOKEN]);
            $request->attributes->set(WebhookIntake::PATH_SECRET_ATTRIBUTE, $presented);
            try {
                new PassthroughPathParser()->parse($request, self::TOKEN);
                self::fail('Accepted path secret '.var_export($presented, true));
            } catch (RejectWebhookException) {
            }
        }
    }

    public function testStandardWebhooksAcceptsAValidSignature(): void
    {
        $timestamp = self::NOW;
        $event = self::parser()->parse(self::signed('msg_1', $timestamp), self::WHSEC);

        self::assertInstanceOf(WebhookRemoteEvent::class, $event);
        self::assertSame('msg_1', $event->getId());
        self::assertSame('invoice.paid', $event->getName());
        self::assertEquals(new \DateTimeImmutable('2026-11-27T10:00:00Z'), $event->getTime());
    }

    public function testStandardWebhooksSignatureMatchesTheSpecificationExample(): void
    {
        // Test vector of the Standard Webhooks reference libraries.
        self::assertSame(
            'v1,g0hM9SsE+OTPJTGt/tmIKtSyZlE3uFJELVlNIOLJ1OE=',
            StandardWebhooksParser::sign('whsec_MfKQ9r8GKYqrTwjUPD8ILPZIo2LaLaSw', 'msg_p5jXN8AQM9LWM0D4loKWxJek', 1614265330, '{"test": 2432232314}'),
        );
    }

    public function testStandardWebhooksAcceptsOneValidSignatureAmongSeveral(): void
    {
        $timestamp = self::NOW;
        $valid = StandardWebhooksParser::sign(self::WHSEC, 'msg_2', $timestamp, self::BODY);
        $request = self::signed('msg_2', $timestamp, 'v1a,abc v1,'.base64_encode('nope').' '.$valid);

        self::assertSame('msg_2', self::parser()->parse($request, self::WHSEC)?->getId());
    }

    public function testWithoutTypeAndTimestampTheDefaultsApply(): void
    {
        $timestamp = self::NOW;
        $body = '{"data":1}';
        $request = self::request([
            'webhook-id' => 'msg_3',
            'webhook-timestamp' => (string) $timestamp,
            'webhook-signature' => StandardWebhooksParser::sign(self::WHSEC, 'msg_3', $timestamp, $body),
        ], $body);
        $event = self::parser()->parse($request, self::WHSEC);

        self::assertInstanceOf(WebhookRemoteEvent::class, $event);
        self::assertSame('webhook.standard_webhooks', $event->getName());
        self::assertNull($event->getTime());
    }

    public function testReplayWindowIsInclusiveToTheSecond(): void
    {
        foreach ([-300, 0, 300] as $offset) {
            $timestamp = self::NOW + $offset;
            self::assertSame('msg_w', self::parser()->parse(self::signed('msg_w', $timestamp), self::WHSEC)?->getId(), (string) $offset);
        }
        foreach ([-301, 301] as $offset) {
            try {
                self::parser()->parse(self::signed('msg_w', self::NOW + $offset), self::WHSEC);
                self::fail('Accepted a timestamp '.$offset.' s off the server time.');
            } catch (RejectWebhookException $exception) {
                self::assertSame('Webhook timestamp outside the replay window.', $exception->getMessage());
            }
        }
    }

    public function testTheClockDecidesTheWindow(): void
    {
        $clock = new MockClock('@'.self::NOW);
        $parser = new StandardWebhooksParser($clock);
        $request = self::signed('msg_c', self::NOW);

        self::assertSame('msg_c', $parser->parse($request, self::WHSEC)?->getId());
        $clock->sleep(301);
        $this->expectException(RejectWebhookException::class);
        $parser->parse(self::signed('msg_c', self::NOW), self::WHSEC);
    }

    public function testWithoutAClockTheSystemTimeIsUsed(): void
    {
        $parser = new StandardWebhooksParser();

        self::assertSame('msg_s', $parser->parse(self::signed('msg_s', time()), self::WHSEC)?->getId());
        foreach ([time() - 301, time() + 301, self::NOW] as $timestamp) {
            try {
                $parser->parse(self::signed('msg_s', $timestamp), self::WHSEC);
                self::fail('Accepted the timestamp '.$timestamp.' against the system time.');
            } catch (RejectWebhookException) {
            }
        }
    }

    /**
     * @return iterable<string, array{\Closure(): Request, string}>
     */
    public static function rejectedStandardWebhooks(): iterable
    {
        $body = self::BODY;
        $secret = self::WHSEC;

        yield 'too old' => [static fn (): Request => self::signed('m', self::NOW - 301), $secret];
        yield 'too far in the future' => [static fn (): Request => self::signed('m', self::NOW + 301), $secret];
        yield 'timestamp not an integer' => [static fn (): Request => self::request(['webhook-id' => 'm', 'webhook-timestamp' => 'yesterday', 'webhook-signature' => 'v1,x']), $secret];
        yield 'timestamp with fraction' => [static fn (): Request => self::request(['webhook-id' => 'm', 'webhook-timestamp' => self::NOW.'.5', 'webhook-signature' => StandardWebhooksParser::sign($secret, 'm', self::NOW, $body)]), $secret];
        yield 'timestamp negative' => [static fn (): Request => self::request(['webhook-id' => 'm', 'webhook-timestamp' => '-1', 'webhook-signature' => 'v1,x']), $secret];
        yield 'timestamp missing' => [static fn (): Request => self::request(['webhook-id' => 'm', 'webhook-signature' => 'v1,x']), $secret];
        yield 'id missing' => [static fn (): Request => self::request(['webhook-timestamp' => (string) self::NOW, 'webhook-signature' => StandardWebhooksParser::sign($secret, '', self::NOW, $body)]), $secret];
        yield 'signature missing' => [static fn (): Request => self::request(['webhook-id' => 'm', 'webhook-timestamp' => (string) self::NOW]), $secret];
        yield 'wrong signature' => [static fn (): Request => self::signed('m', self::NOW, 'v1,'.base64_encode(random_bytes(32))), $secret];
        yield 'signature for another id' => [static fn (): Request => self::signed('m', self::NOW, StandardWebhooksParser::sign($secret, 'other', self::NOW, $body)), $secret];
        yield 'only v1a signatures' => [static fn (): Request => self::signed('m', self::NOW, 'v1a,'.substr(StandardWebhooksParser::sign($secret, 'm', self::NOW, $body), 3)), $secret];
        yield 'other secret' => [static fn (): Request => self::signed('m', self::NOW), 'whsec_'.base64_encode(random_bytes(24))];
        yield 'token secret instead of whsec' => [static fn (): Request => self::signed('m', self::NOW), 'parser-token-0123456789abcdefghijklmnop'];
        yield 'body changed' => [static function () use ($secret): Request {
            $request = self::request([
                'webhook-id' => 'm',
                'webhook-timestamp' => (string) self::NOW,
                'webhook-signature' => StandardWebhooksParser::sign($secret, 'm', self::NOW, self::BODY),
            ], self::BODY.' ');

            return $request;
        }, $secret];
    }

    /**
     * @param \Closure(): Request $request
     */
    #[DataProvider('rejectedStandardWebhooks')]
    public function testStandardWebhooksRejects(\Closure $request, string $secret): void
    {
        $this->expectException(RejectWebhookException::class);
        self::parser()->parse($request(), $secret);
    }

    /** The Standard Webhooks parser on the frozen clock. */
    private static function parser(): StandardWebhooksParser
    {
        return new StandardWebhooksParser(new MockClock('@'.self::NOW));
    }

    private static function signed(string $id, int $timestamp, ?string $signature = null): Request
    {
        return self::request([
            'webhook-id' => $id,
            'webhook-timestamp' => (string) $timestamp,
            'webhook-signature' => $signature ?? StandardWebhooksParser::sign(self::WHSEC, $id, $timestamp, self::BODY),
        ]);
    }

    /**
     * @param array<string, string> $headers
     */
    private static function request(array $headers = [], string $body = self::BODY): Request
    {
        $request = Request::create('/webhook/x', 'POST', content: $body);
        foreach ($headers as $name => $value) {
            $request->headers->set($name, $value);
        }

        return $request;
    }
}
