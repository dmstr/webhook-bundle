<?php

// file generated with AI assistance: Claude Code - 2026-12-03 18:19:34 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\Tests\Unit\Model;

use Dmstr\Webhook\Model\Actor;
use Dmstr\Webhook\Model\EventContext;
use Dmstr\Webhook\Model\EventFacts;
use Dmstr\Webhook\Model\Fact;
use Dmstr\Webhook\Model\Reference;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The source-neutral event context of the adapter contract: defaults are
 * absent or unknown, the tri-state facts, actor and reference validation,
 * and attribute values restricted to string, int and bool.
 */
final class EventContextTest extends TestCase
{
    public function testNoneHasNoActorNoReferencesUnknownFactsNoAttributes(): void
    {
        foreach ([EventContext::none(), new EventContext()] as $context) {
            self::assertNull($context->actor);
            self::assertNull($context->actorId());
            self::assertNull($context->project);
            self::assertNull($context->target);
            self::assertNull($context->note);
            self::assertNull($context->discussion);
            self::assertSame([], $context->attributes);
            self::assertNull($context->attribute('anything'));
            self::assertEquals(EventFacts::unknown(), $context->facts);
        }
    }

    public function testFactsDefaultToUnknown(): void
    {
        $facts = new EventFacts();

        foreach ([$facts->systemGenerated, $facts->edit, $facts->confidential, $facts->mentionsEndpoint] as $fact) {
            self::assertSame(Fact::Unknown, $fact);
            self::assertFalse($fact->isYes());
            self::assertFalse($fact->isNo());
            self::assertFalse($fact->isKnown());
        }

        $partial = new EventFacts(edit: Fact::Yes, mentionsEndpoint: Fact::No);
        self::assertSame(Fact::Unknown, $partial->systemGenerated);
        self::assertSame(Fact::Yes, $partial->edit);
        self::assertSame(Fact::Unknown, $partial->confidential);
        self::assertSame(Fact::No, $partial->mentionsEndpoint);
    }

    /**
     * @return iterable<string, array{?bool, Fact, bool, bool, bool}>
     */
    public static function tristate(): iterable
    {
        yield 'yes' => [true, Fact::Yes, true, false, true];
        yield 'no' => [false, Fact::No, false, true, true];
        yield 'unknown' => [null, Fact::Unknown, false, false, false];
    }

    #[DataProvider('tristate')]
    public function testTristate(?bool $bool, Fact $fact, bool $yes, bool $no, bool $known): void
    {
        self::assertSame($fact, Fact::fromBool($bool));
        self::assertSame($bool, $fact->toBool());
        self::assertSame($yes, $fact->isYes());
        self::assertSame($no, $fact->isNo());
        self::assertSame($known, $fact->isKnown());
        self::assertSame($fact, Fact::from($fact->value));
    }

    public function testFullContext(): void
    {
        $context = new EventContext(
            actor: new Actor('4711', 'Some One'),
            project: new Reference(Reference::PROJECT, '12'),
            target: new Reference(Reference::MERGE_REQUEST, '3'),
            note: new Reference(Reference::NOTE, '901'),
            discussion: new Reference(Reference::DISCUSSION, 'a1b2c3'),
            facts: new EventFacts(Fact::No, Fact::No, Fact::No, Fact::Yes),
            attributes: ['project_id' => 12, 'target_kind' => 'merge_request', 'draft' => false],
        );

        self::assertSame('4711', $context->actorId());
        self::assertSame('Some One', $context->actor?->displayName);
        self::assertSame('merge_request', $context->target?->kind);
        self::assertSame('3', $context->target?->id);
        self::assertSame('a1b2c3', $context->discussion?->id);
        self::assertTrue($context->facts->mentionsEndpoint->isYes());
        self::assertSame(12, $context->attribute('project_id'));
        self::assertFalse($context->attribute('draft'));
        self::assertNull($context->attribute('missing'));
    }

    public function testActorWithoutDisplayName(): void
    {
        $actor = new Actor('42');

        self::assertSame('42', $actor->id);
        self::assertNull($actor->displayName);
    }

    public function testEmptyActorIdIsRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new Actor(' ');
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function invalidReferences(): iterable
    {
        yield 'empty kind' => ['', '1'];
        yield 'camel case kind' => ['mergeRequest', '1'];
        yield 'kind with dash' => ['merge-request', '1'];
        yield 'empty id' => ['issue', ''];
        yield 'blank id' => ['issue', '  '];
    }

    #[DataProvider('invalidReferences')]
    public function testInvalidReferenceIsRejected(string $kind, string $id): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new Reference($kind, $id);
    }

    /**
     * @return iterable<string, array{array<mixed>}>
     */
    public static function invalidAttributes(): iterable
    {
        yield 'float value' => [['score' => 1.5]];
        yield 'null value' => [['label' => null]];
        yield 'array value' => [['labels' => ['a']]];
        yield 'integer key' => [[0 => 'x']];
        yield 'upper case key' => [['Label' => 'x']];
        yield 'too long key' => [[str_repeat('a', 65) => 'x']];
    }

    /**
     * @param array<mixed> $attributes
     */
    #[DataProvider('invalidAttributes')]
    public function testInvalidAttributesAreRejected(array $attributes): void
    {
        $this->expectException(\InvalidArgumentException::class);
        // @phpstan-ignore argument.type
        new EventContext(attributes: $attributes);
    }
}
