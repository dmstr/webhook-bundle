<?php

// file generated with AI assistance: Claude Code - 2026-11-30 21:46:11 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\Tests\Unit\DependencyInjection;

use Dmstr\Webhook\DependencyInjection\Compiler\RemoveDisabledAdaptersPass;
use Dmstr\Webhook\WebhookBundle;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Exception\InvalidArgumentException;

/**
 * A disabled adapter registers nothing: the pass removes every service
 * tagged `dmstr_webhook.adapter` whose source is not enabled, and its
 * aliases. No kernel, no database.
 */
final class RemoveDisabledAdaptersPassTest extends TestCase
{
    public function testOnlyEnabledAdaptersRemain(): void
    {
        $container = new ContainerBuilder();
        $container->setParameter('dmstr_webhook.enabled_adapters', ['passthrough']);
        $container->register('adapter.passthrough', \stdClass::class)->addTag(WebhookBundle::ADAPTER_TAG, ['source' => 'passthrough']);
        $container->register('adapter.gitlab', \stdClass::class)->addTag(WebhookBundle::ADAPTER_TAG, ['source' => 'gitlab']);
        $container->setAlias('gitlab_alias', 'adapter.gitlab');
        $container->register('unrelated', \stdClass::class);

        (new RemoveDisabledAdaptersPass())->process($container);

        self::assertTrue($container->hasDefinition('adapter.passthrough'));
        self::assertFalse($container->hasDefinition('adapter.gitlab'));
        self::assertFalse($container->hasAlias('gitlab_alias'));
        self::assertTrue($container->hasDefinition('unrelated'));
        self::assertSame(['adapter.passthrough'], array_keys($container->findTaggedServiceIds(WebhookBundle::ADAPTER_TAG)));
    }

    public function testATagWithoutSourceFailsTheBuild(): void
    {
        $container = new ContainerBuilder();
        $container->setParameter('dmstr_webhook.enabled_adapters', ['passthrough']);
        $container->register('adapter.broken', \stdClass::class)->addTag(WebhookBundle::ADAPTER_TAG);

        $this->expectException(InvalidArgumentException::class);
        (new RemoveDisabledAdaptersPass())->process($container);
    }
}
