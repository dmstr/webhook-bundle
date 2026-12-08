<?php

// file generated with AI assistance: Claude Code - 2026-12-08 10:20:26 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\Tests\Unit\DependencyInjection;

use Dmstr\Webhook\Classifier\Agent\ClassifierAgentInterface;
use Dmstr\Webhook\Classifier\Agent\Neuron\NeuronClassifierAgent;
use Dmstr\Webhook\Classifier\ClassificationCatchUp;
use Dmstr\Webhook\Classifier\EventClassifier;
use Dmstr\Webhook\DependencyInjection\Compiler\ResolveAnswerWorkerPass;
use Dmstr\Webhook\DependencyInjection\Compiler\ResolveClassifierPass;
use Dmstr\Webhook\DependencyInjection\OptionalLibraries;
use Dmstr\Webhook\Intake\WebhookIntake;
use Dmstr\Webhook\Tests\Support\FakeClassifierAgent;
use Dmstr\Webhook\Tests\Support\NeuronAiBundleStandIn;
use Dmstr\Webhook\WebhookBundle;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Bundle\FrameworkBundle\FrameworkBundle;
use Symfony\Component\DependencyInjection\Compiler\MergeExtensionConfigurationPass;
use Symfony\Component\DependencyInjection\Compiler\ResolveClassPass;
use Symfony\Component\DependencyInjection\Compiler\ResolveInstanceofConditionalsPass;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Reference;

/**
 * The conditional registration of the Neuron classifier agent, decided
 * without dmstr/neuron-ai-bundle (not installed with this package) and
 * without a kernel, as in {@see AnswerWorkerRegistrationTest}: the
 * extension is merged into a hand-built {@see ContainerBuilder} (a host's
 * own definitions win as in a kernel), the autoconfiguration is resolved
 * and {@see ResolveClassifierPass} runs.
 *
 * - {@see NeuronClassifierAgent} and the alias {@see ClassifierAgentInterface}
 *   to it exist only when the package counts as installed
 *   ({@see OptionalLibraries}, the marker class provided by
 *   {@see NeuronAiBundleStandIn}), its bundle is in `kernel.bundles` and its
 *   `AgentReferenceResolver` and `AgentRunner` services exist; then the
 *   worker stays and the intake and the catch-up have a classifier.
 *   Otherwise there is no port service, no worker, and both flags are false.
 * - A host's own alias or definition of {@see ClassifierAgentInterface} is
 *   never replaced and works without the package.
 */
final class NeuronClassifierRegistrationTest extends TestCase
{
    private const array BUNDLES = ['FrameworkBundle' => FrameworkBundle::class];

    public static function setUpBeforeClass(): void
    {
        NeuronAiBundleStandIn::install();
    }

    /** @return iterable<string, array{bool, bool, list<string>, bool}> */
    public static function neuronConditions(): iterable
    {
        yield 'installed, registered, both services' => [true, true, ResolveAnswerWorkerPass::NEURON_SERVICES, true];
        yield 'not installed' => [false, true, ResolveAnswerWorkerPass::NEURON_SERVICES, false];
        yield 'not registered' => [true, false, ResolveAnswerWorkerPass::NEURON_SERVICES, false];
        yield 'no runner service' => [true, true, [ResolveAnswerWorkerPass::NEURON_AGENT_RESOLVER], false];
        yield 'no resolver service' => [true, true, [ResolveAnswerWorkerPass::NEURON_AGENT_RUNNER], false];
        yield 'no service' => [true, true, [], false];
        yield 'none' => [false, false, [], false];
    }

    /** @param list<string> $neuronServices */
    #[DataProvider('neuronConditions')]
    public function testTheNeuronClassifierOnlyWhenAllConditionsHold(bool $installed, bool $registered, array $neuronServices, bool $expected): void
    {
        $container = self::container(installed: $installed, registered: $registered, neuronServices: $neuronServices);

        self::assertSame($expected, self::isService($container, NeuronClassifierAgent::class));
        self::assertSame($expected, $container->hasAlias(ClassifierAgentInterface::class));
        self::assertSame($expected, $container->has(ClassifierAgentInterface::class));
        foreach (ResolveClassifierPass::WORKER_SERVICES as $id) {
            self::assertSame($expected, self::isService($container, $id), $id);
        }
        self::assertSame($expected, $container->getDefinition(WebhookIntake::class)->getArgument(ResolveClassifierPass::AVAILABLE_ARGUMENT));
        self::assertSame($expected, $container->getDefinition(ClassificationCatchUp::class)->getArgument(ResolveClassifierPass::AVAILABLE_ARGUMENT));
        self::assertTrue(self::isService($container, ClassificationCatchUp::class), 'the expiry runs without a classifier');

        if ($expected) {
            self::assertSame(NeuronClassifierAgent::class, (string) $container->getAlias(ClassifierAgentInterface::class));
            $definition = $container->getDefinition(NeuronClassifierAgent::class);
            self::assertTrue($definition->isAutowired());
            self::assertEquals(new Reference(ResolveAnswerWorkerPass::NEURON_AGENT_RESOLVER), $definition->getArgument('$agents'));
            self::assertEquals(new Reference(ResolveAnswerWorkerPass::NEURON_AGENT_RUNNER), $definition->getArgument('$runner'));
        }
    }

    /** @return iterable<string, array{bool}> */
    public static function packageStates(): iterable
    {
        yield 'Neuron installed and registered' => [true];
        yield 'Neuron not installed' => [false];
    }

    #[DataProvider('packageStates')]
    public function testAHostAliasOfTheClassifierWins(bool $installed): void
    {
        $container = self::container(installed: $installed, host: static function (ContainerBuilder $container): void {
            $container->register(FakeClassifierAgent::class, FakeClassifierAgent::class);
            $container->setAlias(ClassifierAgentInterface::class, FakeClassifierAgent::class);
        });

        self::assertSame(FakeClassifierAgent::class, (string) $container->getAlias(ClassifierAgentInterface::class));
        self::assertTrue(self::isService($container, EventClassifier::class));
        self::assertTrue($container->getDefinition(WebhookIntake::class)->getArgument(ResolveClassifierPass::AVAILABLE_ARGUMENT));
        if (!$installed) {
            self::assertFalse(self::isService($container, NeuronClassifierAgent::class));
        }
    }

    #[DataProvider('packageStates')]
    public function testAHostDefinitionOfTheClassifierWins(bool $installed): void
    {
        $container = self::container(installed: $installed, host: static function (ContainerBuilder $container): void {
            $container->register(ClassifierAgentInterface::class, FakeClassifierAgent::class);
        });

        self::assertFalse($container->hasAlias(ClassifierAgentInterface::class));
        self::assertSame(FakeClassifierAgent::class, $container->getDefinition(ClassifierAgentInterface::class)->getClass());
        self::assertTrue(self::isService($container, EventClassifier::class));
        self::assertTrue($container->getDefinition(ClassificationCatchUp::class)->getArgument(ResolveClassifierPass::AVAILABLE_ARGUMENT));
    }

    public function testAHostClassifierStaysWhenTheNeuronServicesAreMissing(): void
    {
        $container = self::container(neuronServices: [], host: static function (ContainerBuilder $container): void {
            $container->register(FakeClassifierAgent::class, FakeClassifierAgent::class);
            $container->setAlias(ClassifierAgentInterface::class, FakeClassifierAgent::class);
        });

        self::assertFalse(self::isService($container, NeuronClassifierAgent::class));
        self::assertSame(FakeClassifierAgent::class, (string) $container->getAlias(ClassifierAgentInterface::class));
        self::assertTrue(self::isService($container, EventClassifier::class));
    }

    /** A usable service: a concrete definition, not the marker of an excluded class. */
    private static function isService(ContainerBuilder $container, string $id): bool
    {
        return $container->hasDefinition($id) && !$container->getDefinition($id)->isAbstract();
    }

    /**
     * The container after the merge of the extension, the autoconfiguration
     * and the classifier pass. By default: the Neuron package installed and
     * registered with both its services.
     *
     * @param list<string>                            $neuronServices the services of neuron-ai-bundle that exist
     * @param (\Closure(ContainerBuilder): void)|null $host           the host's own definitions, loaded before the extension merge
     */
    private static function container(
        bool $installed = true,
        bool $registered = true,
        array $neuronServices = ResolveAnswerWorkerPass::NEURON_SERVICES,
        ?\Closure $host = null,
    ): ContainerBuilder {
        $container = new ContainerBuilder();
        $container->setParameter('kernel.environment', 'test');
        $container->setParameter('kernel.build_dir', sys_get_temp_dir());
        $container->setParameter('kernel.bundles', $registered ? self::BUNDLES + ['DmstrNeuronAiBundle' => WebhookBundle::NEURON_BUNDLE] : self::BUNDLES);

        $extension = new WebhookBundle(new OptionalLibraries($installed ? [] : [WebhookBundle::NEURON_BUNDLE]))->getContainerExtension();
        self::assertNotNull($extension);
        $container->registerExtension($extension);
        $container->loadFromExtension('dmstr_webhook', []);

        // What neuron-ai-bundle's own extension would register.
        foreach ($neuronServices as $id) {
            $container->register($id, \stdClass::class);
        }
        if (null !== $host) {
            $host($container);
        }

        new MergeExtensionConfigurationPass()->process($container);
        new ResolveClassPass()->process($container);
        new ResolveInstanceofConditionalsPass()->process($container);
        new ResolveClassifierPass()->process($container);

        return $container;
    }
}
