<?php

// file generated with AI assistance: Claude Code - 2026-12-04 16:36:53 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\Reply\Gitlab;

/**
 * What a note is posted on; the value is the resource segment of the GitLab
 * API path (`/projects/:id/<value>/:iid/…`).
 */
enum GitlabNoteable: string
{
    case MergeRequest = 'merge_requests';
    case Issue = 'issues';
}
