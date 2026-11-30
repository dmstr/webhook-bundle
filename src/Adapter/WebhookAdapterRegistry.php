<?php

// file generated with AI assistance: Claude Code - 2026-11-27 22:08:51 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\Adapter;

use Dmstr\Webhook\WebhookBundle;
use Psr\Container\ContainerInterface;
use Symfony\Component\DependencyInjection\Attribute\AutowireLocator;

/**
 * The enabled adapters by source (service locator over the tag
 * `dmstr_webhook.adapter`, indexed by its `source` attribute). Disabled
 * adapters were removed from the container, so they are not here.
 */
final readonly class WebhookAdapterRegistry
{
    public function __construct(
        #[AutowireLocator(WebhookBundle::ADAPTER_TAG, indexAttribute: 'source')]
        private ContainerInterface $adapters,
    ) {
    }

    public function has(string $source): bool
    {
        return $this->adapters->has($source);
    }

    /** The adapter of an enabled source; null for an unknown or disabled one. */
    public function get(string $source): ?WebhookAdapterInterface
    {
        if (!$this->adapters->has($source)) {
            return null;
        }
        $adapter = $this->adapters->get($source);

        return $adapter instanceof WebhookAdapterInterface ? $adapter : null;
    }
}
