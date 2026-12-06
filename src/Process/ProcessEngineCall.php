<?php

// file generated with AI assistance: Claude Code - 2026-12-05 23:08:54 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\Process;

/**
 * The calls of the {@see ProcessEngineInterface}, named in a
 * {@see ProcessEngineException}.
 */
enum ProcessEngineCall: string
{
    case Deploy = 'deploy';
    case Start = 'start';
    case FindInstances = 'find_instances';
}
