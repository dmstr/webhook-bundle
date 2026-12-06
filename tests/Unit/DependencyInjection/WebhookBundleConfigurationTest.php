<?php

// file generated with AI assistance: Claude Code - 2026-11-30 21:46:11 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\Tests\Unit\DependencyInjection;

use Dmstr\Webhook\Process\Start\ProcessStartCatchUp;
use Dmstr\Webhook\Process\Start\ProcessStartCatchUpResult;
use Dmstr\Webhook\Process\Start\ProcessStarter;
use Dmstr\Webhook\WebhookBundle;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\DependencyInjection\Reference;

/**
 * The bundle configuration `dmstr_webhook` and the container parameters it
 * publishes: only `passthrough` is enabled by default, the body cap
 * defaults to and is capped at 1 MiB, the rate limit defaults to 60 per
 * minute, the window of the process start catch-up defaults to 300 seconds
 * (minimum age) to 86400 seconds (age limit), and the age limit must exceed
 * the minimum age and the lease of a start claim. Loads the extension into
 * a bare ContainerBuilder; no kernel, no database.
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
        self::assertSame(300, $container->getParameter('dmstr_webhook.catch_up.min_age'));
        self::assertSame(86400, $container->getParameter('dmstr_webhook.catch_up.max_age'));
        self::assertSame(300, ProcessStartCatchUp::DEFAULT_MIN_AGE);
        self::assertSame(86400, ProcessStartCatchUp::DEFAULT_MAX_AGE);
    }

    public function testTheCatchUpServiceGetsTheWindowFromTheConfiguration(): void
    {
        $container = self::load(['catch_up' => ['min_age' => 60, 'max_age' => 3600]]);

        self::assertSame(60, $container->getParameter('dmstr_webhook.catch_up.min_age'));
        self::assertSame(3600, $container->getParameter('dmstr_webhook.catch_up.max_age'));
        $definition = $container->getDefinition(ProcessStartCatchUp::class);
        self::assertSame('%dmstr_webhook.catch_up.min_age%', $definition->getArgument('$minAgeSeconds'));
        self::assertSame('%dmstr_webhook.catch_up.max_age%', $definition->getArgument('$maxAgeSeconds'));
        $clock = $definition->getArgument('$clock');
        self::assertInstanceOf(Reference::class, $clock);
        self::assertSame('clock', (string) $clock);
        self::assertSame(ContainerInterface::IGNORE_ON_INVALID_REFERENCE, $clock->getInvalidBehavior());
        self::assertTrue($definition->isAutowired());
        self::assertFalse($definition->hasTag('container.excluded'));

        // The result is a value object: no definition, or only the abstract
        // `container.excluded` marker of an uncompiled container.
        $result = $container->hasDefinition(ProcessStartCatchUpResult::class) ? $container->getDefinition(ProcessStartCatchUpResult::class) : null;
        self::assertTrue(null === $result || ($result->isAbstract() && $result->hasTag('container.excluded')));
    }

    public function testOneBoundOfTheCatchUpWindowKeepsTheOtherDefault(): void
    {
        $container = self::load(['catch_up' => ['min_age' => 120]]);

        self::assertSame(120, $container->getParameter('dmstr_webhook.catch_up.min_age'));
        self::assertSame(86400, $container->getParameter('dmstr_webhook.catch_up.max_age'));
    }

    /** @return iterable<string, array{array<string, mixed>}> */
    public static function invalidCatchUpWindows(): iterable
    {
        yield 'minimum age zero' => [['min_age' => 0]];
        yield 'negative minimum age' => [['min_age' => -1]];
        yield 'age limit zero' => [['max_age' => 0]];
        yield 'age limit below the minimum age' => [['min_age' => 3600, 'max_age' => 1800]];
        yield 'age limit equal to the minimum age' => [['min_age' => 3600, 'max_age' => 3600]];
        yield 'age limit equal to the lease' => [['min_age' => 60, 'max_age' => ProcessStarter::LEASE_SECONDS]];
        yield 'age limit below the default minimum age' => [['max_age' => 200]];
        yield 'not an integer' => [['min_age' => '5 minutes']];
    }

    /**
     * @param array<string, mixed> $catchUp
     */
    #[DataProvider('invalidCatchUpWindows')]
    public function testAnInvalidCatchUpWindowIsRejected(array $catchUp): void
    {
        $this->expectException(InvalidConfigurationException::class);
        self::load(['catch_up' => $catchUp]);
    }

    public function testAnAgeLimitJustAboveTheLeaseIsAccepted(): void
    {
        $container = self::load(['catch_up' => ['min_age' => 60, 'max_age' => ProcessStarter::LEASE_SECONDS + 1]]);

        self::assertSame(ProcessStarter::LEASE_SECONDS + 1, $container->getParameter('dmstr_webhook.catch_up.max_age'));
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

// - revised 2026-12-06 (window of the process start catch-up)
