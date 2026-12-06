<?php

// file generated with AI assistance: Claude Code - 2026-12-05 23:08:54 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\Process;

/**
 * A process instance found by {@see ProcessEngineInterface::findInstances()}:
 * running or finished, with its process variables (name => value as the
 * engine returns it).
 */
final readonly class ProcessInstance
{
    /**
     * @param array<string, mixed> $variables
     */
    public function __construct(
        public string $id,
        public string $businessKey,
        public bool $finished,
        public array $variables,
    ) {
    }

    /** The value of a process variable, null when the instance has none of that name. */
    public function variable(string $name): mixed
    {
        return $this->variables[$name] ?? null;
    }
}
