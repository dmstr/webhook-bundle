<?php

// file generated with AI assistance: Claude Code - 2026-12-04 16:36:53 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\Reply\Gitlab\Exception;

/**
 * A request to GitLab failed: an HTTP error status, a redirect (never
 * followed), a transport error or a response of an unexpected shape.
 * {@see self::$statusCode} is the HTTP status; null when no response arrived.
 */
class GitlabRequestFailedException extends GitlabReplyException
{
    public function __construct(
        string $message,
        public readonly ?int $statusCode = null,
    ) {
        parent::__construct($message, $statusCode ?? 0);
    }
}
