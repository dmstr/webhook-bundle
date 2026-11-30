<?php

// file generated with AI assistance: Claude Code - 2026-11-27 21:41:27 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\Adapter;

/**
 * Marks a service as the adapter of one webhook source (the endpoint's
 * `sourceType`). Autoconfiguration tags it `dmstr_webhook.adapter` with the
 * attribute `source`; when the source is not enabled in the bundle
 * configuration (`dmstr_webhook.adapters`), the service is removed from the
 * container, so a disabled adapter registers nothing.
 */
#[\Attribute(\Attribute::TARGET_CLASS)]
final readonly class AsWebhookAdapter
{
    public function __construct(
        public string $source,
    ) {
    }
}
