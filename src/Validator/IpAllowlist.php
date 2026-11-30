<?php

// file generated with AI assistance: Claude Code - 2026-11-27 21:41:27 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\Validator;

use Symfony\Component\Validator\Constraint;

/**
 * A list of sender addresses and CIDR ranges ({@see IpAllowlistEntry});
 * an empty list is valid and filters nothing.
 */
#[\Attribute(\Attribute::TARGET_PROPERTY | \Attribute::TARGET_METHOD)]
final class IpAllowlist extends Constraint
{
    public const string INVALID_ENTRY_ERROR = 'b1c7e2a4-6f0d-4c1e-9a53-0e6f2d8b7a11';
    public const string TOO_MANY_ERROR = 'c4d8f3b5-7a1e-4d2f-8b64-1f7a3e9c8b22';

    public const int MAX_ENTRIES = 100;

    public string $invalidEntryMessage = 'The entry {{ value }} is neither an IPv4/IPv6 address nor a CIDR range (e.g. 192.0.2.0/24, 2001:db8::/32).';
    public string $tooManyMessage = 'The allowlist holds at most {{ limit }} entries.';
}
