<?php

// file generated with AI assistance: Claude Code - 2026-12-05 23:45:29 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\Process\Start;

/**
 * The one failure of a process start ({@see ProcessStarter::start()}): it
 * carries only the reason category ({@see self::$category}, a value of
 * {@see ProcessStartFailure}), and its message is built from it alone:
 * `Process start failed: <category>.`
 *
 * Never with a previous exception and never with the text of the original
 * failure: Messenger keeps the message of a failed handler in its log
 * records and, as `ErrorDetailsStamp`, in the retried envelope and the
 * failure transport; the text of an engine, a transport or the database may
 * carry a host, a URL, a secret or parts of a request.
 *
 * Retried by the transport's retry strategy unless the category is
 * unrecoverable: then {@see self::of()} returns an
 * {@see UnrecoverableProcessStartException}, which Messenger does not retry.
 */
class ProcessStartFailedException extends \RuntimeException
{
    public const string MESSAGE = 'Process start failed: %s.';

    public function __construct(public readonly string $category)
    {
        parent::__construct(\sprintf(self::MESSAGE, $category));
    }

    /** The failure of $category: unrecoverable or retryable ({@see ProcessStartFailure::isRetryable()}). */
    public static function of(string $category): self
    {
        return ProcessStartFailure::isRetryable($category) ? new self($category) : new UnrecoverableProcessStartException($category);
    }

    public function isRetryable(): bool
    {
        return ProcessStartFailure::isRetryable($this->category);
    }
}
