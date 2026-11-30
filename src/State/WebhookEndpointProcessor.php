<?php

// file generated with AI assistance: Claude Code - 2026-11-27 21:41:27 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\State;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use Dmstr\Webhook\Entity\WebhookEndpoint;
use Dmstr\Webhook\Secret\WebhookEndpointSecrets;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Writes a webhook endpoint, with a new secret encrypted first: the secret
 * never reaches the database (or the audit log) in clear.
 *
 * @implements ProcessorInterface<WebhookEndpoint, WebhookEndpoint>
 */
final readonly class WebhookEndpointProcessor implements ProcessorInterface
{
    /**
     * @param ProcessorInterface<WebhookEndpoint, WebhookEndpoint> $persistProcessor
     */
    public function __construct(
        #[Autowire(service: 'api_platform.doctrine.orm.state.persist_processor')]
        private ProcessorInterface $persistProcessor,
        private WebhookEndpointSecrets $secrets,
    ) {
    }

    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): mixed
    {
        if ($data instanceof WebhookEndpoint) {
            $this->secrets->storeNewSecret($data);
        }

        return $this->persistProcessor->process($data, $operation, $uriVariables, $context);
    }
}
