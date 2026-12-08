<?php

// file generated with AI assistance: Claude Code - 2026-12-08 09:32:22 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\State;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use Dmstr\Webhook\Dto\WebhookEventPruneInput;
use Dmstr\Webhook\Retention\WebhookEventPruneResult;
use Dmstr\Webhook\Retention\WebhookEventPruner;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;

/**
 * `POST /api/admin/webhook_events/prune` (operation `webhook_event_prune`):
 * runs {@see WebhookEventPruner::prune()} synchronously in the request with
 * the validated input ({@see WebhookEventPruneInput}: `days`, default the
 * configured retention; `dryRun`) and returns its result (`days`, `before`,
 * `deleted`, `dryRun`).
 *
 * @implements ProcessorInterface<WebhookEventPruneInput, WebhookEventPruneResult>
 */
final readonly class WebhookEventPruneProcessor implements ProcessorInterface
{
    public function __construct(private WebhookEventPruner $pruner)
    {
    }

    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): WebhookEventPruneResult
    {
        if (!$data instanceof WebhookEventPruneInput) {
            throw new BadRequestHttpException('The request body must be a prune input.');
        }

        return $this->pruner->prune($data->days, $data->dryRun);
    }
}
