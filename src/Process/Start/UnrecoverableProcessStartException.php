<?php

// file generated with AI assistance: Claude Code - 2026-12-05 23:45:29 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\Process\Start;

use Symfony\Component\Messenger\Exception\UnrecoverableExceptionInterface;

/**
 * A {@see ProcessStartFailedException} of a category no retry can change
 * ({@see ProcessStartFailure::UNRECOVERABLE}): Messenger gives the message
 * up at once, and {@see ProcessStartFailureListener} sets the event to
 * `failed`. Created through {@see ProcessStartFailedException::of()}.
 */
final class UnrecoverableProcessStartException extends ProcessStartFailedException implements UnrecoverableExceptionInterface
{
}
