<?php

// file generated with AI assistance: Claude Code - 2026-12-03 18:19:34 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\Model;

/**
 * A tri-state fact an adapter reports about an event: yes, no, or the
 * source does not know ({@see self::Unknown}).
 *
 * An unknown fact never triggers its filter: a filter that fires on
 * {@see self::Yes} (system generated, edit, confidential or internal) or
 * on {@see self::No} (does not mention the endpoint) lets an unknown fact
 * pass. Use {@see self::isYes()} and {@see self::isNo()}, never a negation
 * of the other, so that unknown stays neutral.
 */
enum Fact: string
{
    case Yes = 'yes';
    case No = 'no';
    case Unknown = 'unknown';

    /** Yes for true, No for false, Unknown for null. */
    public static function fromBool(?bool $value): self
    {
        return match ($value) {
            true => self::Yes,
            false => self::No,
            null => self::Unknown,
        };
    }

    public function isYes(): bool
    {
        return self::Yes === $this;
    }

    public function isNo(): bool
    {
        return self::No === $this;
    }

    public function isKnown(): bool
    {
        return self::Unknown !== $this;
    }

    /** True for Yes, false for No, null for Unknown. */
    public function toBool(): ?bool
    {
        return match ($this) {
            self::Yes => true,
            self::No => false,
            self::Unknown => null,
        };
    }
}
