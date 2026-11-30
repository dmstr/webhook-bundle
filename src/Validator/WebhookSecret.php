<?php

// file generated with AI assistance: Claude Code - 2026-11-27 21:41:27 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\Validator;

use Symfony\Component\Validator\Constraint;

/**
 * The write-only secret of a {@see \Dmstr\Webhook\Entity\WebhookEndpoint}:
 * required when the endpoint has none stored yet, not removable (`null`),
 * and a new value must have one of the formats of
 * {@see \Dmstr\Webhook\Secret\WebhookSecretFormat}.
 */
#[\Attribute(\Attribute::TARGET_PROPERTY)]
final class WebhookSecret extends Constraint
{
    public const string REQUIRED_ERROR = 'd2e9a4c6-8b2f-4e3a-9c75-2a8b4f0d9c33';
    public const string REMOVAL_ERROR = 'e3fab5d7-9c3a-4f4b-8d86-3b9c5a1eac44';
    public const string FORMAT_ERROR = 'f40bc6e8-ad4b-4a5c-9e97-4cad6b2fbd55';

    public string $requiredMessage = 'An endpoint needs a secret.';
    public string $removalMessage = 'The secret cannot be removed; send a new one to rotate it, or deactivate the endpoint.';
    public string $formatMessage = 'The secret must be at least 32 characters from A-Z, a-z, 0-9, "_" and "-", or a Standard Webhooks secret ("whsec_" followed by the base64 of 24 to 64 bytes).';
}
