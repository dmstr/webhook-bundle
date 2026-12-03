<?php

// file generated with AI assistance: Claude Code - 2026-12-03 18:42:09 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\Command;

use Dmstr\Webhook\Entity\WebhookRoute;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Console twin of `POST /api/admin/webhook_routes`: creates a route of an
 * endpoint with the same validation as the API (see
 * {@see AbstractRouteWriteCommand}). `--endpoint` and
 * `--process-definition-key` are required; options left out take the
 * entity defaults (any event type, no filters, no variables, no agent,
 * priority 0, active).
 */
#[AsCommand(name: 'webhook:route:create', description: 'Create a webhook route (console twin of POST /api/admin/webhook_routes)')]
final class RouteCreateCommand extends AbstractRouteWriteCommand
{
    protected function configure(): void
    {
        // No shortcut for --endpoint: `-e` is the application's global --env.
        $this
            ->addArgument('name', InputArgument::REQUIRED, 'Name of the route, unique per endpoint')
            ->addOption('endpoint', null, InputOption::VALUE_REQUIRED, 'Slug or UUID of the endpoint the route belongs to; required, cannot be changed later');
        $this->configureFieldOptions();
        $this->setHelp(<<<'HELP'
            Creates the route <info>name</info> of the endpoint <info>--endpoint</info> (slug or UUID). The route
            is validated like a POST through the admin API before anything is written:
            every filter must name an attribute the endpoint's adapter declares, with a
            value of the declared kind.

              <info>%command.full_name% mention --endpoint=gitlab-main --event-type=note --filter noteable_type=MergeRequest --filter project_id=42 --process-definition-key=answer-mention --variable language=en</info>

            Variables are static values; nothing of an event is ever written into them.
            HELP."\n\n".self::MAP_VALUE_HELP);
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        try {
            $reference = self::stringOption($input, 'endpoint');
            if (null === $reference || '' === trim($reference)) {
                throw new \InvalidArgumentException('--endpoint is required: the slug or UUID of the endpoint the route belongs to.');
            }
            $route = new WebhookRoute()
                ->setEndpoint($this->requireEndpoint($reference))
                ->setName(trim((string) $input->getArgument('name')));
            $this->applyFieldOptions($input, $route);
        } catch (\InvalidArgumentException $e) {
            $io->error($e->getMessage());

            return self::FAILURE;
        }

        return $this->write($route, true, $io);
    }
}
