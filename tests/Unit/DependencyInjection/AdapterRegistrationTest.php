<?php

// file generated with AI assistance: Claude Code - 2026-11-30 21:46:11 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\Tests\Unit\DependencyInjection;

use Dmstr\Webhook\Adapter\Basecamp4Parser;
use Dmstr\Webhook\Adapter\GitlabParser;
use Dmstr\Webhook\Adapter\PassthroughParser;
use Dmstr\Webhook\Adapter\PassthroughPathParser;
use Dmstr\Webhook\Adapter\StandardWebhooksParser;
use Dmstr\Webhook\DependencyInjection\Compiler\RemoveDisabledAdaptersPass;
use Dmstr\Webhook\WebhookBundle;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\Compiler\AttributeAutoconfigurationPass;
use Symfony\Component\DependencyInjection\Compiler\ResolveClassPass;
use Symfony\Component\DependencyInjection\Compiler\ResolveInstanceofConditionalsPass;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * Container inspection without kernel: the bundle's real service
 * definitions (config/services.yaml) after the class resolution, the
 * autoconfiguration and
 * {@see RemoveDisabledAdaptersPass}. A disabled adapter registers no
 * service; by default only `passthrough` is registered.
 */
final class AdapterRegistrationTest extends TestCase
{
    private const array ADAPTERS = [
        'basecamp4' => Basecamp4Parser::class,
        'gitlab' => GitlabParser::class,
        'passthrough' => PassthroughParser::class,
        'passthrough_path' => PassthroughPathParser::class,
        'standard_webhooks' => StandardWebhooksParser::class,
    ];

    /**
     * @return iterable<string, array{array<string, bool>, list<string>}>
     */
    public static function configurations(): iterable
    {
        yield 'defaults' => [[], ['passthrough']];
        yield 'all enabled' => [['basecamp4' => true, 'gitlab' => true, 'passthrough_path' => true, 'standard_webhooks' => true], ['basecamp4', 'gitlab', 'passthrough', 'passthrough_path', 'standard_webhooks']];
        yield 'basecamp4 enabled' => [['basecamp4' => true], ['basecamp4', 'passthrough']];
        yield 'basecamp4 switched off' => [['basecamp4' => false, 'gitlab' => true], ['gitlab', 'passthrough']];
        yield 'only basecamp4' => [['basecamp4' => true, 'passthrough' => false], ['basecamp4']];
        yield 'gitlab enabled' => [['gitlab' => true], ['gitlab', 'passthrough']];
        yield 'gitlab switched off' => [['gitlab' => false, 'standard_webhooks' => true], ['passthrough', 'standard_webhooks']];
        yield 'only gitlab' => [['gitlab' => true, 'passthrough' => false], ['gitlab']];
        yield 'passthrough switched off' => [['passthrough' => false, 'standard_webhooks' => true], ['standard_webhooks']];
    }

    /**
     * @param array<string, bool> $adapters
     * @param list<string>        $expected
     */
    #[DataProvider('configurations')]
    public function testOnlyEnabledAdaptersAreRegistered(array $adapters, array $expected): void
    {
        $container = self::build($adapters);

        foreach (self::ADAPTERS as $source => $class) {
            self::assertSame(\in_array($source, $expected, true), $container->hasDefinition($class), $source);
        }

        $tagged = [];
        foreach ($container->findTaggedServiceIds(WebhookBundle::ADAPTER_TAG) as $tags) {
            $tagged[] = $tags[0]['source'];
        }
        sort($tagged);
        self::assertSame($expected, $tagged);
    }

    /**
     * @param array<string, bool> $adapters
     */
    private static function build(array $adapters): ContainerBuilder
    {
        $container = new ContainerBuilder();
        $container->setParameter('kernel.environment', 'test');
        $container->setParameter('kernel.build_dir', sys_get_temp_dir());
        $extension = new WebhookBundle()->getContainerExtension();
        self::assertNotNull($extension);
        $extension->load([['adapters' => $adapters]], $container);

        // In the order of the kernel's passes: services defined by class
        // name only (StandardWebhooksParser with its clock argument) get
        // their class before the attributes are read.
        new ResolveClassPass()->process($container);
        new AttributeAutoconfigurationPass()->process($container);
        new ResolveInstanceofConditionalsPass()->process($container);
        new RemoveDisabledAdaptersPass()->process($container);

        return $container;
    }
}

// - revised 2026-12-03 (GitLab adapter: registered only when enabled)
// - revised 2026-12-03 (Basecamp 4 adapter: registered only when enabled)
