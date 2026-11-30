<?php

// file generated with AI assistance: Claude Code - 2026-11-27 22:08:51 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\Intake;

use Symfony\Component\HttpFoundation\IpUtils;

/**
 * Matches the client address against an endpoint's IP allowlist (IPv4 and
 * IPv6 addresses and CIDR ranges, {@see \Dmstr\Webhook\Validator\IpAllowlistEntry}).
 * An empty list filters nothing; with a non-empty list an unknown address
 * (null) is not allowed.
 *
 * The address must come from `Request::getClientIp()`, which follows
 * `X-Forwarded-For` only from trusted proxies (`SYMFONY_TRUSTED_PROXIES`),
 * never from a raw header.
 */
final class IpAllowlistMatcher
{
    /**
     * @param list<string> $allowlist
     */
    public function allows(?string $clientIp, array $allowlist): bool
    {
        if ([] === $allowlist) {
            return true;
        }
        if (null === $clientIp || '' === $clientIp) {
            return false;
        }

        return IpUtils::checkIp($clientIp, $allowlist);
    }
}
