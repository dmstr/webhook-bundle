<?php

// file generated with AI assistance: Claude Code - 2026-12-05 23:45:29 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\Process\Start;

use Dmstr\Webhook\Process\ProcessEngineFailure;

/**
 * The reason categories of a failed process start, stored as the reason of
 * an event that ends `failed`: the values of {@see ProcessEngineFailure}
 * (the engine port's categories) and the ones of the start itself:
 *
 *  - {@see self::ROUTE_MISSING}: the route the intake matched no longer
 *    exists (deleted after the event was routed), so neither the process
 *    definition key nor the agent and variables are known;
 *  - {@see self::ENDPOINT_NOT_PROCESS}: the endpoint is no longer in the mode
 *    `process` (an endpoint in the mode `handler` never starts a process);
 *  - {@see self::START_FAILED}: anything else that failed (e.g. the
 *    database); never the text of the failure.
 *
 * Whether a category is worth a retry: {@see self::isRetryable()}. A failure
 * that the next attempt cannot change ({@see self::UNRECOVERABLE}) ends the
 * event without burning the retries of the transport.
 */
final class ProcessStartFailure
{
    public const string ROUTE_MISSING = 'route_missing';
    public const string ENDPOINT_NOT_PROCESS = 'endpoint_not_process';
    public const string START_FAILED = 'start_failed';

    /**
     * The categories a retry cannot change: the connection or its secret
     * (until an admin fixes them), the missing engine implementation, a
     * definition that is not deployed, a request the engine refuses, and the
     * route or mode of the endpoint. Retried are `engine_unreachable`,
     * `engine_error` (a rejected login included) and `start_failed`.
     */
    public const array UNRECOVERABLE = [
        ProcessEngineFailure::ConnectionMissing->value,
        ProcessEngineFailure::ConnectionWrongType->value,
        ProcessEngineFailure::ConnectionInactive->value,
        ProcessEngineFailure::ConnectionInvalid->value,
        ProcessEngineFailure::SecretUnreadable->value,
        ProcessEngineFailure::EnginePortMissing->value,
        ProcessEngineFailure::DefinitionNotDeployed->value,
        ProcessEngineFailure::EngineRejected->value,
        self::ROUTE_MISSING,
        self::ENDPOINT_NOT_PROCESS,
    ];

    private function __construct()
    {
    }

    public static function isRetryable(string $category): bool
    {
        return !\in_array($category, self::UNRECOVERABLE, true);
    }
}
