<?php

// file generated with AI assistance: Claude Code - 2026-11-27 21:41:27 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\Validator;

use Symfony\Component\Validator\Constraint;

/**
 * The source type of an endpoint names an adapter that is enabled in the
 * bundle configuration (`dmstr_webhook.enabled_adapters`).
 */
#[\Attribute(\Attribute::TARGET_PROPERTY)]
final class EnabledSourceType extends Constraint
{
    public const string NOT_ENABLED_ERROR = '05cd7f09-be5c-4b6d-8fa8-5dbe7c30ce66';

    public string $message = 'The source type {{ value }} is not an enabled adapter; enabled: {{ enabled }}.';
}
