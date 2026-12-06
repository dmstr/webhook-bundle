<?php

// file generated with AI assistance: Claude Code - 2026-12-05 23:45:29 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\Tests\Support;

use Dmstr\Webhook\Process\Start\StartProcess;
use Dmstr\Webhook\Tests\Kernel\TestKernel;
use PHPUnit\Framework\Assert;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Event\WorkerMessageFailedEvent;
use Symfony\Component\Messenger\Event\WorkerRunningEvent;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;
use Symfony\Component\Messenger\Worker;

/**
 * Runs the messages of the test kernel's transport `webhook` (in memory)
 * through a real Messenger {@see Worker}: the container's bus (the bundle's
 * handler), the container's event dispatcher (Messenger's retry listener with
 * the transport's retry strategy, the error-details listener, the bundle's
 * failure listener). The worker stops as soon as no message is available.
 *
 * A retried message is sent back with a delay; the in-memory transport keeps
 * it hidden until the frozen `clock` of the test kernel passes the delay, so
 * a test advances the clock ({@see self::advance()}) between two runs and
 * sees each attempt on its own. {@see self::$failures} keeps the throwable
 * and `willRetry()` of every failed attempt.
 */
final class TransportDrain
{
    /** @var list<array{throwable: \Throwable, willRetry: bool}> */
    public array $failures = [];

    public function __construct(private readonly ContainerInterface $container)
    {
    }

    public function transport(): InMemoryTransport
    {
        $transport = $this->container->get(TestKernel::TRANSPORT_SERVICE);
        Assert::assertInstanceOf(InMemoryTransport::class, $transport);

        return $transport;
    }

    /**
     * The event ids of every start message sent to the transport so far
     * (retries included), in order.
     *
     * @return list<string>
     */
    public function sentEventIds(): array
    {
        return self::eventIds($this->transport()->getSent());
    }

    /**
     * Handles every available message; returns the number of messages the
     * worker took from the transport.
     */
    public function run(int $limit = 20): int
    {
        $bus = $this->container->get('messenger.default_bus');
        Assert::assertInstanceOf(MessageBusInterface::class, $bus);
        $dispatcher = $this->container->get('event_dispatcher');
        Assert::assertInstanceOf(EventDispatcherInterface::class, $dispatcher);

        $handled = 0;
        $onRunning = static function (WorkerRunningEvent $event) use (&$handled, $limit): void {
            if (!$event->isWorkerIdle()) {
                ++$handled;
            }
            if ($event->isWorkerIdle() || $handled >= $limit) {
                $event->getWorker()->stop();
            }
        };
        // After Messenger's retry listener (priority 100), which decides willRetry().
        $onFailed = function (WorkerMessageFailedEvent $event): void {
            $this->failures[] = ['throwable' => $event->getThrowable(), 'willRetry' => $event->willRetry()];
        };
        $dispatcher->addListener(WorkerRunningEvent::class, $onRunning);
        $dispatcher->addListener(WorkerMessageFailedEvent::class, $onFailed, -100);
        try {
            new Worker([TestKernel::MESSENGER_TRANSPORT => $this->transport()], $bus, $dispatcher)->run(['sleep' => 0]);
        } finally {
            $dispatcher->removeListener(WorkerRunningEvent::class, $onRunning);
            $dispatcher->removeListener(WorkerMessageFailedEvent::class, $onFailed);
        }

        return $handled;
    }

    /** Moves the frozen clock of the test kernel on, past the delay of a retry. */
    public function advance(int $seconds = 60): void
    {
        $clock = $this->container->get('clock');
        Assert::assertInstanceOf(MockClock::class, $clock);
        $clock->sleep($seconds);
    }

    /**
     * @param iterable<Envelope> $envelopes
     *
     * @return list<string>
     */
    public static function eventIds(iterable $envelopes): array
    {
        $ids = [];
        foreach ($envelopes as $envelope) {
            $message = $envelope->getMessage();
            if ($message instanceof StartProcess) {
                $ids[] = $message->eventId;
            }
        }

        return $ids;
    }
}
