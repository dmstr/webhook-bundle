<?php

// file generated with AI assistance: Claude Code - 2026-12-07 14:20:00 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\Tests\Unit\DependencyInjection;

use Dmstr\Webhook\Answer\Agent\AnswerAgentInterface;
use Dmstr\Webhook\Answer\Agent\Neuron\NeuronAnswerAgent;
use Dmstr\Webhook\Answer\AnswerEventsInterface;
use Dmstr\Webhook\Answer\AnswerHandler;
use Dmstr\Webhook\Answer\AnswerSanitizer;
use Dmstr\Webhook\Answer\DoctrineAnswerEvents;
use Dmstr\Webhook\Answer\Reply\Gitlab\GitlabAnswerReplyPort;
use Dmstr\Webhook\DependencyInjection\Compiler\RemoveReplyClientsWithoutTransportPass;
use Dmstr\Webhook\DependencyInjection\Compiler\ResolveAnswerWorkerPass;
use Dmstr\Webhook\DependencyInjection\OptionalLibraries;
use Dmstr\Webhook\Reply\Gitlab\GitlabReplyClient;
use Dmstr\Webhook\Tests\Support\FakeAnswerAgent;
use Dmstr\Webhook\Tests\Support\HostAnswerReplyPort;
use Dmstr\Webhook\Tests\Support\NeuronAiBundleStandIn;
use Dmstr\Webhook\WebhookBundle;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Bundle\FrameworkBundle\FrameworkBundle;
use Symfony\Component\DependencyInjection\Compiler\MergeExtensionConfigurationPass;
use Symfony\Component\DependencyInjection\Compiler\ResolveClassPass;
use Symfony\Component\DependencyInjection\Compiler\ResolveInstanceofConditionalsPass;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\HttpClient\MockHttpClient;

/**
 * The conditional registration of the answer worker, decided without
 * dmstr/neuron-ai-bundle (not installed with this package) and without a
 * kernel: the extension is loaded into a hand-built {@see ContainerBuilder}
 * through {@see MergeExtensionConfigurationPass} (so a host's own
 * definitions win as in a kernel), the classes and the autoconfiguration
 * are resolved as by the kernel's passes of priority 100, and the bundle's
 * passes run.
 *
 * - The Neuron agent and the alias {@see AnswerAgentInterface} to it exist
 *   only when the package counts as installed ({@see OptionalLibraries},
 *   the marker class provided by {@see NeuronAiBundleStandIn}), its bundle is
 *   in `kernel.bundles` and its `AgentRunner` service exists; a host's own
 *   alias or definition of {@see AnswerAgentInterface} is never replaced.
 * - The handlers and their collaborators exist only with an agent and a
 *   reply port; the GitLab reply port goes with the GitLab reply client.
 */
final class AnswerWorkerRegistrationTest extends TestCase
{
    private const array BUNDLES = ['FrameworkBundle' => FrameworkBundle::class];

    public static function setUpBeforeClass(): void
    {
        NeuronAiBundleStandIn::install();
    }

    /** @return iterable<string, array{bool, bool, bool, bool}> */
    public static function neuronConditions(): iterable
    {
        yield 'installed, registered, runner service' => [true, true, true, true];
        yield 'not installed' => [false, true, true, false];
        yield 'not registered' => [true, false, true, false];
        yield 'no runner service' => [true, true, false, false];
        yield 'none' => [false, false, false, false];
    }

    #[DataProvider('neuronConditions')]
    public function testTheNeuronAgentOnlyWhenAllThreeConditionsHold(bool $installed, bool $registered, bool $runner, bool $expected): void
    {
        $container = self::container(installed: $installed, registered: $registered, neuronServices: $runner ? ResolveAnswerWorkerPass::NEURON_SERVICES : [ResolveAnswerWorkerPass::NEURON_AGENT_RESOLVER]);

        self::assertSame($expected, self::isService($container, NeuronAnswerAgent::class));
        self::assertSame($expected, $container->hasAlias(AnswerAgentInterface::class));
        self::assertSame($expected, self::isService($container, AnswerHandler::class), 'the handler follows the agent');
        if ($expected) {
            self::assertSame(NeuronAnswerAgent::class, (string) $container->getAlias(AnswerAgentInterface::class));
            $definition = $container->getDefinition(NeuronAnswerAgent::class);
            self::assertTrue($definition->isAutowired());
            self::assertEquals(new Reference(ResolveAnswerWorkerPass::NEURON_AGENT_RESOLVER), $definition->getArgument('$agents'));
            self::assertEquals(new Reference(ResolveAnswerWorkerPass::NEURON_AGENT_RUNNER), $definition->getArgument('$runner'));
        }
    }

    /**
     * The sanitizer of the free-text arguments of write tools: the worker's
     * {@see AnswerSanitizer}, as a reference that becomes null when the
     * worker is removed without a reply port while the agent stays.
     */
    public function testTheNeuronAgentTakesTheAnswerSanitizerOnlyWhileItIsThere(): void
    {
        foreach ([true, false] as $replyPort) {
            $container = $replyPort ? self::container() : self::container(adapters: ['gitlab' => false]);

            self::assertTrue(self::isService($container, NeuronAnswerAgent::class));
            $sanitizer = $container->getDefinition(NeuronAnswerAgent::class)->getArgument('$sanitizer');
            self::assertInstanceOf(Reference::class, $sanitizer);
            self::assertSame(AnswerSanitizer::class, (string) $sanitizer);
            self::assertSame(ContainerInterface::NULL_ON_INVALID_REFERENCE, $sanitizer->getInvalidBehavior());
            self::assertSame($replyPort, self::isService($container, AnswerSanitizer::class));
        }
    }

    public function testTheNeuronAgentNeedsTheResolverServiceToo(): void
    {
        $container = self::container(neuronServices: [ResolveAnswerWorkerPass::NEURON_AGENT_RUNNER]);

        self::assertFalse(self::isService($container, NeuronAnswerAgent::class));
        self::assertFalse($container->hasAlias(AnswerAgentInterface::class));
    }

    public function testAHostAliasOfTheAgentWinsOverTheNeuronAgent(): void
    {
        $container = self::container(host: static function (ContainerBuilder $container): void {
            $container->register(FakeAnswerAgent::class, FakeAnswerAgent::class);
            $container->setAlias(AnswerAgentInterface::class, FakeAnswerAgent::class);
        });

        self::assertSame(FakeAnswerAgent::class, (string) $container->getAlias(AnswerAgentInterface::class));
        self::assertTrue(self::isService($container, AnswerHandler::class));
    }

    public function testAHostDefinitionOfTheAgentWinsOverTheNeuronAgent(): void
    {
        $container = self::container(host: static function (ContainerBuilder $container): void {
            $container->register(AnswerAgentInterface::class, FakeAnswerAgent::class);
        });

        self::assertFalse($container->hasAlias(AnswerAgentInterface::class));
        self::assertSame(FakeAnswerAgent::class, $container->getDefinition(AnswerAgentInterface::class)->getClass());
        self::assertTrue(self::isService($container, AnswerHandler::class));
    }

    public function testAHostAgentWithoutNeuron(): void
    {
        $container = self::container(installed: false, host: static function (ContainerBuilder $container): void {
            $container->register(FakeAnswerAgent::class, FakeAnswerAgent::class);
            $container->setAlias(AnswerAgentInterface::class, FakeAnswerAgent::class);
        });

        self::assertFalse(self::isService($container, NeuronAnswerAgent::class));
        self::assertTrue(self::isService($container, AnswerHandler::class));
    }

    public function testTheWorkerWithAnAgentAndTheGitlabReplyPort(): void
    {
        $container = self::container();

        foreach (ResolveAnswerWorkerPass::WORKER_SERVICES as $id) {
            self::assertTrue(self::isService($container, $id), $id);
        }
        self::assertSame(DoctrineAnswerEvents::class, (string) $container->getAlias(AnswerEventsInterface::class));
        self::assertTrue(self::isService($container, GitlabAnswerReplyPort::class));
        self::assertArrayHasKey(GitlabAnswerReplyPort::class, $container->findTaggedServiceIds(WebhookBundle::ANSWER_REPLY_PORT_TAG));
        self::assertSame('dmstr_webhook.answer_reply_port', WebhookBundle::ANSWER_REPLY_PORT_TAG);
    }

    public function testNoWorkerWithoutAReplyPort(): void
    {
        $container = self::container(adapters: ['gitlab' => false]);

        self::assertTrue($container->hasAlias(AnswerAgentInterface::class));
        self::assertFalse(self::isService($container, GitlabAnswerReplyPort::class));
        self::assertNoWorker($container);
    }

    public function testNoWorkerWithoutTheGitlabLibrary(): void
    {
        $container = self::container(ignored: [\Gitlab\Client::class]);

        self::assertFalse(self::isService($container, GitlabAnswerReplyPort::class));
        self::assertNoWorker($container);
    }

    public function testTheReplyPortGoesWithTheReplyClientWithoutTransport(): void
    {
        $container = self::container(httpClient: false);

        self::assertFalse($container->hasDefinition(GitlabReplyClient::class));
        self::assertFalse(self::isService($container, GitlabAnswerReplyPort::class));
        self::assertNoWorker($container);
    }

    public function testNoWorkerWithoutAnAgent(): void
    {
        $container = self::container(installed: false);

        self::assertFalse($container->hasAlias(AnswerAgentInterface::class));
        self::assertTrue(self::isService($container, GitlabAnswerReplyPort::class), 'the port stays, unused');
        self::assertNoWorker($container);
    }

    public function testAHostReplyPortIsTaggedThroughAutoconfiguration(): void
    {
        $container = self::container(adapters: ['gitlab' => false], host: static function (ContainerBuilder $container): void {
            $container->register('host.reply_port', HostAnswerReplyPort::class)->setAutoconfigured(true);
        });

        self::assertArrayHasKey('host.reply_port', $container->findTaggedServiceIds(WebhookBundle::ANSWER_REPLY_PORT_TAG));
        self::assertTrue(self::isService($container, AnswerHandler::class));
    }

    private static function assertNoWorker(ContainerBuilder $container): void
    {
        foreach (ResolveAnswerWorkerPass::WORKER_SERVICES as $id) {
            self::assertFalse(self::isService($container, $id), $id);
        }
        self::assertFalse($container->hasAlias(AnswerEventsInterface::class));
    }

    /** A usable service: a concrete definition, not the marker of an excluded class. */
    private static function isService(ContainerBuilder $container, string $id): bool
    {
        return $container->hasDefinition($id) && !$container->getDefinition($id)->isAbstract();
    }

    /**
     * The container after the merge of the extension, the autoconfiguration
     * and the bundle's reply-client and answer passes. By default: the
     * Neuron package installed and registered with both its services, the
     * adapter `gitlab` with its library, and `http_client`.
     *
     * @param list<string>                          $neuronServices the services of neuron-ai-bundle that exist
     * @param array<string, bool>                   $adapters
     * @param list<class-string>                    $ignored        marker classes that count as not installed
     * @param (\Closure(ContainerBuilder): void)|null $host           the host's own definitions, loaded before the extension merge
     */
    private static function container(
        bool $installed = true,
        bool $registered = true,
        array $neuronServices = ResolveAnswerWorkerPass::NEURON_SERVICES,
        array $adapters = ['gitlab' => true],
        array $ignored = [],
        bool $httpClient = true,
        ?\Closure $host = null,
    ): ContainerBuilder {
        $container = new ContainerBuilder();
        $container->setParameter('kernel.environment', 'test');
        $container->setParameter('kernel.build_dir', sys_get_temp_dir());
        $container->setParameter('kernel.bundles', $registered ? self::BUNDLES + ['DmstrNeuronAiBundle' => WebhookBundle::NEURON_BUNDLE] : self::BUNDLES);

        $libraries = new OptionalLibraries($installed ? $ignored : [...$ignored, WebhookBundle::NEURON_BUNDLE]);
        $extension = new WebhookBundle($libraries)->getContainerExtension();
        self::assertNotNull($extension);
        $container->registerExtension($extension);
        $container->loadFromExtension('dmstr_webhook', ['adapters' => $adapters]);

        // What neuron-ai-bundle's own extension would register.
        foreach ($neuronServices as $id) {
            $container->register($id, \stdClass::class);
        }
        if ($httpClient) {
            $container->register('http_client', MockHttpClient::class);
        }
        if (null !== $host) {
            $host($container);
        }

        new MergeExtensionConfigurationPass()->process($container);
        new ResolveClassPass()->process($container);
        new ResolveInstanceofConditionalsPass()->process($container);
        new RemoveReplyClientsWithoutTransportPass()->process($container);
        new ResolveAnswerWorkerPass()->process($container);

        return $container;
    }
}

