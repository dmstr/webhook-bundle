<?php

// file generated with AI assistance: Claude Code - 2026-12-03 18:19:34 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\Model;

/**
 * The four trigger facts an adapter reports about an event, each
 * {@see Fact::Unknown} by default. The filter of each fact and the value
 * that triggers it:
 *
 *  - `systemGenerated`: the source generated the event itself (e.g. a
 *    GitLab system note); filter fires on {@see Fact::Yes};
 *  - `edit`: the event is the edit of something that existed before (e.g.
 *    an edited note); filter fires on {@see Fact::Yes};
 *  - `confidential`: the event belongs to a confidential object or is an
 *    internal note; filter fires on {@see Fact::Yes};
 *  - `mentionsEndpoint`: the event's text mentions the endpoint's handle
 *    (request attribute
 *    {@see \Dmstr\Webhook\Intake\WebhookIntake::ENDPOINT_HANDLE_ATTRIBUTE});
 *    the "not mentioned" filter fires on {@see Fact::No}. An adapter whose
 *    event kind cannot mention anyone (e.g. a merge request or tag push
 *    hook) reports No, not Unknown, so such events never pass that filter.
 *
 * An unknown fact never triggers its filter.
 */
final readonly class EventFacts
{
    public function __construct(
        public Fact $systemGenerated = Fact::Unknown,
        public Fact $edit = Fact::Unknown,
        public Fact $confidential = Fact::Unknown,
        public Fact $mentionsEndpoint = Fact::Unknown,
    ) {
    }

    /** All four facts unknown. */
    public static function unknown(): self
    {
        return new self();
    }
}
