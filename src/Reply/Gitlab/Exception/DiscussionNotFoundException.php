<?php

// file generated with AI assistance: Claude Code - 2026-12-04 16:36:53 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\Reply\Gitlab\Exception;

/**
 * GitLab answered a reply with 404: the discussion (or its merge request or
 * issue) does not exist or is not visible to the token's user.
 */
final class DiscussionNotFoundException extends GitlabRequestFailedException
{
}
