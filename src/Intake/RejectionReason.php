<?php

// file generated with AI assistance: Claude Code - 2026-11-27 22:08:51 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\Intake;

/**
 * Why the intake rejected a delivery: the `reason` of the rejection log line
 * on the channel `webhook` and of the response body, with the status code.
 * Listed in the order the intake checks them.
 */
enum RejectionReason: string
{
    /** Unknown or inactive slug, or the source adapter is disabled. */
    case UnknownEndpoint = 'unknown_endpoint';
    /** The client address is outside the endpoint's non-empty IP allowlist. */
    case IpNotAllowed = 'ip_not_allowed';
    /** The body exceeds the endpoint's effective body cap. */
    case BodyTooLarge = 'body_too_large';
    /** The endpoint's deliveries per minute are used up. */
    case RateLimited = 'rate_limited';
    /** The adapter's verification strategy rejected the credential. */
    case VerificationFailed = 'verification_failed';

    public function statusCode(): int
    {
        return match ($this) {
            self::UnknownEndpoint => 404,
            self::IpNotAllowed => 403,
            self::BodyTooLarge => 413,
            self::RateLimited => 429,
            self::VerificationFailed => 401,
        };
    }
}
