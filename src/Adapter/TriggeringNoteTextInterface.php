<?php

// file generated with AI assistance: Claude Code - 2026-12-07 11:54:23 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\Adapter;

/**
 * Optional adapter capability: the text of the note (comment) that
 * triggered an event, read from the stored raw payload, so that a consumer
 * (e.g. the answer worker) needs no knowledge of the source's payload
 * format. An adapter that does not implement this interface lacks the
 * capability.
 *
 * The text is untrusted input of any user of the source: never log it,
 * never put it into the event context or a process variable.
 */
interface TriggeringNoteTextInterface
{
    /**
     * The text of the note that triggered the event, read from the stored raw payload
     * (WebhookEvent::getPayload()); null when the payload is not a note of this source,
     * is not valid JSON, or carries no (or an empty / whitespace-only) text. Never throws.
     */
    public function triggeringNoteText(string $payload): ?string;
}
