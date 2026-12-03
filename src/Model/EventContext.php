<?php

// file generated with AI assistance: Claude Code - 2026-12-03 18:19:34 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\Model;

/**
 * The source-neutral data an adapter reports about one event, for the
 * filters and the route rule matcher of the intake. Every part is optional:
 * a source leaves out what it does not know (e.g. Basecamp 4 has no
 * discussion), and {@see self::none()} (no actor, no references, all facts
 * unknown, no attributes) is what the intake assumes for an event without
 * a context.
 *
 *  - `actor`: who caused the event; null when the source does not say. In
 *    the mode `process` an event without actor is not on the allowlist.
 *  - `project`, `target`, `note`, `discussion`: references to the project,
 *    the object the event is about (e.g. kind `merge_request` or `issue`),
 *    the triggering note or comment, and the thread it belongs to.
 *  - `facts`: the four tri-state trigger facts ({@see EventFacts}).
 *  - `attributes`: values for the route rule matcher by name, of the kinds
 *    the adapter declares in its {@see FilterAttributes}; string, int or
 *    bool only.
 *
 * Deliberately absent: any text of the source object. The body of a
 * note reaches nobody through this context; it stays in the stored
 * payload. Keep attribute values free of it as well.
 */
final readonly class EventContext
{
    /**
     * @param array<string, string|int|bool> $attributes
     */
    public function __construct(
        public ?Actor $actor = null,
        public ?Reference $project = null,
        public ?Reference $target = null,
        public ?Reference $note = null,
        public ?Reference $discussion = null,
        public EventFacts $facts = new EventFacts(),
        public array $attributes = [],
    ) {
        foreach ($attributes as $name => $value) {
            FilterAttributes::assertName($name);
            if (null === AttributeKind::of($value)) {
                throw new \InvalidArgumentException(\sprintf('The value of attribute "%s" must be a string, an int or a bool, %s given.', $name, get_debug_type($value)));
            }
        }
    }

    /** No actor, no references, all facts unknown, no attributes. */
    public static function none(): self
    {
        return new self();
    }

    /** The actor id; null without an actor. */
    public function actorId(): ?string
    {
        return $this->actor?->id;
    }

    /** The value of an attribute; null when the event does not carry it. */
    public function attribute(string $name): string|int|bool|null
    {
        return $this->attributes[$name] ?? null;
    }
}

// - revised 2026-12-03 (internal rule marker removed from the class doc)
