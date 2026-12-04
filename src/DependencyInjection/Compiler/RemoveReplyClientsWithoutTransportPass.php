<?php

// file generated with AI assistance: Claude Code - 2026-12-04 16:45:30 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\DependencyInjection\Compiler;

use Dmstr\Webhook\Reply\Gitlab\GitlabReplyClient;
use Dmstr\Webhook\WebhookBundle;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * Removes the reply clients, the reply transport alias and the aliases of
 * the clients when the reply transport {@see WebhookBundle::REPLY_HTTP_CLIENT}
 * resolves to no service: by default it is an alias of FrameworkBundle's
 * `http_client`, which does not exist without symfony/http-client (only
 * suggested) or with `framework.http_client` disabled. The container then
 * builds as without the clients, and a host that autowires
 * `?GitlabReplyClient $client = null` gets null. A host that defines the
 * transport id itself keeps the clients.
 */
final class RemoveReplyClientsWithoutTransportPass implements CompilerPassInterface
{
    /** Service ids of the clients that take the reply transport. */
    public const array CLIENTS = [GitlabReplyClient::class];

    public function process(ContainerBuilder $container): void
    {
        if (!$container->has(WebhookBundle::REPLY_HTTP_CLIENT) || self::resolves($container, WebhookBundle::REPLY_HTTP_CLIENT)) {
            return;
        }

        $removed = [WebhookBundle::REPLY_HTTP_CLIENT => true];
        $container->removeAlias(WebhookBundle::REPLY_HTTP_CLIENT);
        foreach (self::CLIENTS as $id) {
            if ($container->hasDefinition($id)) {
                $container->removeDefinition($id);
                $removed[$id] = true;
            }
        }

        foreach ($container->getAliases() as $aliasId => $alias) {
            if (isset($removed[(string) $alias])) {
                $container->removeAlias($aliasId);
            }
        }
    }

    private static function resolves(ContainerBuilder $container, string $id): bool
    {
        $seen = [];
        while ($container->hasAlias($id) && !isset($seen[$id])) {
            $seen[$id] = true;
            $id = (string) $container->getAlias($id);
        }

        return $container->hasDefinition($id);
    }
}
