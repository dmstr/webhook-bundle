<?php

// file generated with AI assistance: Claude Code - 2026-12-05 23:08:54 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\Process;

/**
 * The result of {@see ProcessEngineInterface::deploy()}: whether a new
 * deployment was created ({@see self::$deployed}) or the latest deployed
 * definition of the key already has the same content (`false`, nothing was
 * deployed), the deployment that holds the definition, and the definition's
 * id and version where the engine names them.
 */
final readonly class ProcessDeployment
{
    public function __construct(
        public bool $deployed,
        public string $deploymentId,
        public ?string $definitionId = null,
        public ?int $definitionVersion = null,
    ) {
    }
}
