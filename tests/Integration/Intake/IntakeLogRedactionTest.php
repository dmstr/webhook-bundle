<?php

// file generated with AI assistance: Claude Code - 2026-11-30 21:46:11 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\Tests\Integration\Intake;

use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Log redaction through the real kernel, without database: requests that
 * never look up an endpoint (a slug that cannot exist, a method other than
 * POST) carry a secret path segment and secret headers. The test log then
 * contains the RouterListener's "Matched route" record and the 405
 * exception record with the segment masked, exactly one rejection line,
 * and neither secret. The same with stored endpoints is
 * {@see WebhookIntakeTest} (group `database`).
 *
 * The requests go to HttpKernel::handle() without kernel.terminate: terminate
 * listeners of a host application may open the database connection.
 */
final class IntakeLogRedactionTest extends KernelTestCase
{
    private string $logFile;
    private int $offset;

    protected function setUp(): void
    {
        self::bootKernel();
        $logsDir = static::getContainer()->getParameter('kernel.logs_dir');
        self::assertIsString($logsDir);
        $this->logFile = $logsDir.'/test.log';
        clearstatcache();
        $this->offset = is_file($this->logFile) ? (int) filesize($this->logFile) : 0;
    }

    public function testRejectedDeliveryWithSecretSegmentAndHeaders(): void
    {
        $secret = bin2hex(random_bytes(20));
        $token = bin2hex(random_bytes(20));

        // Upper case cannot be a slug: 404 before any database access.
        $response = self::handle(Request::create('/webhook/No-Such-Slug/'.$secret, 'POST', server: [
            'HTTP_X_WEBHOOK_TOKEN' => $token,
            'HTTP_X_GITLAB_TOKEN' => $token,
            'HTTP_WEBHOOK_SIGNATURE' => 'v1,'.$token,
            'HTTP_X_REQUEST_ID' => 'req-redaction-1',
            'CONTENT_TYPE' => 'application/json',
        ], content: '{"marker":"payload-must-not-be-logged"}'));

        self::assertSame(404, $response->getStatusCode());
        self::assertSame(['status' => 'rejected', 'reason' => 'unknown_endpoint'], json_decode((string) $response->getContent(), true));

        $log = $this->logSince();
        self::assertStringContainsString('Matched route "dmstr_webhook_intake"', $log);
        self::assertStringContainsString('/webhook/No-Such-Slug/********', $log);
        $lines = array_values(array_filter(explode("\n", $log), static fn (string $line): bool => str_contains($line, 'webhook.WARNING')));
        self::assertCount(1, $lines);
        self::assertStringContainsString('"reason":"unknown_endpoint"', $lines[0]);
        self::assertStringContainsString('"delivery_id":"req-redaction-1"', $lines[0]);
        self::assertStringContainsString('"slug":"No-Such-Slug"', $lines[0]);
        self::assertStringNotContainsString('payload-must-not-be-logged', $log);
        $this->assertNotInWholeLog($secret, $token);
    }

    public function testOtherMethodIs405AndTheSecretIsMasked(): void
    {
        $secret = bin2hex(random_bytes(20));

        foreach (['GET', 'PUT', 'DELETE'] as $method) {
            self::assertSame(405, self::handle(Request::create('/webhook/my-hook/'.$secret, $method))->getStatusCode(), $method);
        }

        $log = $this->logSince();
        self::assertStringContainsString('/webhook/my-hook/********', $log);
        self::assertStringNotContainsString('webhook.WARNING', $log);
        $this->assertNotInWholeLog($secret);
    }

    private static function handle(Request $request): Response
    {
        return self::$kernel->handle($request);
    }

    private function logSince(): string
    {
        clearstatcache();

        return is_file($this->logFile) ? (string) file_get_contents($this->logFile, false, null, $this->offset) : '';
    }

    private function assertNotInWholeLog(string ...$secrets): void
    {
        clearstatcache();
        $log = (string) file_get_contents($this->logFile);
        foreach ($secrets as $secret) {
            self::assertStringNotContainsString($secret, $log);
        }
    }
}
