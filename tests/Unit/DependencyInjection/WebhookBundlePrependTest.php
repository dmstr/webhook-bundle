<?php

// file generated with AI assistance: Claude Code - 2026-12-01 21:25:10 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\Tests\Unit\DependencyInjection;

use Dmstr\Webhook\Classifier\ClassifyEvent;
use Dmstr\Webhook\Process\Start\StartProcess;
use Dmstr\Webhook\WebhookBundle;
use PHPUnit\Framework\TestCase;
use Symfony\Bundle\FrameworkBundle\DependencyInjection\FrameworkExtension;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Extension\PrependExtensionInterface;

/**
 * What the bundle prepends to the configuration of other extensions: its
 * Doctrine mapping and its migrations path, nothing for API Platform, and
 * for Messenger the routing of the start and classify messages to the transport `webhook`
 * plus that transport (in memory, never `sync://`) only where the
 * application defines none.
 * Runs the extension's prepend step on a bare ContainerBuilder; no kernel,
 * no database.
 */
final class WebhookBundlePrependTest extends TestCase
{
    /**
     * API Platform adds the host application's default resource directories
     * (`src/Entity`, `src/ApiResource`, `config/api_platform`) only while
     * `api_platform.mapping.paths` is empty. A path prepended by the bundle
     * makes the list non-empty, and a host that relies on the defaults loses
     * all of its own resources (every route answers 404). The bundle's
     * resources need no path: API Platform scans `src/Entity` of every
     * registered bundle (see WebhookWiringTest).
     */
    public function testNoApiPlatformMappingPathIsPrepended(): void
    {
        self::assertSame([], self::prepend()->getExtensionConfig('api_platform'));
    }

    public function testDoctrineMappingAndMigrationsPathArePrepended(): void
    {
        $container = self::prepend();
        $entityDir = (new WebhookBundle())->getPath().'/src/Entity';

        $doctrine = $container->getExtensionConfig('doctrine');
        self::assertCount(1, $doctrine);
        $mapping = $doctrine[0]['orm']['mappings']['DmstrWebhook'] ?? null;
        self::assertIsArray($mapping);
        self::assertSame(realpath($entityDir), realpath($mapping['dir']));
        self::assertSame('Dmstr\\Webhook\\Entity', $mapping['prefix']);

        $migrations = $container->getExtensionConfig('doctrine_migrations');
        self::assertCount(1, $migrations);
        self::assertArrayHasKey('Dmstr\\Webhook\\Migrations', $migrations[0]['migrations_paths']);
    }

    public function testABareBuilderGetsNoFrameworkConfiguration(): void
    {
        self::assertSame([], self::prepend()->getExtensionConfig('framework'));
    }

    public function testTheRoutingAndTheDefaultTransportArePrependedWhereTheHostDefinesNone(): void
    {
        $framework = self::prepend([['messenger' => [
            'transports' => ['async' => 'doctrine://default'],
            'routing' => ['App\\Message\\Other' => 'async'],
        ]]])->getExtensionConfig('framework');

        // The prepend comes first, the application's configuration after it.
        self::assertCount(2, $framework);
        self::assertSame(['messenger' => [
            'routing' => [StartProcess::class => WebhookBundle::TRANSPORT, ClassifyEvent::class => WebhookBundle::TRANSPORT],
            'transports' => [WebhookBundle::TRANSPORT => WebhookBundle::DEFAULT_TRANSPORT_DSN],
        ]], $framework[0]);
    }

    public function testOnlyTheRoutingIsPrependedWhereTheHostDefinesTheTransport(): void
    {
        $framework = self::prepend([
            ['secret' => 'x'],
            ['messenger' => ['transports' => [WebhookBundle::TRANSPORT => 'doctrine://default?queue_name=webhook']]],
        ])->getExtensionConfig('framework');

        self::assertCount(3, $framework);
        self::assertSame(['messenger' => ['routing' => [StartProcess::class => WebhookBundle::TRANSPORT, ClassifyEvent::class => WebhookBundle::TRANSPORT]]], $framework[0]);
    }

    public function testTheMessengerConfiguration(): void
    {
        self::assertSame('webhook', WebhookBundle::TRANSPORT);
        self::assertStringStartsNotWith('sync://', WebhookBundle::DEFAULT_TRANSPORT_DSN);
        self::assertStringStartsNotWith('doctrine://', WebhookBundle::DEFAULT_TRANSPORT_DSN);
        self::assertSame([
            'routing' => [StartProcess::class => 'webhook', ClassifyEvent::class => 'webhook'],
            'transports' => ['webhook' => WebhookBundle::DEFAULT_TRANSPORT_DSN],
        ], WebhookBundle::messengerConfig([]));
        self::assertSame([
            'routing' => [StartProcess::class => 'webhook', ClassifyEvent::class => 'webhook'],
            'transports' => ['webhook' => WebhookBundle::DEFAULT_TRANSPORT_DSN],
        ], WebhookBundle::messengerConfig([['messenger' => ['transports' => ['other' => 'in-memory://']]], ['messenger' => false], ['lock' => 'flock']]));
        // A transport `webhook` in any of the configurations, also with options.
        self::assertSame(['routing' => [StartProcess::class => 'webhook', ClassifyEvent::class => 'webhook']], WebhookBundle::messengerConfig([
            ['secret' => 'x'],
            ['messenger' => ['transports' => ['webhook' => ['dsn' => 'redis://localhost/webhook', 'retry_strategy' => ['max_retries' => 5]]]]],
        ]));
    }

    /**
     * Runs the prepend step; with $framework, FrameworkBundle's extension is
     * registered and holds these configurations of the application first.
     *
     * @param list<array<string, mixed>>|null $framework
     */
    private static function prepend(?array $framework = null): ContainerBuilder
    {
        $container = new ContainerBuilder();
        $container->setParameter('kernel.environment', 'test');
        $container->setParameter('kernel.build_dir', sys_get_temp_dir());
        if (null !== $framework) {
            $container->registerExtension(new FrameworkExtension());
            foreach ($framework as $config) {
                $container->loadFromExtension('framework', $config);
            }
        }
        $extension = (new WebhookBundle())->getContainerExtension();
        self::assertInstanceOf(PrependExtensionInterface::class, $extension);
        $extension->prepend($container);

        return $container;
    }
}

// - revised 2026-12-06 (framework.messenger: routing of the start message, default transport only without the host's)
// - revised 2026-12-08 (routing of the classify message)
