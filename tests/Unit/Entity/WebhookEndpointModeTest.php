<?php

// file generated with AI assistance: Claude Code - 2026-12-03 18:32:03 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\Tests\Unit\Entity;

use Dmstr\Webhook\Entity\WebhookEndpoint;
use Dmstr\Webhook\Entity\WebhookEvent;
use Dmstr\Webhook\Model\EndpointMode;
use Dmstr\Webhook\Tests\Support\InMemoryWebhookStore;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Validator\Constraints\Choice;
use Symfony\Component\Validator\Constraints\NotNull;

/**
 * The endpoint mode without kernel and database: no default, the two
 * values, the validation the admin API and the console share, and the
 * event status `handled`.
 */
final class WebhookEndpointModeTest extends TestCase
{
    public function testTheModesAndTheirValues(): void
    {
        self::assertSame(['process', 'handler'], EndpointMode::values());
        self::assertSame(EndpointMode::Process, EndpointMode::from('process'));
        self::assertSame(EndpointMode::Handler, EndpointMode::from('handler'));
    }

    public function testANewEndpointHasNoMode(): void
    {
        $endpoint = new WebhookEndpoint();

        self::assertNull($endpoint->getMode());
        self::assertFalse($endpoint->isProcessMode());
        self::assertFalse($endpoint->isHandlerMode());
    }

    public function testTheModeIsSetAndAsked(): void
    {
        $endpoint = new WebhookEndpoint()->setMode('process');
        self::assertSame('process', $endpoint->getMode());
        self::assertTrue($endpoint->isProcessMode());
        self::assertFalse($endpoint->isHandlerMode());

        $endpoint->setMode(EndpointMode::Handler->value);
        self::assertSame('handler', $endpoint->getMode());
        self::assertTrue($endpoint->isHandlerMode());
        self::assertFalse($endpoint->isProcessMode());

        $endpoint->setMode('unknown');
        self::assertFalse($endpoint->isHandlerMode());
        self::assertFalse($endpoint->isProcessMode());
    }

    /**
     * @return iterable<string, array{?string, list<string>}>
     */
    public static function modes(): iterable
    {
        yield 'process' => ['process', []];
        yield 'handler' => ['handler', []];
        yield 'missing' => [null, [NotNull::IS_NULL_ERROR]];
        yield 'empty' => ['', [Choice::NO_SUCH_CHOICE_ERROR]];
        yield 'unknown' => ['route', [Choice::NO_SUCH_CHOICE_ERROR]];
        yield 'upper case' => ['Handler', [Choice::NO_SUCH_CHOICE_ERROR]];
    }

    /**
     * @param list<string> $codes
     */
    #[DataProvider('modes')]
    public function testTheModeIsValidated(?string $mode, array $codes): void
    {
        $violations = new InMemoryWebhookStore()->validator->validateProperty(new WebhookEndpoint()->setMode($mode), 'mode');

        $actual = [];
        foreach ($violations as $violation) {
            $actual[] = (string) $violation->getCode();
        }
        self::assertSame($codes, $actual);
    }

    public function testHandledIsATerminalEventStatus(): void
    {
        self::assertSame('handled', WebhookEvent::STATUS_HANDLED);
        self::assertContains(WebhookEvent::STATUS_HANDLED, WebhookEvent::STATUSES);

        $event = new WebhookEvent(new WebhookEndpoint()->setMode('handler'), 'key', '{}', '/webhook/x', 'webhook.passthrough');
        $event->setStatus(WebhookEvent::STATUS_HANDLED, 'processed by the handler');
        self::assertSame('handled', $event->getStatus());
        self::assertSame('processed by the handler', $event->getReason());
    }
}
