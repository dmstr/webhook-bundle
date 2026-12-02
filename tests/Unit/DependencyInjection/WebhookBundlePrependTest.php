<?php

// file generated with AI assistance: Claude Code - 2026-12-01 21:25:10 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\Tests\Unit\DependencyInjection;

use Dmstr\Webhook\WebhookBundle;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Extension\PrependExtensionInterface;

/**
 * What the bundle prepends to the configuration of other extensions: its
 * Doctrine mapping and its migrations path, and nothing for API Platform.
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

    private static function prepend(): ContainerBuilder
    {
        $container = new ContainerBuilder();
        $container->setParameter('kernel.environment', 'test');
        $container->setParameter('kernel.build_dir', sys_get_temp_dir());
        $extension = (new WebhookBundle())->getContainerExtension();
        self::assertInstanceOf(PrependExtensionInterface::class, $extension);
        $extension->prepend($container);

        return $container;
    }
}
