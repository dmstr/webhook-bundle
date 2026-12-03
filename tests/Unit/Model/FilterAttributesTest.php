<?php

// file generated with AI assistance: Claude Code - 2026-12-03 18:19:34 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\Tests\Unit\Model;

use Dmstr\Webhook\Model\AttributeKind;
use Dmstr\Webhook\Model\FilterAttributes;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The per-adapter declaration of filter attributes by name and kind, and
 * the strict kind check a route rule value is validated with.
 */
final class FilterAttributesTest extends TestCase
{
    public function testNoneIsEmpty(): void
    {
        $none = FilterAttributes::none();

        self::assertTrue($none->isEmpty());
        self::assertSame([], $none->names());
        self::assertSame([], $none->all());
        self::assertFalse($none->has('project_id'));
        self::assertNull($none->kind('project_id'));
        self::assertFalse($none->accepts('project_id', 1));
    }

    public function testDeclaration(): void
    {
        $declared = new FilterAttributes([
            'target_kind' => AttributeKind::String,
            'project_id' => AttributeKind::Integer,
            'draft' => AttributeKind::Boolean,
        ]);

        self::assertFalse($declared->isEmpty());
        self::assertSame(['draft', 'project_id', 'target_kind'], $declared->names());
        self::assertSame(AttributeKind::Integer, $declared->kind('project_id'));
        self::assertTrue($declared->has('draft'));
        self::assertFalse($declared->has('label'));

        self::assertTrue($declared->accepts('project_id', 12));
        self::assertFalse($declared->accepts('project_id', '12'));
        self::assertTrue($declared->accepts('target_kind', 'issue'));
        self::assertFalse($declared->accepts('target_kind', 1));
        self::assertTrue($declared->accepts('draft', true));
        self::assertFalse($declared->accepts('draft', 1));
        self::assertFalse($declared->accepts('label', 'x'));
    }

    /**
     * @return iterable<string, array{mixed, ?AttributeKind}>
     */
    public static function kinds(): iterable
    {
        yield 'string' => ['x', AttributeKind::String];
        yield 'empty string' => ['', AttributeKind::String];
        yield 'int' => [0, AttributeKind::Integer];
        yield 'bool' => [false, AttributeKind::Boolean];
        yield 'float' => [1.0, null];
        yield 'null' => [null, null];
        yield 'array' => [[], null];
    }

    #[DataProvider('kinds')]
    public function testKindOfValue(mixed $value, ?AttributeKind $kind): void
    {
        self::assertSame($kind, AttributeKind::of($value));
        foreach (AttributeKind::cases() as $case) {
            self::assertSame($case === $kind, $case->accepts($value));
        }
    }

    /**
     * @return iterable<string, array{array<mixed>}>
     */
    public static function invalidDeclarations(): iterable
    {
        yield 'upper case name' => [['ProjectId' => AttributeKind::Integer]];
        yield 'leading digit' => [['1st' => AttributeKind::String]];
        yield 'dash' => [['project-id' => AttributeKind::Integer]];
        yield 'integer key' => [[0 => AttributeKind::String]];
        yield 'too long name' => [[str_repeat('a', FilterAttributes::MAX_NAME_LENGTH + 1) => AttributeKind::String]];
        yield 'kind as string' => [['project_id' => 'integer']];
    }

    /**
     * @param array<mixed> $kinds
     */
    #[DataProvider('invalidDeclarations')]
    public function testInvalidDeclarationIsRejected(array $kinds): void
    {
        $this->expectException(\InvalidArgumentException::class);
        // @phpstan-ignore argument.type
        new FilterAttributes($kinds);
    }

    public function testLongestNameIsAccepted(): void
    {
        $name = str_repeat('a', FilterAttributes::MAX_NAME_LENGTH);

        self::assertTrue((new FilterAttributes([$name => AttributeKind::String]))->has($name));
    }
}
