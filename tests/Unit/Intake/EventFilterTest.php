<?php

// file generated with AI assistance: Claude Code - 2026-12-03 18:40:18 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\Tests\Unit\Intake;

use Dmstr\Webhook\Entity\WebhookEndpoint;
use Dmstr\Webhook\Intake\EventFilter;
use Dmstr\Webhook\Model\Actor;
use Dmstr\Webhook\Model\EndpointMode;
use Dmstr\Webhook\Model\EventContext;
use Dmstr\Webhook\Model\EventFacts;
use Dmstr\Webhook\Model\Fact;
use Dmstr\Webhook\Model\IgnoreReason;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The filter decision: every filter alone, the order when several apply,
 * unknown facts, the mode `handler`, the allowlist by id.
 */
final class EventFilterTest extends TestCase
{
    private const string BOT = '9001';
    private const string ALLOWED = '4711';
    private const string STRANGER = '1234';

    private EventFilter $filter;

    protected function setUp(): void
    {
        $this->filter = new EventFilter();
    }

    public function testAMentionByAnAllowedActorPasses(): void
    {
        self::assertNull($this->filter->decide(self::endpoint(), self::context(self::ALLOWED)));
    }

    /**
     * @return iterable<string, array{EventContext, IgnoreReason}>
     */
    public static function singleFilters(): iterable
    {
        yield 'own identity' => [self::context(self::BOT), IgnoreReason::OwnActor];
        yield 'system generated' => [self::context(self::ALLOWED, systemGenerated: Fact::Yes), IgnoreReason::SystemGenerated];
        yield 'edit' => [self::context(self::ALLOWED, edit: Fact::Yes), IgnoreReason::Edit];
        yield 'not mentioned' => [self::context(self::ALLOWED, mentions: Fact::No), IgnoreReason::NotMentioned];
        yield 'confidential' => [self::context(self::ALLOWED, confidential: Fact::Yes), IgnoreReason::Confidential];
        yield 'actor not allowed' => [self::context(self::STRANGER), IgnoreReason::ActorNotAllowed];
        yield 'no actor' => [self::context(null), IgnoreReason::ActorNotAllowed];
    }

    #[DataProvider('singleFilters')]
    public function testEveryFilterAlone(EventContext $context, IgnoreReason $expected): void
    {
        self::assertSame($expected, $this->filter->decide(self::endpoint(), $context));
    }

    /**
     * @return iterable<string, array{EventContext, IgnoreReason}>
     */
    public static function combinedFilters(): iterable
    {
        yield 'own note without mention, confidential' => [self::context(self::BOT, systemGenerated: Fact::Yes, edit: Fact::Yes, confidential: Fact::Yes, mentions: Fact::No), IgnoreReason::OwnActor];
        yield 'system note that is an edit' => [self::context(self::ALLOWED, systemGenerated: Fact::Yes, edit: Fact::Yes), IgnoreReason::SystemGenerated];
        yield 'system note without mention' => [self::context(self::ALLOWED, systemGenerated: Fact::Yes, mentions: Fact::No), IgnoreReason::SystemGenerated];
        yield 'edit without mention' => [self::context(self::ALLOWED, edit: Fact::Yes, mentions: Fact::No), IgnoreReason::Edit];
        yield 'confidential edit' => [self::context(self::ALLOWED, edit: Fact::Yes, confidential: Fact::Yes), IgnoreReason::Edit];
        yield 'confidential note without mention' => [self::context(self::ALLOWED, confidential: Fact::Yes, mentions: Fact::No), IgnoreReason::NotMentioned];
        yield 'stranger without mention' => [self::context(self::STRANGER, mentions: Fact::No), IgnoreReason::NotMentioned];
        yield 'confidential note from outside the allowlist' => [self::context(self::STRANGER, confidential: Fact::Yes), IgnoreReason::Confidential];
        yield 'edit by a stranger' => [self::context(self::STRANGER, edit: Fact::Yes), IgnoreReason::Edit];
        yield 'system note without actor' => [self::context(null, systemGenerated: Fact::Yes), IgnoreReason::SystemGenerated];
    }

    #[DataProvider('combinedFilters')]
    public function testTheFirstFilterInOrderIsTheReason(EventContext $context, IgnoreReason $expected): void
    {
        self::assertSame($expected, $this->filter->decide(self::endpoint(), $context));
    }

    public function testUnknownFactsTriggerNothing(): void
    {
        $context = new EventContext(actor: new Actor(self::ALLOWED), facts: EventFacts::unknown());

        self::assertNull($this->filter->decide(self::endpoint(), $context));
    }

    public function testFactsThatAreNoOrAMentionThatIsYesTriggerNothing(): void
    {
        $context = self::context(self::ALLOWED, systemGenerated: Fact::No, edit: Fact::No, confidential: Fact::No, mentions: Fact::Yes);

        self::assertNull($this->filter->decide(self::endpoint(), $context));
    }

    public function testASourceWithoutActorAndWithoutFactsIsNotOnTheAllowlist(): void
    {
        self::assertSame(IgnoreReason::ActorNotAllowed, $this->filter->decide(self::endpoint(), EventContext::none()));
    }

    public function testAnEmptyAllowlistAllowsNobody(): void
    {
        $endpoint = self::endpoint()->setAllowedActorIds([]);

        self::assertSame(IgnoreReason::ActorNotAllowed, $this->filter->decide($endpoint, self::context(self::ALLOWED)));
    }

    public function testARenamedActorWithTheSameIdPasses(): void
    {
        $context = self::context(self::ALLOWED, displayName: 'Renamed Person');

        self::assertNull($this->filter->decide(self::endpoint(), $context));
    }

    public function testAnotherActorWithAReusedDisplayNameIsNotAllowed(): void
    {
        $context = self::context(self::STRANGER, displayName: 'Allowed Person');

        self::assertSame(IgnoreReason::ActorNotAllowed, $this->filter->decide(self::endpoint(), $context));
    }

    public function testAllowlistEntriesAreComparedAsStrings(): void
    {
        $endpoint = self::endpoint()->setAllowedActorIds([4711]);

        self::assertSame(IgnoreReason::ActorNotAllowed, $this->filter->decide($endpoint, self::context(self::ALLOWED)));
    }

    public function testWithoutOwnIdentityNoEventIsTheOwnOne(): void
    {
        $endpoint = self::endpoint()->setActorId(null)->setAllowedActorIds([self::BOT]);

        self::assertNull($this->filter->decide($endpoint, self::context(self::BOT)));
    }

    public function testAnEventWithoutActorIsNotTheOwnOne(): void
    {
        $endpoint = self::endpoint(EndpointMode::Handler);

        self::assertNull($this->filter->decide($endpoint, EventContext::none()));
    }

    public function testTheHandlerModeDropsOnlyTheOwnIdentity(): void
    {
        $endpoint = self::endpoint(EndpointMode::Handler)->setAllowedActorIds([]);

        self::assertSame(IgnoreReason::OwnActor, $this->filter->decide($endpoint, self::context(self::BOT)));

        foreach ([...self::singleFilters(), ...self::combinedFilters()] as [$context, $expected]) {
            if (IgnoreReason::OwnActor !== $expected) {
                self::assertNull($this->filter->decide($endpoint, $context));
            }
        }
    }

    public function testAnEndpointWithoutModeGetsTheProcessFilters(): void
    {
        $endpoint = self::endpoint()->setMode(null);

        self::assertSame(IgnoreReason::NotMentioned, $this->filter->decide($endpoint, self::context(self::ALLOWED, mentions: Fact::No)));
    }

    private static function endpoint(EndpointMode $mode = EndpointMode::Process): WebhookEndpoint
    {
        return new WebhookEndpoint()
            ->setSlug('bot')
            ->setMode($mode->value)
            ->setActorId(self::BOT)
            ->setAllowedActorIds([self::ALLOWED, '42']);
    }

    private static function context(
        ?string $actorId,
        Fact $systemGenerated = Fact::No,
        Fact $edit = Fact::No,
        Fact $confidential = Fact::No,
        Fact $mentions = Fact::Yes,
        ?string $displayName = null,
    ): EventContext {
        return new EventContext(
            actor: null === $actorId ? null : new Actor($actorId, $displayName),
            facts: new EventFacts($systemGenerated, $edit, $confidential, $mentions),
        );
    }
}
