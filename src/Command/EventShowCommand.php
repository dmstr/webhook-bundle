<?php

// file generated with AI assistance: Claude Code - 2026-11-27 22:07:45 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\Command;

use Dmstr\Webhook\Entity\WebhookEvent;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\Uid\Uuid;

/**
 * Console twin of `GET /api/admin/webhook_events/{id}`: the fields of one
 * event, without the payload (as the API item response); the route with
 * its origin (`rule` or `classifier`) and the stored filter attributes as
 * one JSON line (item only, as in the API).
 */
#[AsCommand(name: 'webhook:event:show', description: 'Show a webhook event without payload (console twin of GET /api/admin/webhook_events/{id})')]
final class EventShowCommand extends AbstractEndpointCommand
{
    protected function configure(): void
    {
        $this->addArgument('id', InputArgument::REQUIRED, 'UUID of the event (its CloudEvents id)');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $id = trim((string) $input->getArgument('id'));

        $event = Uuid::isValid($id) ? $this->entityManager->find(WebhookEvent::class, Uuid::fromString($id)) : null;
        if (!$event instanceof WebhookEvent) {
            $io->error(\sprintf('Webhook event "%s" not found.', $id));

            return self::FAILURE;
        }

        $endpoint = $event->getEndpoint();
        $io->table(['Field', 'Value'], [
            ['id', (string) $event->getId()],
            ['endpoint', \sprintf('%s (%s)', $endpoint->getSlug(), $endpoint->getId())],
            ['source', $event->getSource()],
            ['type', $event->getType()],
            ['time', self::formatTime($event->getTime())],
            ['status', $event->getStatus()],
            ['reason', $event->getReason() ?? '-'],
            ['dedupeKey', $event->getDedupeKey()],
            ['route', $event->getRoute() ?? '-'],
            ['routeOrigin', $event->getRouteOrigin() ?? '-'],
            ['processInstanceId', $event->getProcessInstanceId() ?? '-'],
            ['replyReference', $event->getReplyReference() ?? '-'],
            ['attributes', self::formatAttributes($event->getAttributes())],
            ['error', $event->getError() ?? '-'],
            ['receivedAt', self::formatTime($event->getReceivedAt())],
        ]);

        return self::SUCCESS;
    }

    /**
     * The stored filter attributes as one JSON object line (as the API item
     * response has them), or `-` when none were stored.
     *
     * @param array<string, string|int|bool>|null $attributes
     */
    private static function formatAttributes(?array $attributes): string
    {
        return null === $attributes ? '-' : json_encode((object) $attributes, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE);
    }
}

// - revised 2026-12-08 (routeOrigin and attributes)
