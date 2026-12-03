<?php

// file generated with AI assistance: Claude Code - 2026-12-03 18:24:37 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\Model;

/**
 * How a webhook endpoint treats its events after they are stored.
 *
 * - {@see self::Process}: allowlist, rate limit per actor, confidentiality
 *   and noise filters, then routing to a process.
 * - {@see self::Handler}: every new event goes once to the delivery handlers
 *   of the application, which set its terminal status.
 *
 * {@see \Dmstr\Webhook\Entity\WebhookEndpoint} stores the value as a string
 * (`mode`); there is no default, an endpoint names its mode when it is
 * created.
 */
enum EndpointMode: string
{
    case Process = 'process';
    case Handler = 'handler';

    /**
     * The values, in declaration order.
     *
     * @return list<string>
     */
    public static function values(): array
    {
        return array_map(static fn (self $mode): string => $mode->value, self::cases());
    }
}
