<?php

// file generated with AI assistance: Claude Code - 2026-11-27 22:07:45 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\Command;

use Dmstr\Webhook\Entity\WebhookEndpoint;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Console twin of `POST /api/admin/webhook_endpoints`: creates an endpoint
 * with the same validation and secret handling as the API (see
 * {@see AbstractEndpointWriteCommand}). Options left out take the entity
 * defaults (source type `passthrough`, active, no allowlists, bundle
 * limits); a secret and the mode (`--mode=process` or `--mode=handler`)
 * are required.
 */
#[AsCommand(name: 'webhook:endpoint:create', description: 'Create a webhook endpoint (console twin of POST /api/admin/webhook_endpoints)')]
final class EndpointCreateCommand extends AbstractEndpointWriteCommand
{
    protected function configure(): void
    {
        $this->addArgument('slug', InputArgument::REQUIRED, 'URL segment of the endpoint, served at /webhook/<slug>');
        $this->configureFieldOptions();
        $this->setHelp(<<<'HELP'
            Creates the webhook endpoint <info>slug</info>. The entity is validated like a POST
            through the admin API before anything is written. The secret is required;
            it is never printed, the output shows <info>********</info> and <info>secretChangedAt</info>.

            The mode is required, there is no default: <info>--mode=process</info> filters the
            events (allowlist, rate limit per actor, confidentiality and noise) and routes
            them; <info>--mode=handler</info> hands every new event once to the delivery handlers
            of the application.

              <info>%command.full_name% gitlab-main --mode=process --ask-secret --ip-allowlist=192.0.2.0/24</info>
              <info>%command.full_name% partner --mode=handler --source-type=standard_webhooks --secret="$WEBHOOK_SECRET" --rate-limit=30</info>

            Secret formats: at least 32 characters from A-Z, a-z, 0-9, "_" and "-", or a
            Standard Webhooks secret ("whsec_" followed by base64).
            HELP);
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $endpoint = new WebhookEndpoint()->setSlug(trim((string) $input->getArgument('slug')));

        try {
            $this->applyFieldOptions($input, $io, $endpoint);
        } catch (\InvalidArgumentException $e) {
            $io->error($e->getMessage());

            return self::FAILURE;
        }

        return $this->write($endpoint, true, $io);
    }
}

// - revised 2026-12-03 (required --mode)
