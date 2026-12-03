<?php

// file generated with AI assistance: Claude Code - 2026-12-03 18:19:34 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\Model;

/**
 * A reference to an object in the source: what kind of object and its
 * identifier as the source names it (in its API and URLs), both strings.
 *
 * `kind` is lower snake_case. Suggested vocabulary, so that routes and
 * processes read alike across sources: `project`, `merge_request`, `issue`,
 * `note`, `discussion`; a source uses its own word where none fits (e.g.
 * `message`, `card`). `id` is opaque to the bundle; where the source scopes
 * an identifier by its project (e.g. the `iid` of a GitLab merge request),
 * the event's project reference completes it.
 *
 * A reference carries no text of the object (note bodies stay in the
 * payload only).
 */
final readonly class Reference
{
    public const string KIND_PATTERN = '/^[a-z][a-z0-9_]*\z/';

    public const string PROJECT = 'project';
    public const string MERGE_REQUEST = 'merge_request';
    public const string ISSUE = 'issue';
    public const string NOTE = 'note';
    public const string DISCUSSION = 'discussion';

    public function __construct(
        public string $kind,
        public string $id,
    ) {
        if (1 !== preg_match(self::KIND_PATTERN, $kind)) {
            throw new \InvalidArgumentException(\sprintf('A reference kind is lower snake_case, "%s" given.', $kind));
        }
        if ('' === trim($id)) {
            throw new \InvalidArgumentException('A reference id must not be empty.');
        }
    }
}

// - revised 2026-12-03 (internal rule marker removed from the docblock)
