<?php

// file generated with AI assistance: Claude Code - 2026-11-27 21:41:27 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\Secret;

/**
 * The accepted formats of an endpoint secret. Which one a source uses is
 * decided by its adapter's verification strategy; the endpoint accepts
 * either:
 *
 *  - token: at least 32 characters from `A-Z a-z 0-9 _ -` (header token and
 *    secret path segment);
 *  - Standard Webhooks: `whsec_` followed by the base64 of 24 to 64 random
 *    bytes (https://www.standardwebhooks.com/).
 */
final class WebhookSecretFormat
{
    public const int TOKEN_MIN_LENGTH = 32;
    public const int MAX_LENGTH = 512;
    public const string TOKEN_PATTERN = '/^[A-Za-z0-9_-]{32,512}\z/';
    public const string STANDARD_WEBHOOKS_PREFIX = 'whsec_';
    public const int STANDARD_WEBHOOKS_MIN_BYTES = 24;
    public const int STANDARD_WEBHOOKS_MAX_BYTES = 64;

    private function __construct()
    {
    }

    public static function isValid(string $secret): bool
    {
        return self::isToken($secret) || self::isStandardWebhooks($secret);
    }

    public static function isToken(string $secret): bool
    {
        return 1 === preg_match(self::TOKEN_PATTERN, $secret);
    }

    public static function isStandardWebhooks(string $secret): bool
    {
        if (!str_starts_with($secret, self::STANDARD_WEBHOOKS_PREFIX) || \strlen($secret) > self::MAX_LENGTH) {
            return false;
        }

        $bytes = base64_decode(substr($secret, \strlen(self::STANDARD_WEBHOOKS_PREFIX)), true);
        if (false === $bytes) {
            return false;
        }
        $length = \strlen($bytes);

        return $length >= self::STANDARD_WEBHOOKS_MIN_BYTES && $length <= self::STANDARD_WEBHOOKS_MAX_BYTES;
    }
}
