<?php

// file generated with AI assistance: Claude Code - 2026-12-08 10:00:35 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\DependencyInjection\Compiler;

use Dmstr\Webhook\Classifier\Agent\ClassifierAgentInterface;
use Dmstr\Webhook\Classifier\Agent\Neuron\NeuronClassifierAgent;
use Dmstr\Webhook\Classifier\ClassificationCatchUp;
use Dmstr\Webhook\Classifier\ClassificationFailureListener;
use Dmstr\Webhook\Classifier\ClassifierMessageBuilder;
use Dmstr\Webhook\Classifier\ClassifyEventHandler;
use Dmstr\Webhook\Classifier\EventClassifier;
use Dmstr\Webhook\Intake\WebhookIntake;
use Dmstr\Webhook\WebhookBundle;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * Decides at compile time whether the classifier worker stays in the
 * container; {@see WebhookBundle::loadExtension()} registers it always,
 * because only now is it known whether the host application (or another
 * bundle) provides a {@see ClassifierAgentInterface} service.
 *
 * First the Neuron classifier agent ({@see NeuronClassifierAgent},
 * registered only with dmstr/neuron-ai-bundle installed and its bundle
 * registered) is removed unless both services of that bundle it takes exist
 * ({@see ResolveAnswerWorkerPass::NEURON_SERVICES}); the alias
 * {@see ClassifierAgentInterface} to it goes with it, so the decision below
 * sees no classifier.
 *
 * The one decision: a service {@see ClassifierAgentInterface} exists (a
 * concrete definition, or an alias chain that ends at one) →
 *  - the worker services ({@see self::WORKER_SERVICES}: the message
 *    handler, the classifier, the message builder, the failure listener)
 *    stay;
 *  - {@see WebhookIntake} gets `$classifierAvailable: true`, so an event no
 *    rule matches on an endpoint with a classifier agent becomes
 *    `classifying`;
 *  - {@see ClassificationCatchUp} gets `$classifierAvailable: true`, so the
 *    catch-up dispatches `classifying` events again.
 * Otherwise the worker services are removed and both flags stay false: the
 * intake ignores such an event with `no_route` (as before 0.7.0), and the
 * catch-up only expires old `classifying` events. A host's own definition
 * or alias of {@see ClassifierAgentInterface} is never touched.
 *
 * Runs after the autoconfiguration (priority 100, which tags the handler
 * and the listener), before Messenger's and the event dispatcher's passes
 * collect the handler and the listener (FrameworkBundle, priority 0 and
 * later).
 */
final class ResolveClassifierPass implements CompilerPassInterface
{
    /** The worker services, present together or not at all. */
    public const array WORKER_SERVICES = [
        ClassifyEventHandler::class,
        EventClassifier::class,
        ClassifierMessageBuilder::class,
        ClassificationFailureListener::class,
    ];

    /** The argument of the classifier availability, on {@see WebhookIntake} and {@see ClassificationCatchUp}. */
    public const string AVAILABLE_ARGUMENT = '$classifierAvailable';

    public function process(ContainerBuilder $container): void
    {
        ServiceResolution::removeUnlessDependenciesResolve($container, NeuronClassifierAgent::class, ResolveAnswerWorkerPass::NEURON_SERVICES);

        $available = ServiceResolution::resolves($container, ClassifierAgentInterface::class);

        if (!$available) {
            ServiceResolution::remove($container, self::WORKER_SERVICES);
        }

        foreach ([WebhookIntake::class, ClassificationCatchUp::class] as $id) {
            if ($container->hasDefinition($id) && !$container->getDefinition($id)->isAbstract()) {
                $container->getDefinition($id)->setArgument(self::AVAILABLE_ARGUMENT, $available);
            }
        }
    }
}

// - revised 2026-12-08 (Neuron classifier agent removed without the services of neuron-ai-bundle, shared ServiceResolution helper)
