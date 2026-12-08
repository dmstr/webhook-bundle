<?php

// file generated with AI assistance: Claude Code - 2026-12-08 10:00:35 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\Classifier;

use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Messenger handler of {@see ClassifyEvent}: runs
 * {@see EventClassifier::classify()} for the event of the message, in the
 * worker that consumes the transport {@see \Dmstr\Webhook\WebhookBundle::TRANSPORT},
 * never in the request.
 *
 * Nothing to do, a lost claim and every decision end the message
 * successfully. A failure is the classifier's
 * {@see ClassificationFailedException} (category only), which Messenger
 * retries with the transport's retry strategy; after the last attempt
 * {@see ClassificationFailureListener} ends the event as `ignored`
 * (`classifier_failed`). Registered only where a classifier agent exists
 * ({@see \Dmstr\Webhook\DependencyInjection\Compiler\ResolveClassifierPass}).
 */
#[AsMessageHandler]
final readonly class ClassifyEventHandler
{
    public function __construct(private EventClassifier $classifier)
    {
    }

    public function __invoke(ClassifyEvent $message): void
    {
        $this->classifier->classify($message->eventId);
    }
}
