<?php

// file generated with AI assistance: Claude Code - 2026-11-30 21:46:11 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\Tests\Unit\Log;

use Dmstr\Webhook\Log\WebhookSecretRedactionProcessor;
use Monolog\Formatter\JsonFormatter;
use Monolog\Formatter\LineFormatter;
use Monolog\Level;
use Monolog\LogRecord;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpKernel\Exception\MethodNotAllowedHttpException;

/**
 * The redaction processor without kernel: the RouterListener record with
 * `request_uri` and `route_parameters`, secret headers under any spelling,
 * header lines in strings, exception messages, and records that need no
 * change.
 */
final class RedactionProcessorTest extends TestCase
{
    private const string SECRET = 'path-secret-0123456789abcdefghijklmnop';
    private const string TOKEN = 'header-token-0123456789abcdefghijklmno';

    public function testMatchedRouteRecord(): void
    {
        $record = self::process(new LogRecord(new \DateTimeImmutable(), 'request', Level::Info, 'Matched route "{route}".', [
            'route' => 'dmstr_webhook_intake',
            'route_parameters' => ['_route' => 'dmstr_webhook_intake', 'slug' => 'my-hook', 'secret' => self::SECRET],
            'request_uri' => 'http://localhost/webhook/my-hook/'.self::SECRET.'?x=1',
            'method' => 'POST',
        ]));

        self::assertSame(WebhookSecretRedactionProcessor::MASK, $record->context['route_parameters']['secret']);
        self::assertSame('my-hook', $record->context['route_parameters']['slug']);
        self::assertSame('http://localhost/webhook/my-hook/********?x=1', $record->context['request_uri']);
        self::assertNoSecret($record);
    }

    public function testRouteWithoutSecretKeepsNull(): void
    {
        $record = self::process(new LogRecord(new \DateTimeImmutable(), 'request', Level::Info, 'Matched route.', [
            'route_parameters' => ['slug' => 'my-hook', 'secret' => null],
            'request_uri' => 'http://localhost/webhook/my-hook',
        ]));

        self::assertNull($record->context['route_parameters']['secret']);
        self::assertSame('http://localhost/webhook/my-hook', $record->context['request_uri']);
    }

    public function testSecretHeadersInAnySpelling(): void
    {
        $record = self::process(new LogRecord(new \DateTimeImmutable(), 'app', Level::Debug, 'Headers', [
            'headers' => [
                'x-webhook-token' => [self::TOKEN],
                'X-Gitlab-Token' => self::TOKEN,
                'HTTP_WEBHOOK_SIGNATURE' => 'v1,'.self::TOKEN.' v1,'.self::TOKEN,
                'content-type' => ['application/json'],
            ],
            'line' => 'X-Gitlab-Token: '.self::TOKEN,
            'json' => '{"X-Webhook-Token":"'.self::TOKEN.'","ok":1}',
        ]));

        self::assertSame(['application/json'], $record->context['headers']['content-type']);
        self::assertSame(WebhookSecretRedactionProcessor::MASK, $record->context['headers']['x-webhook-token']);
        self::assertStringContainsString('"ok":1', $record->context['json']);
        self::assertNoSecret($record);
    }

    public function testMessageAndExtraAndExceptions(): void
    {
        $previous = new \RuntimeException('upstream /webhook/my-hook/'.self::SECRET);
        $exception = new MethodNotAllowedHttpException(['POST'], 'No route found for "GET http://localhost/webhook/my-hook/'.self::SECRET.'": Method Not Allowed (Allow: POST)', $previous);
        $record = self::process(new LogRecord(
            new \DateTimeImmutable(),
            'request',
            Level::Error,
            'Uncaught PHP Exception: "No route found for "GET http://localhost/webhook/my-hook/'.self::SECRET.'"" at x.php line 1',
            ['exception' => $exception],
            ['url' => '/webhook/my-hook/'.self::SECRET],
        ));

        self::assertStringContainsString('/webhook/my-hook/********', $record->message);
        self::assertSame('/webhook/my-hook/********', $record->extra['url']);
        self::assertStringNotContainsString(self::SECRET, $exception->getMessage());
        self::assertStringNotContainsString(self::SECRET, $previous->getMessage());
        self::assertNoSecret($record);
    }

    public function testUnrelatedRecordsStayTheSame(): void
    {
        $original = new LogRecord(new \DateTimeImmutable(), 'app', Level::Info, 'GET /api/admin/webhook_endpoints/abc token refreshed', ['uri' => '/api/admin/webhook_endpoints/abc']);

        self::assertSame($original, new WebhookSecretRedactionProcessor()($original));
    }

    private static function process(LogRecord $record): LogRecord
    {
        return new WebhookSecretRedactionProcessor()($record);
    }

    private static function assertNoSecret(LogRecord $record): void
    {
        foreach ([new LineFormatter(), new JsonFormatter()] as $formatter) {
            $line = $formatter->format($record);
            self::assertStringNotContainsString(self::SECRET, $line);
            self::assertStringNotContainsString(self::TOKEN, $line);
        }
    }
}
