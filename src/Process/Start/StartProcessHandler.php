<?php

// file generated with AI assistance: Claude Code - 2026-12-05 23:45:29 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\Process\Start;

use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Messenger handler of {@see StartProcess}: runs {@see ProcessStarter::start()}
 * for the event of the message, in the worker that consumes the transport
 * {@see \Dmstr\Webhook\WebhookBundle::TRANSPORT}, never in the request.
 *
 * Nothing to do and a lost claim end the message successfully. A failure is
 * the starter's {@see ProcessStartFailedException} (category only), which
 * Messenger retries with the transport's retry strategy, unless it is an
 * {@see UnrecoverableProcessStartException}; after the last attempt
 * {@see ProcessStartFailureListener} sets the event to `failed`.
 */
#[AsMessageHandler]
final readonly class StartProcessHandler
{
    public function __construct(private ProcessStarter $starter)
    {
    }

    public function __invoke(StartProcess $message): void
    {
        $this->starter->start($message->eventId);
    }
}
