<?php

// file generated with AI assistance: Claude Code - 2026-12-05 23:45:29 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\Process\Start;

/**
 * What {@see ProcessStarter::start()} did with one event; a failure is a
 * {@see ProcessStartFailedException} instead.
 */
enum ProcessStartOutcome: string
{
    /** A new process instance was started and recorded: the event is `started`. */
    case Started = 'started';

    /**
     * An instance of an earlier attempt (started in the engine, not recorded
     * at the event) was found by business key and endpoint and recorded: the
     * event is `started`, nothing was started.
     */
    case FoundExisting = 'found_existing';

    /**
     * Nothing to do: the event does not exist, is not `routed`, or already
     * has a process instance (a late or duplicate message).
     */
    case NothingToDo = 'nothing_to_do';

    /** Another attempt holds an unexpired claim on the event; it starts the process. */
    case ClaimLost = 'claim_lost';

    /**
     * An instance was started or found, but the event changed meanwhile (no
     * longer `routed` without instance), so it was not recorded.
     */
    case NotRecorded = 'not_recorded';
}
