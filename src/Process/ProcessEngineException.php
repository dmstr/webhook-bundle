<?php

// file generated with AI assistance: Claude Code - 2026-12-05 23:08:54 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\Process;

/**
 * The one failure of a {@see ProcessEngineInterface} call. It carries only
 * the reason category ({@see self::$reason}) and the call
 * ({@see self::$call}); its message is built from these two values alone,
 * e.g. `Process engine call "start" failed: engine_unreachable.`
 *
 * Decision on the original exception: it is never attached as `previous`
 * and its message is never copied. The exceptions of the engine client and
 * of the HTTP transport may carry what the engine or the transport said (an
 * engine message, a host, a URL), and Messenger serialises the whole chain
 * of a failed message (`ErrorDetailsStamp` with a `FlattenException`) into
 * the failure transport and its log records. The implementations log
 * nothing either; a caller that logs the failure logs the category.
 */
final class ProcessEngineException extends \RuntimeException
{
    private function __construct(
        public readonly ProcessEngineFailure $reason,
        public readonly ProcessEngineCall $call,
    ) {
        parent::__construct(\sprintf('Process engine call "%s" failed: %s.', $call->value, $reason->value));
    }

    public static function of(ProcessEngineFailure $reason, ProcessEngineCall $call): self
    {
        return new self($reason, $call);
    }
}
