<?php

// file generated with AI assistance: Claude Code - 2026-11-27 22:08:51 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\Controller;

use Dmstr\Webhook\Intake\DeliveryHandOff;
use Dmstr\Webhook\Intake\WebhookIntake;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Attribute\AsController;

/**
 * `POST /webhook/{slug}/{secret}` (route `dmstr_webhook_intake`, `secret`
 * optional; config/routes.yaml of the bundle). Used instead of the
 * controller of symfony/webhook, whose routing would reveal the configured
 * types and dispatch to a consumer in the request.
 *
 * The response is the {@see \Dmstr\Webhook\Intake\IntakeOutcome} of
 * {@see WebhookIntake::receive()}; the stored deliveries are handed off on
 * `kernel.terminate` ({@see DeliveryHandOff}), after the response.
 */
#[AsController]
final readonly class WebhookIntakeController
{
    public const string ROUTE = 'dmstr_webhook_intake';

    public function __construct(private WebhookIntake $intake)
    {
    }

    public function __invoke(Request $request, string $slug, #[\SensitiveParameter] ?string $secret = null): JsonResponse
    {
        $outcome = $this->intake->receive($request, $slug, $secret);
        if ([] !== $outcome->accepted) {
            $request->attributes->set(DeliveryHandOff::REQUEST_ATTRIBUTE, $outcome->accepted);
        }

        return $outcome->toResponse();
    }
}
