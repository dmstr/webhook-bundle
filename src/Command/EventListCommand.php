<?php

// file generated with AI assistance: Claude Code - 2026-11-27 22:07:45 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\Command;

use Dmstr\Webhook\Entity\WebhookEvent;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Console twin of `GET /api/admin/webhook_events`: accepted deliveries,
 * newest first, optionally filtered by endpoint (slug or UUID), status,
 * type and dedupe key (the filters of the API). The payload is never shown.
 */
#[AsCommand(name: 'webhook:event:list', description: 'List webhook events without payload (console twin of GET /api/admin/webhook_events)')]
final class EventListCommand extends AbstractEndpointCommand
{
    protected function configure(): void
    {
        // No shortcut for --endpoint: `-e` is the application's global --env.
        $this
            ->addOption('endpoint', null, InputOption::VALUE_REQUIRED, 'Only events of this endpoint (slug or UUID)')
            ->addOption('status', null, InputOption::VALUE_REQUIRED, 'Only events with this status ('.implode(', ', WebhookEvent::STATUSES).')')
            ->addOption('type', null, InputOption::VALUE_REQUIRED, 'Only events of this CloudEvents type')
            ->addOption('dedupe-key', null, InputOption::VALUE_REQUIRED, 'Only the event with this dedupe key')
            ->addOption('limit', 'l', InputOption::VALUE_REQUIRED, 'Maximum number of rows', '50');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        $limit = filter_var($input->getOption('limit'), \FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if (false === $limit) {
            $io->error('--limit must be a positive integer.');

            return self::FAILURE;
        }

        $criteria = [];
        $reference = self::stringOption($input, 'endpoint');
        if (null !== $reference) {
            $endpoint = $this->findEndpoint($reference);
            if (null === $endpoint) {
                $io->error(\sprintf('Webhook endpoint "%s" not found.', $reference));

                return self::FAILURE;
            }
            $criteria['endpoint'] = $endpoint;
        }

        $status = self::stringOption($input, 'status');
        if (null !== $status) {
            if (!\in_array($status, WebhookEvent::STATUSES, true)) {
                $io->error(\sprintf('--status must be one of %s.', implode(', ', WebhookEvent::STATUSES)));

                return self::FAILURE;
            }
            $criteria['status'] = $status;
        }

        foreach (['type' => 'type', 'dedupe-key' => 'dedupeKey'] as $option => $field) {
            $value = self::stringOption($input, $option);
            if (null !== $value && '' !== $value) {
                $criteria[$field] = $value;
            }
        }

        /** @var list<WebhookEvent> $events */
        $events = $this->entityManager->getRepository(WebhookEvent::class)->findBy($criteria, ['receivedAt' => 'DESC'], $limit);
        if ([] === $events) {
            $io->note('No webhook events found.');

            return self::SUCCESS;
        }

        $rows = [];
        foreach ($events as $event) {
            $rows[] = [
                (string) $event->getId(),
                $event->getEndpoint()->getSlug(),
                $event->getType(),
                $event->getSource(),
                $event->getStatus(),
                $event->getDedupeKey(),
                self::formatTime($event->getReceivedAt()),
            ];
        }
        $io->table(['ID', 'Endpoint', 'Type', 'Source', 'Status', 'Dedupe key', 'Received'], $rows);
        $io->writeln(\sprintf('%d row(s).', \count($rows)));

        return self::SUCCESS;
    }
}
