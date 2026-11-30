<?php

// file generated with AI assistance: Claude Code - 2026-11-30 21:46:11 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\Tests\Unit\Validator;

use Dmstr\Webhook\Validator\IpAllowlistEntry;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\IpUtils;

/**
 * Entries of the sender IP allowlist: IPv4 and IPv6 addresses and CIDR
 * ranges; every valid entry is understood by IpUtils::checkIp(), which the
 * intake matches with. No kernel, no database.
 */
final class IpAllowlistEntryTest extends TestCase
{
    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function entries(): iterable
    {
        yield 'ipv4 address' => ['192.0.2.10', true];
        yield 'ipv4 cidr' => ['192.0.2.0/24', true];
        yield 'ipv4 /32' => ['192.0.2.10/32', true];
        yield 'ipv4 /0' => ['0.0.0.0/0', true];
        yield 'ipv4 /33' => ['192.0.2.0/33', false];
        yield 'ipv4 octet out of range' => ['192.0.2.256', false];
        yield 'ipv4 leading zero prefix' => ['192.0.2.0/024', false];
        yield 'ipv6 address' => ['2001:db8::1', true];
        yield 'ipv6 cidr' => ['2001:db8::/32', true];
        yield 'ipv6 /128' => ['2001:db8::1/128', true];
        yield 'ipv6 /129' => ['2001:db8::/129', false];
        yield 'ipv4-mapped ipv6' => ['::ffff:192.0.2.1', true];
        yield 'hostname' => ['gitlab.example.com', false];
        yield 'empty' => ['', false];
        yield 'empty prefix' => ['192.0.2.0/', false];
        yield 'two prefixes' => ['192.0.2.0/24/8', false];
        yield 'surrounding space' => [' 192.0.2.10', false];
        yield 'negative prefix' => ['192.0.2.0/-1', false];
    }

    #[DataProvider('entries')]
    public function testEntry(string $entry, bool $valid): void
    {
        self::assertSame($valid, IpAllowlistEntry::isValid($entry));
    }

    public function testValidEntriesMatchWithIpUtils(): void
    {
        self::assertTrue(IpUtils::checkIp('192.0.2.77', ['192.0.2.0/24']));
        self::assertFalse(IpUtils::checkIp('192.0.3.77', ['192.0.2.0/24']));
        self::assertTrue(IpUtils::checkIp('2001:db8::abcd', ['2001:db8::/32']));
        self::assertFalse(IpUtils::checkIp('2001:db9::1', ['2001:db8::/32']));
        self::assertTrue(IpUtils::checkIp('192.0.2.10', ['192.0.2.10']));
    }
}
