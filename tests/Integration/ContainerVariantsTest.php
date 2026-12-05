<?php

// file generated with AI assistance: Claude Code - 2026-11-30 21:46:11 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\Tests\Integration;

use Dmstr\Flowable\FlowableBundle;
use Dmstr\Webhook\Adapter\Basecamp4Parser;
use Dmstr\Webhook\Adapter\GitlabParser;
use Dmstr\Webhook\Adapter\StandardWebhooksParser;
use Dmstr\Webhook\Adapter\WebhookAdapterRegistry;
use Dmstr\Webhook\Intake\EndpointRateLimiter;
use Dmstr\Webhook\Intake\SlidingWindowLimiter;
use Dmstr\Webhook\Intake\WebhookIntake;
use Dmstr\Webhook\Log\WebhookSecretRedactionProcessor;
use Dmstr\Webhook\Process\Flowable\FlowableProcessEngine;
use Dmstr\Webhook\Process\MissingProcessEngine;
use Dmstr\Webhook\Process\ProcessEngineInterface;
use Dmstr\Webhook\Reply\Gitlab\GitlabReplyClient;
use Dmstr\Webhook\Tests\Kernel\TestKernel;
use Dmstr\Webhook\Tests\Support\FakeProcessEngine;
use Dmstr\Webhook\WebhookBundle;
use Monolog\Logger;
use Psr\Clock\ClockInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Webhook\Exception\RejectWebhookException;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * The container of a host application with and without the optional
 * services the bundle uses, without database:
 *
 * - with the `clock` service, the Standard Webhooks adapter takes it for
 *   its replay window (the test kernel's clock is frozen);
 * - without a `clock` service (a host without symfony/clock) the container
 *   builds and the adapter falls back to the system time;
 * - without a lock factory, without MonologBundle and without `http_client`
 *   (all suggested only) the container builds and the intake services are
 *   complete, the GitLab and Basecamp 4 adapters included; the GitLab reply
 *   client, which has no transport then, is not registered; FlowableBundle
 *   (installed with dmstr/flowable-bundle, a hard requirement) is not
 *   registered either, so the process engine port is the missing
 *   implementation;
 * - the GitLab reply client is registered only with
 *   m4tthumphrey/php-gitlab-api installed and the adapter `gitlab` enabled,
 *   over the application's `http_client` or the host's own reply transport;
 * - the process engine port is the Flowable implementation only with
 *   FlowableBundle registered, the missing implementation without it although
 *   dmstr/flowable-bundle is installed, and the host's own engine where the
 *   host defines one.
 */
final class ContainerVariantsTest extends KernelTestCase
{
    private const string WHSEC = 'whsec_MfKQ9r8GKYqrTwjUPD8ILPZIo2LaLaSw';
    private const string BODY = '{"type":"invoice.paid"}';

    public function testTheAdapterUsesTheClockService(): void
    {
        self::bootKernel();
        $container = self::getContainer();
        self::assertInstanceOf(MockClock::class, $container->get('clock'));
        $parser = self::standardWebhooks();
        self::assertSame($container->get('clock'), self::clockOf($parser));

        // The frozen time is days away from the run time: only the clock
        // makes this delivery current.
        self::assertSame('msg_frozen', $parser->parse(self::signed('msg_frozen', TestKernel::frozenNow()), self::WHSEC)?->getId());

        $this->expectException(RejectWebhookException::class);
        $parser->parse(self::signed('msg_now', time()), self::WHSEC);
    }

    public function testTheContainerBuildsWithoutAClockService(): void
    {
        self::bootKernel(['environment' => TestKernel::ENV_NO_CLOCK]);
        $container = self::getContainer();
        self::assertFalse($container->has('clock'));
        self::assertFalse($container->has(ClockInterface::class));

        $parser = self::standardWebhooks();
        self::assertNull(self::clockOf($parser));
        self::assertSame('msg_now', $parser->parse(self::signed('msg_now', time()), self::WHSEC)?->getId());

        $this->expectException(RejectWebhookException::class);
        $parser->parse(self::signed('msg_frozen', TestKernel::frozenNow()), self::WHSEC);
    }

    public function testTheContainerBuildsWithoutLockFactoryAndMonologBundle(): void
    {
        $kernel = self::bootKernel(['environment' => TestKernel::ENV_MINIMAL]);
        self::assertArrayNotHasKey('MonologBundle', $kernel->getBundles());
        $container = self::getContainer();

        self::assertFalse($container->has('lock.factory'));
        self::assertFalse($container->has('monolog.logger.'.WebhookBundle::LOG_CHANNEL));
        self::assertInstanceOf(EndpointRateLimiter::class, $container->get(EndpointRateLimiter::class));
        self::assertNull(new \ReflectionProperty(SlidingWindowLimiter::class, 'lockFactory')->getValue(new \ReflectionProperty(EndpointRateLimiter::class, 'limiter')->getValue($container->get(EndpointRateLimiter::class))));
        self::assertInstanceOf(WebhookIntake::class, $container->get(WebhookIntake::class));
        self::assertTrue($container->get(WebhookAdapterRegistry::class)->has('passthrough'));
        // The GitLab and Basecamp 4 adapters need none of the optional services.
        self::assertInstanceOf(GitlabParser::class, $container->get(WebhookAdapterRegistry::class)->get(GitlabParser::SOURCE));
        self::assertInstanceOf(Basecamp4Parser::class, $container->get(WebhookAdapterRegistry::class)->get(Basecamp4Parser::SOURCE));
        // Without MonologBundle nothing uses the redaction processor, so the
        // container drops the unused private service.
        self::assertFalse($container->has(WebhookSecretRedactionProcessor::class));
        // Library and adapter are there, the transport is not.
        self::assertFalse($container->has('http_client'));
        self::assertFalse($container->has(GitlabReplyClient::class));
        // FlowableBundle needs MonologBundle; the port stays injectable.
        self::assertArrayNotHasKey('FlowableBundle', $kernel->getBundles());
        self::assertInstanceOf(MissingProcessEngine::class, $container->get(ProcessEngineInterface::class));
    }

    public function testTheProcessEngineIsMissingWithoutFlowableBundle(): void
    {
        $kernel = self::bootKernel();

        self::assertTrue(class_exists(FlowableBundle::class));
        self::assertArrayNotHasKey('FlowableBundle', $kernel->getBundles());
        self::assertInstanceOf(MissingProcessEngine::class, self::getContainer()->get(ProcessEngineInterface::class));
        self::assertFalse(self::getContainer()->has(FlowableProcessEngine::class));
    }

    public function testTheProcessEngineIsFlowableWithFlowableBundle(): void
    {
        $kernel = self::bootKernel(['environment' => TestKernel::ENV_FLOWABLE]);
        self::assertArrayHasKey('FlowableBundle', $kernel->getBundles());
        self::assertArrayHasKey('MonologBundle', $kernel->getBundles());
        $container = self::getContainer();

        $engine = $container->get(ProcessEngineInterface::class);
        self::assertInstanceOf(FlowableProcessEngine::class, $engine);
        // The locator's resolve() as a closure; resolving needs a database.
        self::assertInstanceOf(\Closure::class, new \ReflectionProperty(FlowableProcessEngine::class, 'resolveClient')->getValue($engine));
    }

    public function testTheHostReplacesTheProcessEngine(): void
    {
        $kernel = self::bootKernel(['environment' => TestKernel::ENV_FAKE_ENGINE]);
        self::assertArrayNotHasKey('FlowableBundle', $kernel->getBundles());
        $container = self::getContainer();

        self::assertInstanceOf(FakeProcessEngine::class, $container->get(ProcessEngineInterface::class));
        self::assertSame($container->get(FakeProcessEngine::class), $container->get(ProcessEngineInterface::class));
    }

    public function testTheGitlabReplyClientIsUnknownWithoutTheLibrary(): void
    {
        self::bootKernel(['environment' => TestKernel::ENV_NO_GITLAB_LIBRARY]);
        $container = self::getContainer();

        self::assertContains(GitlabParser::SOURCE, $container->getParameter('dmstr_webhook.enabled_adapters'));
        self::assertTrue($container->has('http_client'));
        self::assertFalse($container->has(GitlabReplyClient::class));
        // The adapter itself needs no library.
        self::assertInstanceOf(GitlabParser::class, $container->get(WebhookAdapterRegistry::class)->get(GitlabParser::SOURCE));
    }

    public function testTheGitlabReplyClientIsUnknownWithTheAdapterOff(): void
    {
        self::bootKernel(['environment' => TestKernel::ENV_GITLAB_OFF]);
        $container = self::getContainer();

        self::assertNotContains(GitlabParser::SOURCE, $container->getParameter('dmstr_webhook.enabled_adapters'));
        self::assertTrue(class_exists(\Gitlab\Client::class));
        self::assertFalse($container->has(GitlabReplyClient::class));
        self::assertFalse($container->get(WebhookAdapterRegistry::class)->has(GitlabParser::SOURCE));
    }

    public function testTheGitlabReplyClientUsesTheApplicationsHttpClient(): void
    {
        self::bootKernel();
        $container = self::getContainer();

        self::assertTrue($container->has(GitlabReplyClient::class));
        $transport = self::transportOf($container->get(GitlabReplyClient::class));
        self::assertNotInstanceOf(MockHttpClient::class, $transport);
        // The log channel `webhook`, like every service of the bundle.
        $logger = new \ReflectionProperty(GitlabReplyClient::class, 'webhookLogger')->getValue($container->get(GitlabReplyClient::class));
        self::assertInstanceOf(Logger::class, $logger);
        self::assertSame(WebhookBundle::LOG_CHANNEL, $logger->getName());
    }

    public function testTheHostReplacesTheReplyTransport(): void
    {
        self::bootKernel(['environment' => TestKernel::ENV_REPLY_TRANSPORT]);
        $container = self::getContainer();

        self::assertSame('dmstr_webhook.reply_http_client', WebhookBundle::REPLY_HTTP_CLIENT);
        // The client keeps a copy of the transport without redirects.
        self::assertInstanceOf(MockHttpClient::class, self::transportOf($container->get(GitlabReplyClient::class)));
    }

    private static function transportOf(mixed $client): HttpClientInterface
    {
        self::assertInstanceOf(GitlabReplyClient::class, $client);
        $transport = new \ReflectionProperty(GitlabReplyClient::class, 'httpClient')->getValue($client);
        self::assertInstanceOf(HttpClientInterface::class, $transport);

        return $transport;
    }

    private static function standardWebhooks(): StandardWebhooksParser
    {
        $parser = self::getContainer()->get(WebhookAdapterRegistry::class)->get(StandardWebhooksParser::SOURCE);
        self::assertInstanceOf(StandardWebhooksParser::class, $parser);

        return $parser;
    }

    private static function clockOf(StandardWebhooksParser $parser): ?ClockInterface
    {
        $clock = new \ReflectionProperty(StandardWebhooksParser::class, 'clock')->getValue($parser);
        self::assertTrue(null === $clock || $clock instanceof ClockInterface);

        return $clock;
    }

    private static function signed(string $id, int $timestamp): Request
    {
        $request = Request::create('/webhook/x', 'POST', content: self::BODY);
        $request->headers->set(StandardWebhooksParser::ID_HEADER, $id);
        $request->headers->set(StandardWebhooksParser::TIMESTAMP_HEADER, (string) $timestamp);
        $request->headers->set(StandardWebhooksParser::SIGNATURE_HEADER, StandardWebhooksParser::sign(self::WHSEC, $id, $timestamp, self::BODY));

        return $request;
    }
}

// - revised 2026-12-03 (GitLab adapter in the minimal variant)
// - revised 2026-12-03 (Basecamp 4 adapter in the minimal variant)
// - revised 2026-12-04 (GitLab reply client: library absent, adapter off, default and host transport, minimal without http_client)
// - revised 2026-12-05 (process engine port: Flowable with FlowableBundle, missing without it and in the minimal variant, the host's fake)
