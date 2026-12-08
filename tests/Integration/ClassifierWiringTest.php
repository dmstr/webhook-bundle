<?php

// file generated with AI assistance: Claude Code - 2026-12-08 10:00:35 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\Tests\Integration;

use Dmstr\Webhook\Classifier\Agent\ClassifierAgentInterface;
use Dmstr\Webhook\Classifier\Agent\Neuron\NeuronClassifierAgent;
use Dmstr\Webhook\Classifier\ClassificationCatchUp;
use Dmstr\Webhook\Classifier\ClassificationFailureListener;
use Dmstr\Webhook\Classifier\ClassifyEvent;
use Dmstr\Webhook\Classifier\ClassifyEventHandler;
use Dmstr\Webhook\Classifier\EventClassifier;
use Dmstr\Webhook\Intake\WebhookIntake;
use Dmstr\Webhook\Process\Start\ProcessStartCatchUp;
use Dmstr\Webhook\Tests\Kernel\TestKernel;
use Dmstr\Webhook\Tests\Support\FakeClassifierAgent;
use Dmstr\Webhook\WebhookBundle;
use Monolog\Logger;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\Messenger\Event\WorkerMessageFailedEvent;
use Symfony\Component\Messenger\Exception\NoHandlerForMessageException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;
use Symfony\Component\Messenger\Stamp\ReceivedStamp;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;

/**
 * The classifier worker in the container of a host application, without
 * database: with the host's classifier agent ({@see TestKernel::ENV_CLASSIFIER})
 * the classifier, its message handler and failure listener are wired, the
 * intake and the catch-up have a classifier available, the classify message
 * goes to the transport `webhook` and is not handled in the request; in
 * every other variant (no classifier agent) none of the worker is there,
 * both flags are false and the container builds.
 */
final class ClassifierWiringTest extends KernelTestCase
{
    public function testTheWorkerWithTheHostsClassifierAgent(): void
    {
        self::bootKernel(['environment' => TestKernel::ENV_CLASSIFIER]);
        $container = self::getContainer();

        $agent = $container->get(ClassifierAgentInterface::class);
        self::assertInstanceOf(FakeClassifierAgent::class, $agent);
        self::assertFalse($container->has(NeuronClassifierAgent::class));
        $classifier = $container->get(EventClassifier::class);
        self::assertInstanceOf(EventClassifier::class, $classifier);
        self::assertSame($agent, self::property($classifier, 'agent'));
        self::assertSame(EventClassifier::DEFAULT_CLAIM_LEASE, self::property($classifier, 'claimLease'));
        self::assertSame($container->get('clock'), self::property($classifier, 'clock'));
        $logger = self::property($classifier, 'webhookLogger');
        self::assertInstanceOf(Logger::class, $logger);
        self::assertSame(WebhookBundle::LOG_CHANNEL, $logger->getName());

        self::assertTrue(self::intakeHasClassifier());
        $catchUp = $container->get(ClassificationCatchUp::class);
        self::assertInstanceOf(ClassificationCatchUp::class, $catchUp);
        self::assertTrue($catchUp->classifierAvailable);
        self::assertSame($catchUp, self::property(self::startCatchUp(), 'classifications'));

        // Sent to the transport `webhook`, not handled in the request.
        $transport = $container->get(TestKernel::TRANSPORT_SERVICE);
        self::assertInstanceOf(InMemoryTransport::class, $transport);
        $eventId = '0193a5b0-0000-7000-8000-0000000000dd';
        $envelope = self::bus()->dispatch(new ClassifyEvent($eventId));
        self::assertSame([], $envelope->all(HandledStamp::class));
        $sent = $transport->getSent();
        self::assertCount(1, $sent);
        self::assertEquals(new ClassifyEvent($eventId), $sent[0]->getMessage());

        // A received message is handled by the bundle's handler: nothing to
        // do for an invalid id (no database), and no call of the agent.
        $handled = self::bus()->dispatch(new ClassifyEvent('not-a-uuid'), [new ReceivedStamp(TestKernel::MESSENGER_TRANSPORT)])->all(HandledStamp::class);
        self::assertCount(1, $handled);
        self::assertInstanceOf(HandledStamp::class, $handled[0]);
        self::assertStringStartsWith(ClassifyEventHandler::class, $handled[0]->getHandlerName());
        self::assertSame(0, $agent->calls());

        // The failure listener, after Messenger's retry listener.
        $listeners = self::failureListeners();
        self::assertCount(1, $listeners);
        $dispatcher = $container->get('event_dispatcher');
        self::assertInstanceOf(EventDispatcherInterface::class, $dispatcher);
        self::assertSame(0, $dispatcher->getListenerPriority(WorkerMessageFailedEvent::class, $listeners[0]));
    }

    /** @return iterable<string, array{string}> */
    public static function variantsWithoutClassifier(): iterable
    {
        foreach ([
            TestKernel::ENV_WITH_VOTER,
            TestKernel::ENV_NO_VOTER,
            TestKernel::ENV_NO_CLOCK,
            TestKernel::ENV_MINIMAL,
            TestKernel::ENV_NO_GITLAB_LIBRARY,
            TestKernel::ENV_GITLAB_OFF,
            TestKernel::ENV_REPLY_TRANSPORT,
            TestKernel::ENV_FLOWABLE,
            TestKernel::ENV_FAKE_ENGINE,
            TestKernel::ENV_DEFAULT_TRANSPORT,
            TestKernel::ENV_CATCH_UP,
            TestKernel::ENV_ANSWER,
            TestKernel::ENV_ANSWER_GITLAB_OFF,
            TestKernel::ENV_ANSWER_NO_GITLAB_LIBRARY,
        ] as $environment) {
            yield $environment => [$environment];
        }
    }

    #[DataProvider('variantsWithoutClassifier')]
    public function testNoWorkerWithoutAClassifierAgent(string $environment): void
    {
        self::bootKernel(['environment' => $environment]);
        $container = self::getContainer();

        self::assertFalse($container->has(ClassifierAgentInterface::class));
        // dmstr/neuron-ai-bundle is not installed with this package.
        self::assertFalse($container->has(NeuronClassifierAgent::class));
        foreach ([EventClassifier::class, ClassifyEventHandler::class, ClassificationFailureListener::class] as $id) {
            self::assertFalse($container->has($id), $id);
        }
        self::assertSame([], self::failureListeners());
        self::assertFalse(self::intakeHasClassifier());

        // The catch-up of the classification stays, for the expiry only.
        $catchUp = $container->get(ClassificationCatchUp::class);
        self::assertInstanceOf(ClassificationCatchUp::class, $catchUp);
        self::assertFalse($catchUp->classifierAvailable);
        self::assertSame($catchUp, self::property(self::startCatchUp(), 'classifications'));
    }

    public function testAReceivedClassifyMessageHasNoHandlerWithoutAClassifierAgent(): void
    {
        self::bootKernel();

        $this->expectException(NoHandlerForMessageException::class);

        self::bus()->dispatch(new ClassifyEvent('not-a-uuid'), [new ReceivedStamp(TestKernel::MESSENGER_TRANSPORT)]);
    }

    private static function intakeHasClassifier(): bool
    {
        $intake = self::getContainer()->get(WebhookIntake::class);
        self::assertInstanceOf(WebhookIntake::class, $intake);

        return true === self::property($intake, 'classifierAvailable');
    }

    private static function startCatchUp(): ProcessStartCatchUp
    {
        $catchUp = self::getContainer()->get(ProcessStartCatchUp::class);
        self::assertInstanceOf(ProcessStartCatchUp::class, $catchUp);

        return $catchUp;
    }

    /** @return list<mixed> the registered listeners of the classifier's failure listener */
    private static function failureListeners(): array
    {
        $dispatcher = self::getContainer()->get('event_dispatcher');
        self::assertInstanceOf(EventDispatcherInterface::class, $dispatcher);

        return array_values(array_filter(
            $dispatcher->getListeners(WorkerMessageFailedEvent::class),
            static fn (mixed $listener): bool => \is_array($listener) && $listener[0] instanceof ClassificationFailureListener,
        ));
    }

    private static function bus(): MessageBusInterface
    {
        $bus = self::getContainer()->get('messenger.default_bus');
        self::assertInstanceOf(MessageBusInterface::class, $bus);

        return $bus;
    }

    /** A private property of a service, read through reflection. */
    private static function property(object $service, string $name): mixed
    {
        return new \ReflectionProperty($service, $name)->getValue($service);
    }
}

// - revised 2026-12-08 (no Neuron classifier agent without dmstr/neuron-ai-bundle)
