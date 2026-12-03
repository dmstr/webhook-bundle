<?php

// file generated with AI assistance: Claude Code - 2026-12-03 18:19:34 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\Tests\Unit\Adapter;

use Dmstr\Webhook\Adapter\AbstractWebhookParser;
use Dmstr\Webhook\Adapter\PassthroughParser;
use Dmstr\Webhook\Adapter\PassthroughPathParser;
use Dmstr\Webhook\Adapter\StandardWebhooksParser;
use Dmstr\Webhook\Adapter\VerificationStrategy;
use Dmstr\Webhook\Adapter\WebhookAdapterInterface;
use Dmstr\Webhook\Adapter\WebhookRemoteEvent;
use Dmstr\Webhook\Intake\WebhookIntake;
use Dmstr\Webhook\Model\Actor;
use Dmstr\Webhook\Model\AttributeKind;
use Dmstr\Webhook\Model\EventContext;
use Dmstr\Webhook\Model\EventFacts;
use Dmstr\Webhook\Model\Fact;
use Dmstr\Webhook\Model\FilterAttributes;
use Dmstr\Webhook\Model\Reference;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\RemoteEvent\RemoteEvent;

/**
 * The extended adapter contract: a plain RemoteEvent and a WebhookRemoteEvent
 * without context read as "no actor, no references, all facts unknown, no
 * attributes"; existing adapters declare no filter attributes and return
 * events without context; an adapter can declare attributes and read the
 * endpoint handle the intake passes along.
 */
final class AdapterContractTest extends TestCase
{
    private const string TOKEN = 'contract-token-0123456789abcdefghijklmn';

    public function testPlainRemoteEventHasNoContextAndNoTime(): void
    {
        $event = new RemoteEvent('some.type', 'key-1', ['a' => 1]);

        self::assertEquals(EventContext::none(), WebhookRemoteEvent::contextOf($event));
        self::assertNull(WebhookRemoteEvent::timeOf($event));
    }

    public function testWebhookRemoteEventWithoutContextHasNone(): void
    {
        $time = new \DateTimeImmutable('2026-12-03T10:00:00Z');
        $event = new WebhookRemoteEvent('some.type', 'key-1', ['a' => 1], $time);

        self::assertEquals(EventContext::none(), $event->getContext());
        self::assertEquals(EventContext::none(), WebhookRemoteEvent::contextOf($event));
        self::assertSame($time, WebhookRemoteEvent::timeOf($event));
        self::assertSame('key-1', $event->getId());
        self::assertSame('some.type', $event->getName());
        self::assertSame(['a' => 1], $event->getPayload());
    }

    public function testWebhookRemoteEventCarriesItsContext(): void
    {
        $context = new EventContext(
            actor: new Actor('7'),
            target: new Reference(Reference::ISSUE, '5'),
            facts: new EventFacts(confidential: Fact::Yes),
            attributes: ['target_kind' => 'issue'],
        );
        $event = new WebhookRemoteEvent('note', 'key-2', ['b' => 2], null, $context);

        self::assertSame($context, $event->getContext());
        self::assertSame($context, WebhookRemoteEvent::contextOf($event));
        self::assertNull($event->getTime());
        self::assertSame(['b' => 2], $event->getPayload());
    }

    public function testExistingAdaptersDeclareNoAttributesAndReturnNoContext(): void
    {
        $adapters = [new PassthroughParser(), new PassthroughPathParser(), new StandardWebhooksParser()];
        foreach ($adapters as $adapter) {
            self::assertTrue($adapter->filterAttributes()->isEmpty(), $adapter::class);
        }

        $request = Request::create('/webhook/x', 'POST', server: ['HTTP_X_WEBHOOK_TOKEN' => self::TOKEN], content: '{"n":1}');
        $request->attributes->set(WebhookIntake::ENDPOINT_HANDLE_ATTRIBUTE, 'some-bot');
        $event = (new PassthroughParser())->parse($request, self::TOKEN);

        self::assertInstanceOf(RemoteEvent::class, $event);
        self::assertEquals(EventContext::none(), WebhookRemoteEvent::contextOf($event));
    }

    public function testAdapterDeclaresAttributesAndReadsTheEndpointHandle(): void
    {
        $adapter = new class extends AbstractWebhookParser {
            public function verificationStrategy(): VerificationStrategy
            {
                return VerificationStrategy::HeaderToken;
            }

            public function filterAttributes(): FilterAttributes
            {
                return new FilterAttributes(['kind' => AttributeKind::String]);
            }

            protected function doParse(Request $request, #[\SensitiveParameter] string $secret): RemoteEvent
            {
                $handle = self::endpointHandle($request);

                return new WebhookRemoteEvent('sample', self::bodyHash($request), self::jsonPayload($request), null, new EventContext(
                    facts: new EventFacts(mentionsEndpoint: null === $handle ? Fact::Unknown : Fact::fromBool(str_contains($request->getContent(), '@'.$handle))),
                    attributes: ['kind' => 'comment'],
                ));
            }
        };
        self::assertInstanceOf(WebhookAdapterInterface::class, $adapter);
        self::assertSame(AttributeKind::String, $adapter->filterAttributes()->kind('kind'));

        $mentioned = Request::create('/webhook/x', 'POST', content: '{"text":"hi @some-bot"}');
        $mentioned->attributes->set(WebhookIntake::ENDPOINT_HANDLE_ATTRIBUTE, 'some-bot');
        self::assertSame(Fact::Yes, WebhookRemoteEvent::contextOf($adapter->parse($mentioned, 's') ?? self::fail())->facts->mentionsEndpoint);

        $withoutHandle = Request::create('/webhook/x', 'POST', content: '{"text":"hi @some-bot"}');
        $withoutHandle->attributes->set(WebhookIntake::ENDPOINT_HANDLE_ATTRIBUTE, null);
        $context = WebhookRemoteEvent::contextOf($adapter->parse($withoutHandle, 's') ?? self::fail());
        self::assertSame(Fact::Unknown, $context->facts->mentionsEndpoint);
        self::assertTrue($adapter->filterAttributes()->accepts('kind', $context->attribute('kind')));
    }
}
