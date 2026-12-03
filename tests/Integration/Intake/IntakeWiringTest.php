<?php

// file generated with AI assistance: Claude Code - 2026-11-30 21:46:11 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\Tests\Integration\Intake;

use Dmstr\Webhook\Adapter\WebhookAdapterRegistry;
use Dmstr\Webhook\Controller\WebhookIntakeController;
use Dmstr\Webhook\Intake\DeliveryHandOff;
use Dmstr\Webhook\Intake\EventStatusTransition;
use Dmstr\Webhook\Log\WebhookSecretRedactionProcessor;
use Dmstr\Webhook\Tests\Support\RecordingDeliveryHandler;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Routing\RouterInterface;

/**
 * Wiring of the intake in the test kernel, without database: the route
 * (POST only, optional secret), the adapter registry with the three
 * sources the test kernel enables, the hand-off listener, the status
 * transition service, the console twin and the redaction processor.
 */
final class IntakeWiringTest extends KernelTestCase
{
    public function testRoute(): void
    {
        /** @var RouterInterface $router */
        $router = self::getContainer()->get('router');
        $route = $router->getRouteCollection()->get(WebhookIntakeController::ROUTE);

        self::assertNotNull($route);
        self::assertSame('/webhook/{slug}/{secret}', $route->getPath());
        self::assertSame(['POST'], $route->getMethods());
        self::assertNull($route->getDefault('secret'));
        self::assertSame(WebhookIntakeController::class, $route->getDefault('_controller'));

        self::assertSame('/webhook/my-hook', $router->generate(WebhookIntakeController::ROUTE, ['slug' => 'my-hook']));
    }

    public function testRegistryHasTheEnabledSourcesOnly(): void
    {
        $registry = self::getContainer()->get(WebhookAdapterRegistry::class);

        foreach (['basecamp4', 'gitlab', 'passthrough', 'passthrough_path', 'standard_webhooks'] as $source) {
            self::assertTrue($registry->has($source), $source);
            self::assertNotNull($registry->get($source), $source);
        }
        self::assertFalse($registry->has('not_enabled'));
        self::assertNull($registry->get('not_enabled'));
    }

    public function testHandOffListensOnTerminate(): void
    {
        // The dispatcher's getListeners() would instantiate every lazy
        // terminate listener, some of which may need the database; the
        // attribute and the service are checked instead.
        self::assertInstanceOf(DeliveryHandOff::class, self::getContainer()->get(DeliveryHandOff::class));
        $attributes = new \ReflectionMethod(DeliveryHandOff::class, 'onTerminate')->getAttributes(AsEventListener::class);
        self::assertCount(1, $attributes);
        self::assertSame(KernelEvents::TERMINATE, $attributes[0]->newInstance()->event);
    }

    public function testStatusTransitionServiceAndHandlerTag(): void
    {
        $container = self::getContainer();
        self::assertInstanceOf(EventStatusTransition::class, $container->get(EventStatusTransition::class));
        // The test kernel's recording handler is tagged through autoconfiguration.
        $handlers = iterator_to_array((fn (): iterable => $this->handlers)->call($container->get(DeliveryHandOff::class)), false);
        self::assertCount(1, $handlers);
        self::assertInstanceOf(RecordingDeliveryHandler::class, $handlers[0]);
    }

    public function testConsoleTwinIsRegistered(): void
    {
        $command = new Application(self::bootKernel())->find('webhook:deliver');
        $definition = $command->getDefinition();

        self::assertSame(['slug', 'file'], array_keys($definition->getArguments()));
        foreach (['header', 'secret', 'ip'] as $option) {
            self::assertTrue($definition->hasOption($option), $option);
        }
        self::assertTrue($definition->getOption('header')->isArray());
    }

    public function testConsoleTwinRejectsWithoutDatabase(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'webhook');
        self::assertIsString($file);
        file_put_contents($file, '{}');
        $tester = new CommandTester(new Application(self::bootKernel())->find('webhook:deliver'));

        try {
            // Upper case cannot be a slug: 404 before any database access.
            self::assertSame(1, $tester->execute(['slug' => 'NOT-A-SLUG', 'file' => $file, '--header' => ['X-Webhook-Token: x']]));
            self::assertSame('404 {"status":"rejected","reason":"unknown_endpoint"}', trim($tester->getDisplay()));

            self::assertSame(2, $tester->execute(['slug' => 'my-hook', 'file' => $file, '--ip' => 'not-an-ip']));
            self::assertSame(2, $tester->execute(['slug' => 'my-hook', 'file' => $file, '--header' => ['no colon']]));
        } finally {
            unlink($file);
        }
        self::assertSame(2, $tester->execute(['slug' => 'my-hook', 'file' => $file]));
    }

    public function testRedactionProcessorIsRegistered(): void
    {
        self::assertTrue(self::getContainer()->has(WebhookSecretRedactionProcessor::class));
    }
}

// - revised 2026-12-03 (status transition service, delivery handler tag)
// - revised 2026-12-03 (a source that is never enabled for the disabled-adapter case, gitlab is a shipped adapter now)
// - revised 2026-12-03 (Basecamp 4 adapter in the registry)
