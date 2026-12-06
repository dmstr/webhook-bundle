<?php

// file generated with AI assistance: Claude Code - 2026-12-05 23:45:29 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\Tests\Support;

/**
 * A message of the host application in the test kernel's variant
 * `TestKernel::ENV_DEFAULT_TRANSPORT`, routed to the host's own transport:
 * the bundle's routing of its start message must survive the host's
 * routing of other messages. No handler; it is only sent.
 */
final readonly class HostTestMessage
{
    public function __construct(public string $value = 'host')
    {
    }
}
