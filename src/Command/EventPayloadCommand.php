<?php

// file generated with AI assistance: Claude Code - 2026-12-08 09:32:22 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\Command;

use Dmstr\Webhook\Entity\WebhookEvent;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\ConsoleOutputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\Uid\Uuid;

/**
 * Console twin of `GET /api/admin/webhook_events/{id}/payload`: the
 * explicit opt-in to see the raw payload of one event on the console
 * (`webhook:event:show` and `webhook:event:list` never show it).
 *
 * Writes the payload unformatted and alone to the standard output, so it
 * can be piped (e.g. into `jq`); an unknown or invalid id is an error on the
 * error output without payload text, exit code 1.
 */
#[AsCommand(name: 'webhook:event:payload', description: 'Print the raw payload of a webhook event (console twin of GET /api/admin/webhook_events/{id}/payload)')]
final class EventPayloadCommand extends AbstractEndpointCommand
{
    protected function configure(): void
    {
        $this->addArgument('id', InputArgument::REQUIRED, 'UUID of the event (its CloudEvents id)');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $id = trim((string) $input->getArgument('id'));

        $event = Uuid::isValid($id) ? $this->entityManager->find(WebhookEvent::class, Uuid::fromString($id)) : null;
        if (!$event instanceof WebhookEvent) {
            $errorOutput = $output instanceof ConsoleOutputInterface ? $output->getErrorOutput() : $output;
            new SymfonyStyle($input, $errorOutput)->error(\sprintf('Webhook event "%s" not found.', $id));

            return self::FAILURE;
        }

        $output->writeln($event->getPayload(), OutputInterface::OUTPUT_RAW);

        return self::SUCCESS;
    }
}
