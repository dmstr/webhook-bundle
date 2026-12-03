<?php

// file generated with AI assistance: Claude Code - 2026-11-27 22:08:51 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\Adapter;

use Dmstr\Webhook\Model\EventContext;
use Symfony\Component\RemoteEvent\RemoteEvent;

/**
 * A remote event that also knows when the event happened according to the
 * source (CloudEvents `time`, column `event_time`) and carries the
 * source-neutral {@see EventContext} for filters and routing. The id is the
 * complete dedupe key of the delivery, the name its CloudEvents `type`,
 * the payload the decoded body (the stored payload stays the raw body).
 *
 * Without a context (e.g. an adapter written before the context existed)
 * the event has {@see EventContext::none()}. Read the context and time of
 * any remote event an adapter returned with {@see self::contextOf()} and
 * {@see self::timeOf()}; they give the same defaults for a plain
 * {@see RemoteEvent}.
 */
class WebhookRemoteEvent extends RemoteEvent
{
    private readonly EventContext $context;

    /**
     * @param array<mixed> $payload
     */
    public function __construct(
        string $name,
        string $id,
        array $payload,
        private readonly ?\DateTimeImmutable $time = null,
        ?EventContext $context = null,
    ) {
        parent::__construct($name, $id, $payload);
        $this->context = $context ?? EventContext::none();
    }

    public function getTime(): ?\DateTimeImmutable
    {
        return $this->time;
    }

    public function getContext(): EventContext
    {
        return $this->context;
    }

    /** The context of any remote event: {@see EventContext::none()} for a plain {@see RemoteEvent}. */
    public static function contextOf(RemoteEvent $event): EventContext
    {
        return $event instanceof self ? $event->getContext() : EventContext::none();
    }

    /** The event time of any remote event: null for a plain {@see RemoteEvent}. */
    public static function timeOf(RemoteEvent $event): ?\DateTimeImmutable
    {
        return $event instanceof self ? $event->getTime() : null;
    }
}

// - revised 2026-12-03 (source-neutral event context)
