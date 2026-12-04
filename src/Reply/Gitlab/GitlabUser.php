<?php

// file generated with AI assistance: Claude Code - 2026-12-04 16:36:53 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\Reply\Gitlab;

/**
 * The user of the reply connection's token (`GET /api/v4/user`): the
 * endpoint's own identity on GitLab.
 */
final readonly class GitlabUser
{
    public function __construct(
        public int $id,
        public string $username,
        public string $name,
        public bool $bot,
    ) {
    }
}
