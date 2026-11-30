<?php

// file generated with AI assistance: Claude Code - 2026-11-27 21:41:27 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\DependencyInjection\Compiler;

use Dmstr\Webhook\WebhookBundle;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Exception\InvalidArgumentException;

/**
 * Removes every service tagged `dmstr_webhook.adapter` whose `source` is not
 * in `dmstr_webhook.enabled_adapters`, together with the aliases pointing to
 * it. What remains tagged is exactly the set of enabled adapters.
 */
final class RemoveDisabledAdaptersPass implements CompilerPassInterface
{
    public function process(ContainerBuilder $container): void
    {
        if (!$container->hasParameter('dmstr_webhook.enabled_adapters')) {
            return;
        }

        /** @var list<string> $enabled */
        $enabled = $container->getParameter('dmstr_webhook.enabled_adapters');
        $removed = [];

        foreach ($container->findTaggedServiceIds(WebhookBundle::ADAPTER_TAG, true) as $id => $tags) {
            foreach ($tags as $attributes) {
                $source = $attributes['source'] ?? null;
                if (!\is_string($source) || '' === $source) {
                    throw new InvalidArgumentException(\sprintf('The service "%s" is tagged "%s" without a "source" attribute.', $id, WebhookBundle::ADAPTER_TAG));
                }
                if (!\in_array($source, $enabled, true)) {
                    $container->removeDefinition($id);
                    $removed[$id] = true;
                    break;
                }
            }
        }

        foreach ($container->getAliases() as $aliasId => $alias) {
            if (isset($removed[(string) $alias])) {
                $container->removeAlias($aliasId);
            }
        }
    }
}
