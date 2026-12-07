<?php

// file generated with AI assistance: Claude Code - 2026-12-07 14:20:00 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\Tests\Support;

use Dmstr\Webhook\DependencyInjection\OptionalLibraries;
use Dmstr\Webhook\WebhookBundle;

/**
 * Test-only stand-in for the bundle class of dmstr/neuron-ai-bundle, which
 * this package does not install: {@see self::install()} aliases
 * {@see WebhookBundle::NEURON_BUNDLE} to this class, so that
 * {@see OptionalLibraries} finds the marker and a unit test can decide the
 * other conditions of the Neuron agent. Only unit tests of the container
 * decision use it; nothing of neuron-ai-bundle is loaded.
 */
final class NeuronAiBundleStandIn
{
    /** Makes the marker class autoloadable for the rest of the PHPUnit process (idempotent). */
    public static function install(): void
    {
        if (!class_exists(WebhookBundle::NEURON_BUNDLE)) {
            class_alias(self::class, WebhookBundle::NEURON_BUNDLE);
        }
    }
}
