<?php

// file generated with AI assistance: Claude Code - 2026-12-05 23:08:54 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\Tests\Support;

use Dmstr\ApiConfiguration\Entity\ApiConfiguration;
use Dmstr\Webhook\Process\Flowable\FlowableProcessEngine;
use Dmstr\Webhook\Process\ProcessDeployment;
use Dmstr\Webhook\Process\ProcessEngineCall;
use Dmstr\Webhook\Process\ProcessEngineException;
use Dmstr\Webhook\Process\ProcessEngineFailure;
use Dmstr\Webhook\Process\ProcessEngineGuard;
use Dmstr\Webhook\Process\ProcessEngineInterface;
use Dmstr\Webhook\Process\ProcessInstance;

/**
 * Test-only process engine in memory, for every test of the process start.
 *
 * - Counts every call, failing ones included, at its entry
 *   ({@see self::calls()}), so a test can prove that no engine call happens
 *   (e.g. during the HTTP intake).
 * - Checks the connection as the Flowable implementation does (present, type
 *   `flowable`, active; {@see ProcessEngineGuard::connection()}) unless built
 *   with `checkConnection: false`, and the variables of a start.
 * - Deploys per definition key: the same resource name and content as the
 *   latest deployment of the key is `unchanged` (same version), anything else
 *   a new version ({@see self::$deployments}).
 * - Starts instances with deterministic ids ({@see self::INSTANCE_ID_PREFIX}
 *   and a counter: `fake-instance-1`, `fake-instance-2`, …), recorded in
 *   {@see self::$starts}, and finds them per connection, definition key and
 *   business key, running and finished ({@see self::finish()}).
 * - {@see self::failOn()} makes a call fail with a reason category, for every
 *   following call or for the next n calls; the call is counted and nothing
 *   else happens.
 * - {@see self::crashAfterNextStart()} makes the next start throw after the
 *   instance was created: the instance exists and is found by business key
 *   and variables, as after a crash between the engine's start and the write
 *   of the instance id.
 *
 * The state belongs to the instance; the test kernel's variant
 * `TestKernel::ENV_FAKE_ENGINE` registers one public, shared instance.
 */
final class FakeProcessEngine implements ProcessEngineInterface
{
    public const string INSTANCE_ID_PREFIX = 'fake-instance-';
    public const string DEPLOYMENT_ID_PREFIX = 'fake-deployment-';

    /**
     * Every deployment that was created, in order.
     *
     * @var list<array{connection: string, resourceName: string, content: string, key: string, deploymentId: string, definitionId: string, version: int}>
     */
    public array $deployments = [];

    /**
     * Every start that created an instance, in order (a crashed start
     * included).
     *
     * @var list<array{connection: string, key: string, businessKey: string, variables: array<string, string|int|float|bool>, instanceId: string}>
     */
    public array $starts = [];

    /** @var array<string, int> number of calls by {@see ProcessEngineCall} value */
    private array $calls = [];

    /** @var array<string, array{failure: ProcessEngineFailure, times: ?int}> by {@see ProcessEngineCall} value */
    private array $failures = [];

    private ?\Throwable $crashAfterNextStart = null;

    /** @var array<string, array{connection: string, key: string, instance: ProcessInstance}> by instance id */
    private array $instances = [];

    private int $instanceCounter = 0;

    public function __construct(private readonly bool $checkConnection = true)
    {
    }

    /** Forgets everything: calls, failures, deployments, starts and instances. */
    public function reset(): void
    {
        $this->deployments = [];
        $this->starts = [];
        $this->calls = [];
        $this->failures = [];
        $this->crashAfterNextStart = null;
        $this->instances = [];
        $this->instanceCounter = 0;
    }

    /** The number of calls of one kind, or of all kinds when $call is null. */
    public function calls(?ProcessEngineCall $call = null): int
    {
        return null === $call ? array_sum($this->calls) : $this->calls[$call->value] ?? 0;
    }

    /**
     * Makes $call fail with $failure: every following call, or only the next
     * $times calls.
     */
    public function failOn(ProcessEngineCall $call, ProcessEngineFailure $failure, ?int $times = null): self
    {
        $this->failures[$call->value] = ['failure' => $failure, 'times' => $times];

        return $this;
    }

    /**
     * Makes the next start throw after it created its instance; by default a
     * {@see ProcessEngineException} with the reason `engine_unreachable` (no
     * answer after the engine started the instance).
     */
    public function crashAfterNextStart(?\Throwable $throwable = null): self
    {
        $this->crashAfterNextStart = $throwable ?? ProcessEngineException::of(ProcessEngineFailure::EngineUnreachable, ProcessEngineCall::Start);

        return $this;
    }

    /** Marks a started instance as finished. */
    public function finish(string $instanceId): void
    {
        $entry = $this->instances[$instanceId] ?? throw new \LogicException(\sprintf('No instance "%s".', $instanceId));
        $instance = $entry['instance'];
        $this->instances[$instanceId]['instance'] = new ProcessInstance($instance->id, $instance->businessKey, true, $instance->variables);
    }

    /**
     * Every instance, running and finished, in the order of their start.
     *
     * @return list<ProcessInstance>
     */
    public function instances(): array
    {
        return array_values(array_map(static fn (array $entry): ProcessInstance => $entry['instance'], $this->instances));
    }

    public function deploy(?ApiConfiguration $connection, string $resourceName, string $content, string $processDefinitionKey): ProcessDeployment
    {
        $connectionKey = $this->enter(ProcessEngineCall::Deploy, $connection);

        $latest = null;
        foreach ($this->deployments as $deployment) {
            if ($deployment['connection'] === $connectionKey && $deployment['key'] === $processDefinitionKey) {
                $latest = $deployment;
            }
        }
        if (null !== $latest && $latest['resourceName'] === $resourceName && $latest['content'] === $content) {
            return new ProcessDeployment(false, $latest['deploymentId'], $latest['definitionId'], $latest['version']);
        }

        $version = (null === $latest ? 0 : $latest['version']) + 1;
        $deploymentId = self::DEPLOYMENT_ID_PREFIX.(\count($this->deployments) + 1);
        $definitionId = \sprintf('%s:%d:%s', $processDefinitionKey, $version, $deploymentId);
        $this->deployments[] = [
            'connection' => $connectionKey,
            'resourceName' => $resourceName,
            'content' => $content,
            'key' => $processDefinitionKey,
            'deploymentId' => $deploymentId,
            'definitionId' => $definitionId,
            'version' => $version,
        ];

        return new ProcessDeployment(true, $deploymentId, $definitionId, $version);
    }

    public function start(?ApiConfiguration $connection, string $processDefinitionKey, string $businessKey, array $variables): string
    {
        ProcessEngineGuard::variables($variables);
        $connectionKey = $this->enter(ProcessEngineCall::Start, $connection);

        $instanceId = self::INSTANCE_ID_PREFIX.++$this->instanceCounter;
        $this->instances[$instanceId] = [
            'connection' => $connectionKey,
            'key' => $processDefinitionKey,
            'instance' => new ProcessInstance($instanceId, $businessKey, false, $variables),
        ];
        $this->starts[] = [
            'connection' => $connectionKey,
            'key' => $processDefinitionKey,
            'businessKey' => $businessKey,
            'variables' => $variables,
            'instanceId' => $instanceId,
        ];

        if (null !== $this->crashAfterNextStart) {
            $crash = $this->crashAfterNextStart;
            $this->crashAfterNextStart = null;
            throw $crash;
        }

        return $instanceId;
    }

    public function findInstances(?ApiConfiguration $connection, string $processDefinitionKey, string $businessKey): array
    {
        $connectionKey = $this->enter(ProcessEngineCall::FindInstances, $connection);

        $found = [];
        foreach ($this->instances as $entry) {
            if ($entry['connection'] === $connectionKey && $entry['key'] === $processDefinitionKey && $entry['instance']->businessKey === $businessKey) {
                $found[] = $entry['instance'];
            }
        }

        return $found;
    }

    /**
     * Counts the call, applies a configured failure and checks the
     * connection; returns the key the fake keeps the connection's state
     * under (its UUID, '' without check and connection).
     */
    private function enter(ProcessEngineCall $call, ?ApiConfiguration $connection): string
    {
        $this->calls[$call->value] = ($this->calls[$call->value] ?? 0) + 1;

        $failure = $this->failures[$call->value] ?? null;
        if (null !== $failure) {
            if (null !== $failure['times']) {
                if ($failure['times'] <= 1) {
                    unset($this->failures[$call->value]);
                } else {
                    $this->failures[$call->value]['times'] = $failure['times'] - 1;
                }
            }
            throw ProcessEngineException::of($failure['failure'], $call);
        }

        if ($this->checkConnection) {
            $connection = ProcessEngineGuard::connection($connection, FlowableProcessEngine::CONNECTION_TYPE, $call);
        }

        return null === $connection ? '' : $connection->getId()->toRfc4122();
    }
}
