<?php

// file generated with AI assistance: Claude Code - 2026-12-08 10:00:35 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\Tests\Unit\DependencyInjection;

use Dmstr\Webhook\Classifier\Agent\ClassifierAgentInterface;
use Dmstr\Webhook\Classifier\ClassificationCatchUp;
use Dmstr\Webhook\Classifier\ClassificationFailureListener;
use Dmstr\Webhook\Classifier\ClassifyEventHandler;
use Dmstr\Webhook\Classifier\EventClassifier;
use Dmstr\Webhook\DependencyInjection\Compiler\ResolveClassifierPass;
use Dmstr\Webhook\Intake\WebhookIntake;
use Dmstr\Webhook\Tests\Support\FakeClassifierAgent;
use Dmstr\Webhook\WebhookBundle;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Bundle\FrameworkBundle\FrameworkBundle;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\DependencyInjection\Compiler\MergeExtensionConfigurationPass;
use Symfony\Component\DependencyInjection\Compiler\ResolveClassPass;
use Symfony\Component\DependencyInjection\Compiler\ResolveInstanceofConditionalsPass;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Reference;

/**
 * The compile-time decision of the classifier worker, without a kernel:
 * the extension is loaded into a hand-built {@see ContainerBuilder} through
 * {@see MergeExtensionConfigurationPass} (so a host's own definitions win as
 * in a kernel) and {@see ResolveClassifierPass} runs.
 *
 * - Without a {@see ClassifierAgentInterface} service the worker services
 *   are removed and the intake and the catch-up keep
 *   `$classifierAvailable: false` (an endpoint with an agent ignores with
 *   `no_route`, as before 0.7.0); the catch-up of the classification stays.
 * - With a host's alias or definition of the port they stay and both flags
 *   are true; the host's service is never touched.
 * - `dmstr_webhook.classifier.claim_lease` (default 300, at least 1, below
 *   `catch_up.max_age`) goes to the classifier, the failure listener and
 *   the catch-up.
 */
final class ClassifierRegistrationTest extends TestCase
{
    public function testWithoutAClassifierAgentTheWorkerIsRemovedAndNothingIsAvailable(): void
    {
        $container = self::container();

        foreach (ResolveClassifierPass::WORKER_SERVICES as $id) {
            self::assertFalse(self::isService($container, $id), $id);
        }
        self::assertFalse($container->has(ClassifierAgentInterface::class));
        self::assertFalse($container->getDefinition(WebhookIntake::class)->getArgument('$classifierAvailable'));
        self::assertTrue(self::isService($container, ClassificationCatchUp::class), 'the expiry runs without a classifier');
        self::assertFalse($container->getDefinition(ClassificationCatchUp::class)->getArgument('$classifierAvailable'));
    }

    /** @return iterable<string, array{\Closure(ContainerBuilder): void, string}> */
    public static function hostAgents(): iterable
    {
        yield 'alias' => [self::hostAlias(), 'alias'];
        yield 'alias chain' => [static function (ContainerBuilder $container): void {
            $container->register('host.classifier', FakeClassifierAgent::class);
            $container->setAlias('host.classifier_alias', 'host.classifier');
            $container->setAlias(ClassifierAgentInterface::class, 'host.classifier_alias');
        }, 'alias'];
        yield 'definition' => [static function (ContainerBuilder $container): void {
            $container->register(ClassifierAgentInterface::class, FakeClassifierAgent::class);
        }, 'definition'];
    }

    /** @param \Closure(ContainerBuilder): void $host */
    #[DataProvider('hostAgents')]
    public function testWithAHostAgentTheWorkerStaysAndTheClassifierIsAvailable(\Closure $host, string $kind): void
    {
        $container = self::container(host: $host);

        foreach (ResolveClassifierPass::WORKER_SERVICES as $id) {
            self::assertTrue(self::isService($container, $id), $id);
        }
        self::assertTrue($container->getDefinition(WebhookIntake::class)->getArgument('$classifierAvailable'));
        self::assertTrue($container->getDefinition(ClassificationCatchUp::class)->getArgument('$classifierAvailable'));
        // The host's service is untouched.
        self::assertSame('alias' === $kind, $container->hasAlias(ClassifierAgentInterface::class));
        self::assertSame('definition' === $kind, $container->hasDefinition(ClassifierAgentInterface::class));
    }

    public function testAnAliasToNothingIsNoClassifier(): void
    {
        $container = self::container(host: static function (ContainerBuilder $container): void {
            $container->setAlias(ClassifierAgentInterface::class, 'host.missing');
        });

        self::assertFalse(self::isService($container, EventClassifier::class));
        self::assertFalse($container->getDefinition(WebhookIntake::class)->getArgument('$classifierAvailable'));
    }

    public function testTheLeaseAndTheWindowOfTheDefaults(): void
    {
        $container = self::container(host: self::hostAlias());

        $classifier = $container->getDefinition(EventClassifier::class);
        self::assertSame(EventClassifier::DEFAULT_CLAIM_LEASE, $classifier->getArgument('$claimLease'));
        self::assertSame(300, EventClassifier::DEFAULT_CLAIM_LEASE);
        self::assertEquals(new Reference('clock', ContainerBuilder::IGNORE_ON_INVALID_REFERENCE), $classifier->getArgument('$clock'));
        $catchUp = $container->getDefinition(ClassificationCatchUp::class);
        self::assertSame(EventClassifier::DEFAULT_CLAIM_LEASE, $catchUp->getArgument('$leaseSeconds'));
        self::assertSame('%dmstr_webhook.catch_up.min_age%', $catchUp->getArgument('$minAgeSeconds'));
        self::assertSame('%dmstr_webhook.catch_up.max_age%', $catchUp->getArgument('$maxAgeSeconds'));
        self::assertTrue($classifier->isAutowired());
        self::assertTrue($container->getDefinition(ClassifyEventHandler::class)->isAutoconfigured());
        self::assertTrue($container->getDefinition(ClassificationFailureListener::class)->isAutoconfigured());
        $listener = $container->getDefinition(ClassificationFailureListener::class);
        self::assertSame(EventClassifier::DEFAULT_CLAIM_LEASE, $listener->getArgument('$claimLease'));
        self::assertEquals(new Reference('clock', ContainerBuilder::IGNORE_ON_INVALID_REFERENCE), $listener->getArgument('$clock'));
    }

    public function testAConfiguredLease(): void
    {
        $container = self::container(['classifier' => ['claim_lease' => 120]], self::hostAlias());

        self::assertSame(120, $container->getDefinition(EventClassifier::class)->getArgument('$claimLease'));
        self::assertSame(120, $container->getDefinition(ClassificationCatchUp::class)->getArgument('$leaseSeconds'));
        self::assertSame(120, $container->getDefinition(ClassificationFailureListener::class)->getArgument('$claimLease'));
    }

    /** @return iterable<string, array{array<string, mixed>}> */
    public static function invalidConfigurations(): iterable
    {
        yield 'lease zero' => [['classifier' => ['claim_lease' => 0]]];
        yield 'lease not an integer' => [['classifier' => ['claim_lease' => '5 minutes']]];
        yield 'lease as long as the age limit' => [['catch_up' => ['min_age' => 60, 'max_age' => 3600], 'classifier' => ['claim_lease' => 3600]]];
        yield 'unknown key' => [['classifier' => ['model' => 'x']]];
    }

    /** @param array<string, mixed> $config */
    #[DataProvider('invalidConfigurations')]
    public function testAnInvalidConfigurationIsRejected(array $config): void
    {
        $this->expectException(InvalidConfigurationException::class);

        self::container($config);
    }

    /** @return \Closure(ContainerBuilder): void the host's alias of the port to its own agent */
    private static function hostAlias(): \Closure
    {
        return static function (ContainerBuilder $container): void {
            $container->register(FakeClassifierAgent::class, FakeClassifierAgent::class);
            $container->setAlias(ClassifierAgentInterface::class, FakeClassifierAgent::class);
        };
    }

    /** A usable service: a concrete definition, not the marker of an excluded class. */
    private static function isService(ContainerBuilder $container, string $id): bool
    {
        return $container->hasDefinition($id) && !$container->getDefinition($id)->isAbstract();
    }

    /**
     * The container after the merge of the extension, the autoconfiguration
     * and the classifier pass.
     *
     * @param array<string, mixed>                    $config the configuration `dmstr_webhook`
     * @param (\Closure(ContainerBuilder): void)|null $host   the host's own definitions, loaded before the extension merge
     */
    private static function container(array $config = [], ?\Closure $host = null): ContainerBuilder
    {
        $container = new ContainerBuilder();
        $container->setParameter('kernel.environment', 'test');
        $container->setParameter('kernel.build_dir', sys_get_temp_dir());
        $container->setParameter('kernel.bundles', ['FrameworkBundle' => FrameworkBundle::class]);

        $extension = new WebhookBundle()->getContainerExtension();
        self::assertNotNull($extension);
        $container->registerExtension($extension);
        $container->loadFromExtension('dmstr_webhook', $config);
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

// - revised 2026-12-08 (clock and claim lease of the failure listener)
