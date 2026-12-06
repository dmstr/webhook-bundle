<?php

// file generated with AI assistance: Claude Code - 2026-12-05 23:08:54 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\Process;

use Dmstr\ApiConfiguration\Entity\ApiConfiguration;

/**
 * The checks every {@see ProcessEngineInterface} implementation makes before
 * it asks the engine: the connection, and the process variables of a start.
 */
final class ProcessEngineGuard
{
    /**
     * The connection when it is present, of $type and active.
     *
     * @throws ProcessEngineException connection_missing, connection_wrong_type or connection_inactive
     */
    public static function connection(?ApiConfiguration $connection, string $type, ProcessEngineCall $call): ApiConfiguration
    {
        if (null === $connection) {
            throw ProcessEngineException::of(ProcessEngineFailure::ConnectionMissing, $call);
        }
        if ($type !== $connection->getType()) {
            throw ProcessEngineException::of(ProcessEngineFailure::ConnectionWrongType, $call);
        }
        if (!$connection->isActive()) {
            throw ProcessEngineException::of(ProcessEngineFailure::ConnectionInactive, $call);
        }

        return $connection;
    }

    /**
     * Fails unless every name is a non-empty string and every value a scalar
     * (string, int, float or bool). The message names the variable, never
     * its value.
     *
     * @param array<mixed> $variables
     *
     * @throws \InvalidArgumentException
     */
    public static function variables(array $variables): void
    {
        foreach ($variables as $name => $value) {
            if (!\is_string($name) || '' === $name) {
                throw new \InvalidArgumentException('Process variable names must be non-empty strings.');
            }
            if (!\is_scalar($value)) {
                throw new \InvalidArgumentException(\sprintf('Process variable "%s" must be a string, int, float or bool.', $name));
            }
        }
    }
}
