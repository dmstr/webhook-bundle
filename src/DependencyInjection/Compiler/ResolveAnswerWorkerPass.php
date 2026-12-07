<?php

// file generated with AI assistance: Claude Code - 2026-12-07 14:20:00 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\DependencyInjection\Compiler;

use Dmstr\Webhook\Answer\Agent\AnswerAgentInterface;
use Dmstr\Webhook\Answer\Agent\Neuron\NeuronAnswerAgent;
use Dmstr\Webhook\Answer\AnswerEventsInterface;
use Dmstr\Webhook\Answer\AnswerHandler;
use Dmstr\Webhook\Answer\AnswerJobSteps;
use Dmstr\Webhook\Answer\AnswerSanitizer;
use Dmstr\Webhook\Answer\DoctrineAnswerEvents;
use Dmstr\Webhook\Answer\ErrorAnswerHandler;
use Dmstr\Webhook\Answer\Reply\Gitlab\GitlabAnswerReplyPort;
use Dmstr\Webhook\Reply\Gitlab\GitlabReplyClient;
use Dmstr\Webhook\WebhookBundle;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * Decides at compile time which parts of the answer worker stay in the
 * container; {@see WebhookBundle::loadExtension()} registers them all
 * where their package and adapter allow it, because only now is it known
 * what the host application and the other bundles provided:
 *
 *  1. A reply port whose reply client is gone ({@see self::REPLY_PORT_CLIENTS};
 *     e.g. removed by {@see RemoveReplyClientsWithoutTransportPass} without
 *     a reply transport) is removed.
 *  2. The Neuron agent ({@see NeuronAnswerAgent}, registered only with
 *     dmstr/neuron-ai-bundle installed and its bundle registered) is removed
 *     unless both services of that bundle it takes exist
 *     ({@see self::NEURON_SERVICES}); the alias {@see AnswerAgentInterface}
 *     to it goes with it. A host's own definition or alias of
 *     {@see AnswerAgentInterface} is never touched.
 *  3. The handlers {@see AnswerHandler} and {@see ErrorAnswerHandler} and
 *     their collaborators ({@see self::WORKER_SERVICES}, with the alias
 *     {@see AnswerEventsInterface}) stay only when an {@see AnswerAgentInterface}
 *     service exists and at least one service is tagged
 *     {@see WebhookBundle::ANSWER_REPLY_PORT_TAG}; otherwise no handler is
 *     tagged for the external worker runner and the process instances wait
 *     at the answer task.
 *
 * Runs after {@see RemoveReplyClientsWithoutTransportPass} and the
 * autoconfiguration (which adds the reply port tag), before the tagged
 * iterators are resolved.
 */
final class ResolveAnswerWorkerPass implements CompilerPassInterface
{
    /**
     * The services of dmstr/neuron-ai-bundle (0.3) the Neuron agent takes,
     * by service id (their class names); strings, because the package is
     * only suggested.
     */
    public const string NEURON_AGENT_RESOLVER = 'Dmstr\\NeuronAiBundle\\Agent\\AgentReferenceResolver';
    public const string NEURON_AGENT_RUNNER = 'Dmstr\\NeuronAiBundle\\Chat\\AgentRunner';
    public const array NEURON_SERVICES = [self::NEURON_AGENT_RESOLVER, self::NEURON_AGENT_RUNNER];

    /** Reply port => the reply client it posts through. */
    public const array REPLY_PORT_CLIENTS = [GitlabAnswerReplyPort::class => GitlabReplyClient::class];

    /** The handlers and their collaborators, present together or not at all. */
    public const array WORKER_SERVICES = [
        AnswerHandler::class,
        ErrorAnswerHandler::class,
        AnswerJobSteps::class,
        DoctrineAnswerEvents::class,
        AnswerSanitizer::class,
    ];

    public function process(ContainerBuilder $container): void
    {
        foreach (self::REPLY_PORT_CLIENTS as $port => $client) {
            if (self::resolves($container, $port) && !self::resolves($container, $client)) {
                self::remove($container, [$port]);
            }
        }

        if (self::resolves($container, NeuronAnswerAgent::class)) {
            foreach (self::NEURON_SERVICES as $id) {
                if (!self::resolves($container, $id)) {
                    self::remove($container, [NeuronAnswerAgent::class]);
                    break;
                }
            }
        }

        if (!self::resolves($container, AnswerAgentInterface::class) || !self::hasReplyPort($container)) {
            self::remove($container, self::WORKER_SERVICES);
        }
    }

    private static function hasReplyPort(ContainerBuilder $container): bool
    {
        foreach (array_keys($container->findTaggedServiceIds(WebhookBundle::ANSWER_REPLY_PORT_TAG)) as $id) {
            if (!$container->getDefinition($id)->isAbstract()) {
                return true;
            }
        }

        return false;
    }

    /**
     * Removes the definitions and every alias that leads to one of them,
     * also through other aliases.
     *
     * @param list<string> $ids
     */
    private static function remove(ContainerBuilder $container, array $ids): void
    {
        $removed = [];
        foreach ($ids as $id) {
            if ($container->hasDefinition($id)) {
                $container->removeDefinition($id);
                $removed[$id] = true;
            }
        }

        do {
            $changed = false;
            foreach ($container->getAliases() as $aliasId => $alias) {
                if (isset($removed[(string) $alias])) {
                    $container->removeAlias($aliasId);
                    $removed[$aliasId] = true;
                    $changed = true;
                }
            }
        } while ($changed);
    }

    /**
     * Whether $id is a service: a concrete definition, or an alias (chain)
     * that ends at one. Not the abstract marker Symfony keeps for a class
     * excluded from resource discovery (e.g. everything under `src/Answer/`
     * and `src/Reply/` that is not registered).
     */
    private static function resolves(ContainerBuilder $container, string $id): bool
    {
        $seen = [];
        while ($container->hasAlias($id) && !isset($seen[$id])) {
            $seen[$id] = true;
            $id = (string) $container->getAlias($id);
        }

        return $container->hasDefinition($id) && !$container->getDefinition($id)->isAbstract();
    }
}
