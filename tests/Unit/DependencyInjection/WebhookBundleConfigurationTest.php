<?php

// file generated with AI assistance: Claude Code - 2026-11-30 21:46:11 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\Tests\Unit\DependencyInjection;

use Dmstr\Webhook\WebhookBundle;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * The bundle configuration `dmstr_webhook` and the container parameters it
 * publishes: only `passthrough` is enabled by default, the body cap
 * defaults to and is capped at 1 MiB, the rate limit defaults to 60 per
 * minute. Loads the extension into a bare ContainerBuilder; no kernel, no
 * database.
 */
final class WebhookBundleConfigurationTest extends TestCase
{
    public function testDefaults(): void
    {
        $container = self::load([]);

        self::assertSame(['passthrough' => true], $container->getParameter('dmstr_webhook.adapters'));
        self::assertSame(['passthrough'], $container->getParameter('dmstr_webhook.enabled_adapters'));
        self::assertSame(1048576, $container->getParameter('dmstr_webhook.body_cap'));
        self::assertSame(60, $container->getParameter('dmstr_webhook.rate_limit'));
    }

    public function testAdaptersAreSwitchedPerSource(): void
    {
        $container = self::load(['adapters' => ['gitlab' => true, 'basecamp' => false, 'passthrough' => false]]);

        self::assertSame(['basecamp' => false, 'gitlab' => true, 'passthrough' => false], $container->getParameter('dmstr_webhook.adapters'));
        self::assertSame(['gitlab'], $container->getParameter('dmstr_webhook.enabled_adapters'));
    }

    public function testLimitsAreConfigurable(): void
    {
        $container = self::load(['body_cap' => 65536, 'rate_limit' => 10]);

        self::assertSame(65536, $container->getParameter('dmstr_webhook.body_cap'));
        self::assertSame(10, $container->getParameter('dmstr_webhook.rate_limit'));
    }

    public function testBodyCapAboveOneMebibyteIsRejected(): void
    {
        $this->expectException(InvalidConfigurationException::class);
        self::load(['body_cap' => 1048577]);
    }

    public function testRateLimitBelowOneIsRejected(): void
    {
        $this->expectException(InvalidConfigurationException::class);
        self::load(['rate_limit' => 0]);
    }

    /**
     * @param array<string, mixed> $config
     */
    private static function load(array $config): ContainerBuilder
    {
        $container = new ContainerBuilder();
        $container->setParameter('kernel.environment', 'test');
        $container->setParameter('kernel.build_dir', sys_get_temp_dir());
        $extension = (new WebhookBundle())->getContainerExtension();
        self::assertNotNull($extension);
        self::assertSame('dmstr_webhook', $extension->getAlias());
        $extension->load([$config], $container);

        return $container;
    }
}
