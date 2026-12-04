<?php

// file generated with AI assistance: Claude Code - 2026-12-04 16:36:53 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\Reply\Gitlab;

/**
 * A note GitLab created for a reply or a new note: its id, its author (the
 * token's user) and what it belongs to. The note body is not kept; the
 * caller wrote it.
 */
final readonly class GitlabNote
{
    /**
     * @param string|null $type         `DiscussionNote` for a reply in a discussion, null for a plain note
     * @param string      $noteableType `MergeRequest` or `Issue`
     */
    public function __construct(
        public int $id,
        public ?string $type,
        public int $authorId,
        public string $authorUsername,
        public string $noteableType,
        public ?int $noteableIid,
        public ?string $createdAt,
    ) {
    }
}
