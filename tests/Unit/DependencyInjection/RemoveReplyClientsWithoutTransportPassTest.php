<?php

// file generated with AI assistance: Claude Code - 2026-12-04 16:45:30 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\Tests\Unit\DependencyInjection;

use Dmstr\Webhook\DependencyInjection\Compiler\RemoveReplyClientsWithoutTransportPass;
use Dmstr\Webhook\Reply\Gitlab\GitlabReplyClient;
use Dmstr\Webhook\WebhookBundle;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\HttpClient\MockHttpClient;

/**
 * The reply clients stay only when their transport resolves to a service:
 * the application's `http_client` or the host's own definition of
 * `dmstr_webhook.reply_http_client`. No kernel, no database.
 */
final class RemoveReplyClientsWithoutTransportPassTest extends TestCase
{
    public function testWithoutHttpClientTheClientsAreRemoved(): void
    {
        $container = self::withClient();
        $container->setAlias('reply_client_alias', GitlabReplyClient::class);
        $container->register('unrelated', \stdClass::class);

        new RemoveReplyClientsWithoutTransportPass()->process($container);

        self::assertFalse($container->has(GitlabReplyClient::class));
        self::assertFalse($container->has(WebhookBundle::REPLY_HTTP_CLIENT));
        self::assertFalse($container->hasAlias('reply_client_alias'));
        self::assertTrue($container->hasDefinition('unrelated'));
    }

    public function testTheApplicationsHttpClientKeepsTheClients(): void
    {
        $container = self::withClient();
        $container->register('http_client', MockHttpClient::class);

        new RemoveReplyClientsWithoutTransportPass()->process($container);

        self::assertTrue($container->hasDefinition(GitlabReplyClient::class));
        self::assertTrue($container->hasAlias(WebhookBundle::REPLY_HTTP_CLIENT));
    }

    public function testTheHostsOwnTransportKeepsTheClients(): void
    {
        $container = self::withClient();
        $container->removeAlias(WebhookBundle::REPLY_HTTP_CLIENT);
        $container->register(WebhookBundle::REPLY_HTTP_CLIENT, MockHttpClient::class);

        new RemoveReplyClientsWithoutTransportPass()->process($container);

        self::assertTrue($container->hasDefinition(GitlabReplyClient::class));
        self::assertTrue($container->hasDefinition(WebhookBundle::REPLY_HTTP_CLIENT));
    }

    public function testWithoutAReplyTransportNothingChanges(): void
    {
        $container = new ContainerBuilder();
        $container->register('unrelated', \stdClass::class);

        new RemoveReplyClientsWithoutTransportPass()->process($container);

        self::assertTrue($container->hasDefinition('unrelated'));
    }

    /** The registration of the bundle: the client and the transport alias of `http_client`. */
    private static function withClient(): ContainerBuilder
    {
        $container = new ContainerBuilder();
        $container->register(GitlabReplyClient::class, GitlabReplyClient::class);
        $container->setAlias(WebhookBundle::REPLY_HTTP_CLIENT, 'http_client');

        return $container;
    }
}
