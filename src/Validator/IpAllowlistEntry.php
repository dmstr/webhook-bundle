<?php

// file generated with AI assistance: Claude Code - 2026-11-27 21:41:27 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\Validator;

/**
 * One entry of an endpoint's sender IP allowlist: an IPv4 or IPv6 address,
 * or a CIDR range of either (`192.0.2.0/24`, `2001:db8::/32`). The intake
 * matches the client address against the entries with
 * {@see \Symfony\Component\HttpFoundation\IpUtils::checkIp()}, which takes
 * the same forms.
 */
final class IpAllowlistEntry
{
    private function __construct()
    {
    }

    public static function isValid(string $entry): bool
    {
        if ('' === $entry || $entry !== trim($entry)) {
            return false;
        }

        $parts = explode('/', $entry);
        if (\count($parts) > 2) {
            return false;
        }

        $address = $parts[0];
        if (false !== filter_var($address, \FILTER_VALIDATE_IP, \FILTER_FLAG_IPV4)) {
            $maxPrefix = 32;
        } elseif (false !== filter_var($address, \FILTER_VALIDATE_IP, \FILTER_FLAG_IPV6)) {
            $maxPrefix = 128;
        } else {
            return false;
        }

        if (1 === \count($parts)) {
            return true;
        }

        $prefix = $parts[1];

        return 1 === preg_match('/^(0|[1-9][0-9]{0,2})\z/', $prefix) && (int) $prefix <= $maxPrefix;
    }
}
