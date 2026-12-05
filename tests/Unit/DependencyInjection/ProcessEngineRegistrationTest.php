<?php

// file generated with AI assistance: Claude Code - 2026-12-05 23:08:54 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\Tests\Unit\DependencyInjection;

use Dmstr\Flowable\FlowableBundle;
use Dmstr\Webhook\Process\Flowable\FlowableProcessEngine;
use Dmstr\Webhook\Process\MissingProcessEngine;
use Dmstr\Webhook\Process\ProcessDeployment;
use Dmstr\Webhook\Process\ProcessEngineException;
use Dmstr\Webhook\Process\ProcessEngineInterface;
use Dmstr\Webhook\Process\ProcessInstance;
use Dmstr\Webhook\WebhookBundle;
use PHPUnit\Framework\TestCase;
use Symfony\Bundle\FrameworkBundle\FrameworkBundle;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * The implementation behind the process engine port, decided by the
 * registered bundles (`kernel.bundles`), not by the installed packages: the
 * Flowable implementation only with FlowableBundle, the missing
 * implementation otherwise. No kernel, no database.
 */
final class ProcessEngineRegistrationTest extends TestCase
{
    public function testTheFlowableEngineWithFlowableBundle(): void
    {
        $container = self::load(['FrameworkBundle' => FrameworkBundle::class, 'FlowableBundle' => FlowableBundle::class]);

        self::assertSame(FlowableProcessEngine::class, (string) $container->getAlias(ProcessEngineInterface::class));
        self::assertTrue($container->getDefinition(FlowableProcessEngine::class)->isAutowired());
        self::assertFalse($container->hasDefinition(MissingProcessEngine::class));
    }

    public function testTheMissingEngineWithoutFlowableBundle(): void
    {
        // Installed (a hard requirement), but not registered.
        self::assertTrue(class_exists(FlowableBundle::class));
        $container = self::load(['FrameworkBundle' => FrameworkBundle::class]);

        self::assertSame(MissingProcessEngine::class, (string) $container->getAlias(ProcessEngineInterface::class));
        self::assertFalse($container->hasDefinition(FlowableProcessEngine::class));
    }

    public function testTheMissingEngineWithoutTheKernelParameter(): void
    {
        $container = self::load(null);

        self::assertSame(MissingProcessEngine::class, (string) $container->getAlias(ProcessEngineInterface::class));
    }

    public function testValueObjectsAndTheExceptionAreNoServices(): void
    {
        $container = self::load(['FlowableBundle' => FlowableBundle::class]);

        foreach ([ProcessDeployment::class, ProcessInstance::class, ProcessEngineException::class] as $class) {
            self::assertFalse($container->hasDefinition($class), $class);
        }
    }

    /**
     * @param array<string, class-string>|null $bundles `kernel.bundles`, null for none
     */
    private static function load(?array $bundles): ContainerBuilder
    {
        $container = new ContainerBuilder();
        $container->setParameter('kernel.environment', 'test');
        $container->setParameter('kernel.build_dir', sys_get_temp_dir());
        if (null !== $bundles) {
            $container->setParameter('kernel.bundles', $bundles);
        }
        $extension = new WebhookBundle()->getContainerExtension();
        self::assertNotNull($extension);
        $extension->load([[]], $container);

        return $container;
    }
}
