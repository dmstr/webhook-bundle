<?php

// file generated with AI assistance: Claude Code - 2026-11-27 22:07:45 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\Command;

use Dmstr\Webhook\Entity\WebhookEvent;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Console twin of `DELETE /api/admin/webhook_endpoints/{id}`: removes the
 * endpoint and, through `ON DELETE CASCADE`, its routes and events. Asks for
 * confirmation unless `--force` is given; without a terminal and without
 * `--force` nothing is deleted.
 */
#[AsCommand(name: 'webhook:endpoint:delete', description: 'Delete a webhook endpoint and its events (console twin of DELETE /api/admin/webhook_endpoints/{id})')]
final class EndpointDeleteCommand extends AbstractEndpointCommand
{
    protected function configure(): void
    {
        $this
            ->addArgument('endpoint', InputArgument::REQUIRED, 'Slug or UUID of the endpoint')
            ->addOption('force', 'f', InputOption::VALUE_NONE, 'Delete without asking');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $reference = (string) $input->getArgument('endpoint');
        $endpoint = $this->findEndpoint($reference);
        if (null === $endpoint) {
            $io->error(\sprintf('Webhook endpoint "%s" not found.', $reference));

            return self::FAILURE;
        }

        $slug = $endpoint->getSlug();
        $id = (string) $endpoint->getId();
        $events = $this->entityManager->getRepository(WebhookEvent::class)->count(['endpoint' => $endpoint]);

        if (!$input->getOption('force')
            && !$io->confirm(\sprintf('Delete webhook endpoint "%s" (%s) with its routes and its %d event(s)?', $slug, $id, $events), false)) {
            $io->warning('Nothing deleted.');

            return self::FAILURE;
        }

        $this->entityManager->remove($endpoint);
        $this->entityManager->flush();

        $io->success(\sprintf('Webhook endpoint "%s" (%s) deleted with %d event(s).', $slug, $id, $events));

        return self::SUCCESS;
    }
}

// - revised 2026-12-03 (confirmation mentions the routes deleted with the endpoint)
