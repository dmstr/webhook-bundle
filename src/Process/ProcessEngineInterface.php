<?php

// file generated with AI assistance: Claude Code - 2026-12-05 23:08:54 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\Process;

use Dmstr\ApiConfiguration\Entity\ApiConfiguration;

/**
 * The bundle's port to the process engine: the three calls the process start
 * of routed events needs, and nothing else. Every other part of the bundle
 * talks to the engine only through this interface.
 *
 * The engine is addressed by a connection, an {@see ApiConfiguration} (for
 * Flowable of the type `flowable`, e.g. the Flowable connection of a webhook
 * endpoint); null stands for "no connection". Implementations check the
 * connection (present, of their type, active) before they ask the engine.
 *
 * Implementations registered by {@see \Dmstr\Webhook\WebhookBundle}:
 * {@see Flowable\FlowableProcessEngine} when FlowableBundle is registered in
 * the kernel, {@see MissingProcessEngine} otherwise. Autowire the interface.
 *
 * Every failure is a {@see ProcessEngineException} with a reason category,
 * without engine text, secret or payload; a variable that is not a scalar is
 * a programming error ({@see \InvalidArgumentException}).
 */
interface ProcessEngineInterface
{
    /**
     * Deploys one BPMN resource, unless the latest deployed definition of
     * $processDefinitionKey was deployed with the same resource name and the
     * same content: then nothing is deployed, so deploying unchanged content
     * twice creates no new definition version, while changed content does.
     *
     * @param string $resourceName the file name of the resource, with its extension (e.g. `answer.bpmn20.xml`); also the deployment name
     * @param string $content the BPMN XML
     * @param string $processDefinitionKey the id of the process in the XML
     *
     * @throws ProcessEngineException
     */
    public function deploy(?ApiConfiguration $connection, string $resourceName, string $content, string $processDefinitionKey): ProcessDeployment;

    /**
     * Starts one instance of the latest definition of $processDefinitionKey
     * and returns its id.
     *
     * @param array<string, string|int|float|bool> $variables process variables, scalar values only
     *
     * @throws ProcessEngineException
     * @throws \InvalidArgumentException a variable value is not a scalar
     */
    public function start(?ApiConfiguration $connection, string $processDefinitionKey, string $businessKey, array $variables): string;

    /**
     * The instances of $processDefinitionKey with exactly this business key,
     * running and finished ones, each with its process variables, so a caller
     * can pick the one whose variable matches (two instances may share a
     * business key and differ in a variable).
     *
     * @return list<ProcessInstance>
     *
     * @throws ProcessEngineException
     */
    public function findInstances(?ApiConfiguration $connection, string $processDefinitionKey, string $businessKey): array;
}
