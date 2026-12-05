<?php

// file generated with AI assistance: Claude Code - 2026-12-05 23:08:54 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\Process;

use Dmstr\ApiConfiguration\Entity\ApiConfiguration;

/**
 * The {@see ProcessEngineInterface} of a kernel without an engine
 * implementation (no FlowableBundle registered): the port stays injectable,
 * and every call fails with {@see ProcessEngineFailure::EnginePortMissing},
 * before the connection is looked at.
 */
final class MissingProcessEngine implements ProcessEngineInterface
{
    public function deploy(?ApiConfiguration $connection, string $resourceName, string $content, string $processDefinitionKey): ProcessDeployment
    {
        throw ProcessEngineException::of(ProcessEngineFailure::EnginePortMissing, ProcessEngineCall::Deploy);
    }

    public function start(?ApiConfiguration $connection, string $processDefinitionKey, string $businessKey, array $variables): string
    {
        throw ProcessEngineException::of(ProcessEngineFailure::EnginePortMissing, ProcessEngineCall::Start);
    }

    public function findInstances(?ApiConfiguration $connection, string $processDefinitionKey, string $businessKey): array
    {
        throw ProcessEngineException::of(ProcessEngineFailure::EnginePortMissing, ProcessEngineCall::FindInstances);
    }
}
