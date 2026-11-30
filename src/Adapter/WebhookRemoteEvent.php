<?php

// file generated with AI assistance: Claude Code - 2026-11-27 22:08:51 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\Adapter;

use Symfony\Component\RemoteEvent\RemoteEvent;

/**
 * A remote event that also knows when the event happened according to the
 * source (CloudEvents `time`, column `event_time`). The id is the dedupe
 * key of the delivery, the name its CloudEvents `type`.
 */
class WebhookRemoteEvent extends RemoteEvent
{
    /**
     * @param array<mixed> $payload
     */
    public function __construct(
        string $name,
        string $id,
        array $payload,
        private readonly ?\DateTimeImmutable $time = null,
    ) {
        parent::__construct($name, $id, $payload);
    }

    public function getTime(): ?\DateTimeImmutable
    {
        return $this->time;
    }
}
