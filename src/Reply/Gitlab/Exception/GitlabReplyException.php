<?php

// file generated with AI assistance: Claude Code - 2026-12-04 16:36:53 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\Reply\Gitlab\Exception;

/**
 * Base of every error of {@see \Dmstr\Webhook\Reply\Gitlab\GitlabReplyClient}.
 * Messages never carry the token of the reply connection, and no exception
 * of the GitLab library or the HTTP client is chained as previous (their
 * messages are not under this bundle's control).
 */
abstract class GitlabReplyException extends \RuntimeException
{
}
