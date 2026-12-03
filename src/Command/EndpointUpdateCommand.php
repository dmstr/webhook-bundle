<?php

// file generated with AI assistance: Claude Code - 2026-11-27 22:07:45 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\Command;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Console twin of `PATCH /api/admin/webhook_endpoints/{id}`: changes only
 * the given fields, with the same validation and secret handling as the API
 * (see {@see AbstractEndpointWriteCommand}). A new secret rotates the stored
 * one and the output reports the new `secretChangedAt`.
 */
#[AsCommand(name: 'webhook:endpoint:update', description: 'Update a webhook endpoint (console twin of PATCH /api/admin/webhook_endpoints/{id})')]
final class EndpointUpdateCommand extends AbstractEndpointWriteCommand
{
    protected function configure(): void
    {
        $this
            ->addArgument('endpoint', InputArgument::REQUIRED, 'Slug or UUID of the endpoint')
            ->addOption('slug', null, InputOption::VALUE_REQUIRED, 'New slug (changes the URL /webhook/<slug>)');
        $this->configureFieldOptions();
        $this->setHelp(<<<'HELP'
            Changes the given fields of the webhook endpoint <info>endpoint</info> (slug or UUID);
            fields without an option keep their value. The entity is validated like a
            PATCH through the admin API before anything is written.

            A new secret (<info>--secret</info> or <info>--ask-secret</info>) rotates the stored one and stamps
            <info>secretChangedAt</info>; the mask <info>********</info> keeps it; an empty value is rejected.

              <info>%command.full_name% gitlab-main --ask-secret</info>
              <info>%command.full_name% gitlab-main --active=false</info>
              <info>%command.full_name% gitlab-main --mode=handler</info>
              <info>%command.full_name% gitlab-main --ip-allowlist= --rate-limit=default</info>
            HELP);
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

        try {
            $slug = self::stringOption($input, 'slug');
            if (null !== $slug) {
                $endpoint->setSlug(trim($slug));
            }
            $this->applyFieldOptions($input, $io, $endpoint);
        } catch (\InvalidArgumentException $e) {
            $endpoint->takeNewSecret();
            $this->entityManager->refresh($endpoint);
            $io->error($e->getMessage());

            return self::FAILURE;
        }

        return $this->write($endpoint, false, $io);
    }
}

// - revised 2026-12-03 (--mode example)
