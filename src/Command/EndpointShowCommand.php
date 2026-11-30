<?php

// file generated with AI assistance: Claude Code - 2026-11-27 22:07:45 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\Command;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Console twin of `GET /api/admin/webhook_endpoints/{id}`: every field of
 * one endpoint; the secret only as `********` with `secretChangedAt`, the
 * limits with their effective value when the bundle default applies.
 */
#[AsCommand(name: 'webhook:endpoint:show', description: 'Show a webhook endpoint (console twin of GET /api/admin/webhook_endpoints/{id})')]
final class EndpointShowCommand extends AbstractEndpointCommand
{
    protected function configure(): void
    {
        $this->addArgument('endpoint', InputArgument::REQUIRED, 'Slug or UUID of the endpoint');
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

        $io->table(['Field', 'Value'], self::detailRows($endpoint, $this->defaultBodyCap, $this->defaultRateLimit));

        return self::SUCCESS;
    }
}
