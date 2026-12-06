<?php

// file generated with AI assistance: Claude Code - 2026-12-05 23:08:54 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\Process\Flowable;

use Dmstr\ApiConfiguration\Entity\ApiConfiguration;
use Dmstr\ApiConfiguration\Security\SecretEncryptionException;
use Dmstr\Flowable\Client\FlowableClientInterface;
use Dmstr\Flowable\Client\FlowableClientLocator;
use Dmstr\Flowable\Exception\FlowableApiException;
use Dmstr\Webhook\Process\ProcessDeployment;
use Dmstr\Webhook\Process\ProcessEngineCall;
use Dmstr\Webhook\Process\ProcessEngineException;
use Dmstr\Webhook\Process\ProcessEngineFailure;
use Dmstr\Webhook\Process\ProcessEngineGuard;
use Dmstr\Webhook\Process\ProcessEngineInterface;
use Dmstr\Webhook\Process\ProcessInstance;
use Symfony\Component\DependencyInjection\Attribute\AutowireCallable;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

/**
 * The {@see ProcessEngineInterface} over the Flowable REST client of
 * dmstr/flowable-bundle; registered by {@see \Dmstr\Webhook\WebhookBundle}
 * only when FlowableBundle is registered in the kernel.
 *
 * Connection: an {@see ApiConfiguration} of the type `flowable`. Before the
 * client is resolved, the connection is checked here (present, type,
 * active; {@see ProcessEngineGuard::connection()}), because the locator
 * answers all three cases with the same 400. The client is then resolved
 * through {@see FlowableClientLocator::resolve()} with the full UUID of the
 * connection.
 *
 * Failures, each a {@see ProcessEngineException} without the original
 * exception and without logging (see there):
 *  - locator: {@see SecretEncryptionException} → `secret_unreadable`; a 400
 *    (connection without `base_url` or `auth_type`, or not selectable) →
 *    `connection_invalid`;
 *  - engine ({@see FlowableApiException} by its status): 404 →
 *    `definition_not_deployed` for a start (the engine knows no definition of
 *    the key), `engine_error` for the other calls; 422 (the engine answered
 *    400) → `engine_rejected`, except for a start when the engine lists no
 *    definition of the key (Flowable answers the start of an undeployed key
 *    with 400, not 404): `definition_not_deployed`; 504 →
 *    `engine_unreachable`; 502 (any other
 *    engine status, 401 and 403 included: flowable-bundle tells them apart
 *    only by message text, which is not parsed here) and anything else →
 *    `engine_error`;
 *  - an answer of an unexpected shape (e.g. a start without instance id) and
 *    any other exception of the client → `engine_error`.
 */
final class FlowableProcessEngine implements ProcessEngineInterface
{
    /** The `type` of the connection. */
    public const string CONNECTION_TYPE = 'flowable';

    /** Page size of the instance and variable lookups; one business key has few instances. */
    private const int PAGE_SIZE = 100;

    private const int INT32_MIN = -2147483648;
    private const int INT32_MAX = 2147483647;

    /**
     * @param \Closure(string): FlowableClientInterface $resolveClient the client of a connection UUID; in the container {@see FlowableClientLocator::resolve()}
     */
    public function __construct(
        #[AutowireCallable(service: FlowableClientLocator::class, method: 'resolve')]
        private readonly \Closure $resolveClient,
    ) {
    }

    public function deploy(?ApiConfiguration $connection, string $resourceName, string $content, string $processDefinitionKey): ProcessDeployment
    {
        $call = ProcessEngineCall::Deploy;
        $client = $this->client($connection, $call);

        return $this->call($call, static function () use ($client, $resourceName, $content, $processDefinitionKey, $call): ProcessDeployment {
            $latest = self::latestDefinition($client, $processDefinitionKey);
            if (null !== $latest && $content === $client->getDeploymentResource($latest['deploymentId'], $resourceName)) {
                return new ProcessDeployment(false, $latest['deploymentId'], $latest['id'], $latest['version']);
            }

            $deployment = $client->createDeployment($resourceName, $content, ['deployment-name' => $resourceName]);
            $deploymentId = self::nonEmptyString($deployment['id'] ?? null) ?? throw ProcessEngineException::of(ProcessEngineFailure::EngineError, $call);

            $definition = self::definition($client->listProcessDefinitions([
                'deploymentId' => $deploymentId,
                'key' => $processDefinitionKey,
            ])['data'][0] ?? null);

            return new ProcessDeployment(true, $deploymentId, $definition['id'] ?? null, $definition['version'] ?? null);
        });
    }

    public function start(?ApiConfiguration $connection, string $processDefinitionKey, string $businessKey, array $variables): string
    {
        ProcessEngineGuard::variables($variables);
        $call = ProcessEngineCall::Start;
        $client = $this->client($connection, $call);

        return $this->call($call, static function () use ($client, $processDefinitionKey, $businessKey, $variables, $call): string {
            try {
                $instance = $client->startProcessInstance([
                    'processDefinitionKey' => $processDefinitionKey,
                    'businessKey' => $businessKey,
                    'variables' => self::flowableVariables($variables),
                ]);
            } catch (FlowableApiException $e) {
                if (422 !== $e->getStatusCode()) {
                    throw $e;
                }
                throw ProcessEngineException::of(self::rejectedStart($client, $processDefinitionKey), $call);
            }

            return self::nonEmptyString($instance['id'] ?? null) ?? throw ProcessEngineException::of(ProcessEngineFailure::EngineError, $call);
        });
    }

    /**
     * Why the engine rejected a start (it answered 400, which arrives as
     * 422). Flowable answers the start of a key without deployed definition
     * with 400, not 404, so the definitions of the key are listed; the
     * message text is never parsed. No definition of the key →
     * `definition_not_deployed`; a definition, an answer of another shape or
     * a failure of the lookup → `engine_rejected`.
     */
    private static function rejectedStart(FlowableClientInterface $client, string $processDefinitionKey): ProcessEngineFailure
    {
        try {
            $envelope = $client->listProcessDefinitions([
                'key' => $processDefinitionKey,
                'latest' => 'true',
                'size' => 1,
            ]);
        } catch (\Throwable) {
            return ProcessEngineFailure::EngineRejected;
        }
        if (!\is_array($envelope['data'] ?? null)) {
            return ProcessEngineFailure::EngineRejected;
        }

        return null === self::definition($envelope['data'][0] ?? null) ? ProcessEngineFailure::DefinitionNotDeployed : ProcessEngineFailure::EngineRejected;
    }

    public function findInstances(?ApiConfiguration $connection, string $processDefinitionKey, string $businessKey): array
    {
        $call = ProcessEngineCall::FindInstances;
        $client = $this->client($connection, $call);

        return $this->call($call, static fn (): array => self::instancesWithVariables($client, $processDefinitionKey, $businessKey));
    }

    /**
     * The instances of a business key with their variables, on the path that
     * works whether or not the engine honours `includeProcessVariables` on
     * its list queries (not yet proven for Flowable 8 through this client):
     *
     *  1. the runtime instances (running) and the historic instances (running
     *     and finished) of the key and business key, both asked with
     *     `includeProcessVariables`, merged by instance id, so an instance is
     *     found even while its history is not written yet;
     *  2. the variables of each instance: inline from the runtime row, else
     *     inline from the historic row, else (both empty, i.e. the flag was
     *     ignored) from the historic variable instances of the instance.
     *
     * Rows with another business key are dropped, in case the engine ignores
     * the filter. Once the engine is proven to return inline variables, the
     * third lookup can go.
     *
     * @return list<ProcessInstance>
     */
    private static function instancesWithVariables(FlowableClientInterface $client, string $processDefinitionKey, string $businessKey): array
    {
        $query = [
            'processDefinitionKey' => $processDefinitionKey,
            'businessKey' => $businessKey,
            'includeProcessVariables' => 'true',
            'size' => self::PAGE_SIZE,
        ];

        /** @var array<string, array{finished: bool, variables: array<string, mixed>}> $found */
        $found = [];
        foreach (self::rows($client->listProcessInstances($query), $businessKey) as $id => $row) {
            $found[$id] = ['finished' => true === ($row['ended'] ?? false), 'variables' => self::inlineVariables($row)];
        }
        foreach (self::rows($client->listHistoricProcessInstances($query), $businessKey) as $id => $row) {
            $finished = null !== ($row['endTime'] ?? null);
            $variables = ($found[$id]['variables'] ?? []) ?: self::inlineVariables($row);
            $found[$id] = ['finished' => $finished, 'variables' => $variables];
        }

        $instances = [];
        foreach ($found as $id => $instance) {
            $variables = $instance['variables'] ?: self::historicVariables($client, $id);
            $instances[] = new ProcessInstance($id, $businessKey, $instance['finished'], $variables);
        }

        return $instances;
    }

    /**
     * The rows of a list envelope with an id and the business key, by id.
     *
     * @param array<string, mixed> $envelope
     *
     * @return array<string, array<mixed>>
     */
    private static function rows(array $envelope, string $businessKey): array
    {
        $rows = [];
        foreach (\is_array($envelope['data'] ?? null) ? $envelope['data'] : [] as $row) {
            if (!\is_array($row)) {
                continue;
            }
            $id = self::nonEmptyString($row['id'] ?? null);
            if (null === $id || $businessKey !== ($row['businessKey'] ?? null)) {
                continue;
            }
            $rows[$id] = $row;
        }

        return $rows;
    }

    /**
     * The inline variables of an instance row (`variables`: a list of
     * `{name, type, value, scope}`), name => value.
     *
     * @param array<mixed> $row
     *
     * @return array<string, mixed>
     */
    private static function inlineVariables(array $row): array
    {
        return self::variableMap(\is_array($row['variables'] ?? null) ? $row['variables'] : []);
    }

    /**
     * The process variables of an instance from the history (task-local ones
     * excluded), name => value.
     *
     * @return array<string, mixed>
     */
    private static function historicVariables(FlowableClientInterface $client, string $instanceId): array
    {
        $envelope = $client->listHistoricVariables([
            'processInstanceId' => $instanceId,
            'excludeTaskVariables' => 'true',
            'size' => self::PAGE_SIZE,
        ]);

        $entries = [];
        foreach (\is_array($envelope['data'] ?? null) ? $envelope['data'] : [] as $entry) {
            // A historic variable instance carries the variable in `variable`.
            if (\is_array($entry)) {
                $entries[] = \is_array($entry['variable'] ?? null) ? $entry['variable'] : $entry;
            }
        }

        return self::variableMap($entries);
    }

    /**
     * @param array<mixed> $entries entries of `{name, value, ...}`
     *
     * @return array<string, mixed>
     */
    private static function variableMap(array $entries): array
    {
        $variables = [];
        foreach ($entries as $entry) {
            $name = \is_array($entry) ? self::nonEmptyString($entry['name'] ?? null) : null;
            if (null !== $name) {
                $variables[$name] = $entry['value'] ?? null;
            }
        }

        return $variables;
    }

    /**
     * The latest definition of a key, null when there is none.
     *
     * @return array{id: string, deploymentId: string, version: ?int}|null
     */
    private static function latestDefinition(FlowableClientInterface $client, string $processDefinitionKey): ?array
    {
        $definition = self::definition($client->listProcessDefinitions([
            'key' => $processDefinitionKey,
            'latest' => 'true',
            'size' => 1,
        ])['data'][0] ?? null);

        return null === $definition || null === $definition['deploymentId'] ? null : $definition;
    }

    /**
     * @return array{id: string, deploymentId: ?string, version: ?int}|null
     */
    private static function definition(mixed $row): ?array
    {
        $id = \is_array($row) ? self::nonEmptyString($row['id'] ?? null) : null;
        if (null === $id) {
            return null;
        }

        return [
            'id' => $id,
            'deploymentId' => self::nonEmptyString($row['deploymentId'] ?? null),
            'version' => \is_int($row['version'] ?? null) ? $row['version'] : null,
        ];
    }

    /**
     * The variables in the request format of the engine, the type from the
     * PHP type (an int outside 32 bits is a `long`).
     *
     * @param array<string, string|int|float|bool> $variables
     *
     * @return list<array{name: string, type: string, value: string|int|float|bool}>
     */
    private static function flowableVariables(array $variables): array
    {
        $flowable = [];
        foreach ($variables as $name => $value) {
            $flowable[] = [
                'name' => $name,
                'type' => match (true) {
                    \is_bool($value) => 'boolean',
                    \is_int($value) => $value >= self::INT32_MIN && $value <= self::INT32_MAX ? 'integer' : 'long',
                    \is_float($value) => 'double',
                    default => 'string',
                },
                'value' => $value,
            ];
        }

        return $flowable;
    }

    /**
     * The client of a checked connection.
     *
     * @throws ProcessEngineException
     */
    private function client(?ApiConfiguration $connection, ProcessEngineCall $call): FlowableClientInterface
    {
        $connection = ProcessEngineGuard::connection($connection, self::CONNECTION_TYPE, $call);

        try {
            return ($this->resolveClient)($connection->getId()->toRfc4122());
        } catch (SecretEncryptionException) {
            throw ProcessEngineException::of(ProcessEngineFailure::SecretUnreadable, $call);
        } catch (HttpExceptionInterface) {
            throw ProcessEngineException::of(ProcessEngineFailure::ConnectionInvalid, $call);
        }
    }

    /**
     * Runs the requests of one call and turns every failure into a
     * {@see ProcessEngineException}.
     *
     * @template T
     *
     * @param \Closure(): T $requests
     *
     * @return T
     */
    private function call(ProcessEngineCall $call, \Closure $requests): mixed
    {
        try {
            return $requests();
        } catch (ProcessEngineException $e) {
            throw $e;
        } catch (FlowableApiException $e) {
            throw ProcessEngineException::of(self::engineFailure($call, $e->getStatusCode()), $call);
        } catch (SecretEncryptionException) {
            throw ProcessEngineException::of(ProcessEngineFailure::SecretUnreadable, $call);
        } catch (\Exception) {
            throw ProcessEngineException::of(ProcessEngineFailure::EngineError, $call);
        }
    }

    /** The category of a status of {@see FlowableApiException}. */
    private static function engineFailure(ProcessEngineCall $call, int $status): ProcessEngineFailure
    {
        return match (true) {
            404 === $status && ProcessEngineCall::Start === $call => ProcessEngineFailure::DefinitionNotDeployed,
            422 === $status => ProcessEngineFailure::EngineRejected,
            504 === $status => ProcessEngineFailure::EngineUnreachable,
            default => ProcessEngineFailure::EngineError,
        };
    }

    private static function nonEmptyString(mixed $value): ?string
    {
        return \is_string($value) && '' !== $value ? $value : null;
    }
}
