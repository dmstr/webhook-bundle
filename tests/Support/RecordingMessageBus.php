<?php

// file generated with AI assistance: Claude Code - 2026-12-05 23:45:29 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\Tests\Support;

use Dmstr\Webhook\Classifier\ClassifyEvent;
use Dmstr\Webhook\Process\Start\StartProcess;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Test-only message bus of the intake without kernel ({@see IntakeHarness}):
 * records every dispatched message in order ({@see self::$messages}) and
 * handles nothing. {@see self::failWith()} makes every following dispatch
 * throw (a transport that is down), after recording the attempt in
 * {@see self::$attempts}.
 */
final class RecordingMessageBus implements MessageBusInterface
{
    /** @var list<object> the messages dispatched successfully, in order */
    public array $messages = [];

    /** Every dispatch, failed ones included. */
    public int $attempts = 0;

    private ?\Throwable $failure = null;

    public function dispatch(object $message, array $stamps = []): Envelope
    {
        ++$this->attempts;
        if (null !== $this->failure) {
            throw $this->failure;
        }
        $this->messages[] = $message;

        return Envelope::wrap($message, $stamps);
    }

    /** Makes every following dispatch throw $failure; null dispatches again. */
    public function failWith(?\Throwable $failure): self
    {
        $this->failure = $failure;

        return $this;
    }

    /**
     * The event ids of the dispatched start messages, in order.
     *
     * @return list<string>
     */
    public function startEventIds(): array
    {
        $ids = [];
        foreach ($this->messages as $message) {
            if ($message instanceof StartProcess) {
                $ids[] = $message->eventId;
            }
        }

        return $ids;
    }

    /**
     * The event ids of the dispatched classify messages, in order.
     *
     * @return list<string>
     */
    public function classifyEventIds(): array
    {
        $ids = [];
        foreach ($this->messages as $message) {
            if ($message instanceof ClassifyEvent) {
                $ids[] = $message->eventId;
            }
        }

        return $ids;
    }
}

// - revised 2026-12-08 (event ids of the classify messages)
