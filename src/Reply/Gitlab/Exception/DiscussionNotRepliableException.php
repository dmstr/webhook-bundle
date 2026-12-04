<?php

// file generated with AI assistance: Claude Code - 2026-12-04 16:36:53 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\Reply\Gitlab\Exception;

/**
 * GitLab answered a reply with 400: the discussion cannot be replied to
 * (GitLab: "Discussion can not be replied to."), or the note was rejected.
 */
final class DiscussionNotRepliableException extends GitlabRequestFailedException
{
}
