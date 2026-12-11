<?php

// file generated with AI assistance: Claude Code - 2026-12-10 23:54:34 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\Tests\Support;

use Dmstr\Webhook\DependencyInjection\Compiler\ResolveAnswerWorkerPass;

/**
 * The two forms of the test run with respect to dmstr/neuron-ai-bundle, a
 * development dependency and a suggestion of this package:
 *
 * - "installed" (the package as `composer install` brings it): tests of the
 *   group {@see self::INSTALLED} run the Neuron answer agent end to end
 *   against a faked model provider; a run excludes {@see self::REMOVED}.
 * - "removed" (after `composer remove --dev dmstr/neuron-ai-bundle`): tests
 *   of the group {@see self::REMOVED} prove that the package is absent, so
 *   the container tests show the bundle builds without it; a run excludes
 *   {@see self::INSTALLED}.
 *
 * Every other test runs in both forms. A test of either group asserts its
 * form first and fails in the other one, never skips: a run that does not
 * exclude the other group fails instead of hiding it.
 */
final class NeuronAiBundleForm
{
    public const string INSTALLED = 'neuron-ai-bundle-installed';
    public const string REMOVED = 'neuron-ai-bundle-removed';

    /** Whether dmstr/neuron-ai-bundle is installed (its agent runner is autoloadable). */
    public static function installed(): bool
    {
        return class_exists(ResolveAnswerWorkerPass::NEURON_AGENT_RUNNER);
    }
}
