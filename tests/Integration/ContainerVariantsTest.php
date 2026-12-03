<?php

// file generated with AI assistance: Claude Code - 2026-11-30 21:46:11 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\Tests\Integration;

use Dmstr\Webhook\Adapter\Basecamp4Parser;
use Dmstr\Webhook\Adapter\GitlabParser;
use Dmstr\Webhook\Adapter\StandardWebhooksParser;
use Dmstr\Webhook\Adapter\WebhookAdapterRegistry;
use Dmstr\Webhook\Intake\EndpointRateLimiter;
use Dmstr\Webhook\Intake\SlidingWindowLimiter;
use Dmstr\Webhook\Intake\WebhookIntake;
use Dmstr\Webhook\Log\WebhookSecretRedactionProcessor;
use Dmstr\Webhook\Tests\Kernel\TestKernel;
use Dmstr\Webhook\WebhookBundle;
use Psr\Clock\ClockInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Webhook\Exception\RejectWebhookException;

/**
 * The container of a host application with and without the optional
 * services the bundle uses, without database:
 *
 * - with the `clock` service, the Standard Webhooks adapter takes it for
 *   its replay window (the test kernel's clock is frozen);
 * - without a `clock` service (a host without symfony/clock) the container
 *   builds and the adapter falls back to the system time;
 * - without a lock factory and without MonologBundle (both suggested only)
 *   the container builds and the intake services are complete, the GitLab
 *   and Basecamp 4 adapters included.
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
