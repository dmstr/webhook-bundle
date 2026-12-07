<?php

// file generated with AI assistance: Claude Code - 2026-12-07 11:56:08 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\Answer\Reply;

/**
 * How posting an answer to the source ended ({@see AnswerReplyPortInterface::post()}).
 * The values are short, stable strings that may be stored as the reason of
 * an event; they never carry text of the answer, the source or a secret.
 */
enum AnswerReplyOutcome: string
{
    case Posted = 'posted';
    /** The reply connection of the endpoint is missing or unusable: retrying is pointless. */
    case ConnectionUnusable = 'reply_connection_unusable';
    /** The target is neither a merge request nor an issue, or the project or target reference is missing: retrying is pointless. */
    case TargetUnsupported = 'reply_target_unsupported';
    /** Any other failure of the request: worth a retry. */
    case Failed = 'reply_failed';
}
