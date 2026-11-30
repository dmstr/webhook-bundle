<?php

// file generated with AI assistance: Claude Code - 2026-11-30 21:46:11 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\Tests\Unit\Intake;

use Dmstr\Webhook\Intake\IpAllowlistMatcher;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The IP allowlist match without kernel: IPv4 and IPv6 addresses and CIDR
 * ranges, the empty list that filters nothing, an unknown client address.
 */
final class IpAllowlistMatcherTest extends TestCase
{
    /**
     * @return iterable<string, array{string|null, list<string>, bool}>
     */
    public static function cases(): iterable
    {
        yield 'empty list allows any address' => ['203.0.113.9', [], true];
        yield 'empty list allows an unknown address' => [null, [], true];
        yield 'ipv4 address' => ['192.0.2.10', ['192.0.2.10'], true];
        yield 'ipv4 other address' => ['192.0.2.11', ['192.0.2.10'], false];
        yield 'ipv4 cidr inside' => ['192.0.2.200', ['192.0.2.0/24'], true];
        yield 'ipv4 cidr outside' => ['192.0.3.1', ['192.0.2.0/24'], false];
        yield 'ipv6 address' => ['2001:db8::1', ['2001:db8::1'], true];
        yield 'ipv6 cidr inside' => ['2001:db8:ffff::42', ['2001:db8::/32'], true];
        yield 'ipv6 cidr outside' => ['2001:db9::1', ['2001:db8::/32'], false];
        yield 'ipv4 against ipv6 range' => ['192.0.2.1', ['2001:db8::/32'], false];
        yield 'second entry matches' => ['198.51.100.7', ['192.0.2.0/24', '2001:db8::/32', '198.51.100.0/28'], true];
        yield 'unknown address with a list' => [null, ['192.0.2.0/24'], false];
        yield 'empty address with a list' => ['', ['0.0.0.0/0'], false];
    }

    /**
     * @param list<string> $allowlist
     */
    #[DataProvider('cases')]
    public function testAllows(?string $ip, array $allowlist, bool $expected): void
    {
        self::assertSame($expected, new IpAllowlistMatcher()->allows($ip, $allowlist));
    }
}
