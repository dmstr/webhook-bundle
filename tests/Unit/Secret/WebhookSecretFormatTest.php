<?php

// file generated with AI assistance: Claude Code - 2026-11-30 21:46:11 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\Tests\Unit\Secret;

use Dmstr\Webhook\Secret\WebhookSecretFormat;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The accepted secret formats: tokens of at least 32 characters from
 * `A-Za-z0-9_-` and Standard Webhooks secrets (`whsec_` + base64 of 24 to
 * 64 bytes). No kernel, no database.
 */
final class WebhookSecretFormatTest extends TestCase
{
    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function secrets(): iterable
    {
        yield '32 token characters' => [str_repeat('aZ0_-', 6).'xy', true];
        yield '31 token characters' => [str_repeat('a', 31), false];
        yield 'long token' => [str_repeat('A', 200), true];
        yield 'token over 512' => [str_repeat('A', 513), false];
        yield 'token with a space' => [str_repeat('a', 32).' ', false];
        yield 'token with a dot' => [str_repeat('a', 32).'.', false];
        yield 'token with a newline' => [str_repeat('a', 32)."\n", false];
        yield 'standard webhooks 24 bytes' => ['whsec_'.base64_encode(str_repeat("\x01", 24)), true];
        yield 'standard webhooks 32 bytes' => ['whsec_MfKQ9r8GKYqrTwjUPD8ILPZIo2LaLaSw', true];
        yield 'standard webhooks 64 bytes' => ['whsec_'.base64_encode(str_repeat("\xff", 64)), true];
        yield 'standard webhooks 16 bytes' => ['whsec_'.base64_encode(str_repeat("\x01", 16)), false];
        yield 'standard webhooks 65 bytes' => ['whsec_'.base64_encode(str_repeat("\x01", 65)), false];
        yield 'standard webhooks not base64' => ['whsec_'.str_repeat('*', 40), false];
        yield 'empty' => ['', false];
        yield 'the mask' => ['********', false];
    }

    #[DataProvider('secrets')]
    public function testFormat(string $secret, bool $valid): void
    {
        self::assertSame($valid, WebhookSecretFormat::isValid($secret));
    }
}
