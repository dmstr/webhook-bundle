<?php

// file generated with AI assistance: Claude Code - 2026-12-03 18:19:34 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\Model;

/**
 * The value kind of a filter attribute an adapter declares (see
 * {@see FilterAttributes}); route rules on the attribute are validated
 * against it, and the event's value must be of it.
 */
enum AttributeKind: string
{
    case String = 'string';
    case Integer = 'integer';
    case Boolean = 'boolean';

    /** Whether a value is of this kind (strict: `"1"` is not an integer, `1` not a boolean). */
    public function accepts(mixed $value): bool
    {
        return match ($this) {
            self::String => \is_string($value),
            self::Integer => \is_int($value),
            self::Boolean => \is_bool($value),
        };
    }

    /** The kind of a value; null for any value that is not a string, an int or a bool. */
    public static function of(mixed $value): ?self
    {
        return match (true) {
            \is_string($value) => self::String,
            \is_int($value) => self::Integer,
            \is_bool($value) => self::Boolean,
            default => null,
        };
    }
}
