<?php

// file generated with AI assistance: Claude Code - 2026-12-03 18:42:09 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\Command;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Console twin of `PATCH /api/admin/webhook_routes/{id}`: changes only the
 * given fields, with the same validation as the API (see
 * {@see AbstractRouteWriteCommand}). The endpoint of a route cannot be
 * changed; `--endpoint` only addresses the route by name.
 */
#[AsCommand(name: 'webhook:route:update', description: 'Update a webhook route (console twin of PATCH /api/admin/webhook_routes/{id})')]
final class RouteUpdateCommand extends AbstractRouteWriteCommand
{
    protected function configure(): void
    {
        $this
            ->addArgument('route', InputArgument::REQUIRED, 'UUID of the route, or its name with --endpoint')
            ->addOption('name', null, InputOption::VALUE_REQUIRED, 'New name, unique per endpoint');
        $this->addEndpointScopeOption();
        $this->configureFieldOptions();
        $this->setHelp(<<<'HELP'
            Changes the given fields of the route <info>route</info> (its UUID, or its name with
            <info>--endpoint</info>); fields without an option keep their value. The <info>--filter</info> and
            <info>--variable</info> options given replace the whole map; <info>--filter=</info> clears it. The
            route is validated like a PATCH through the admin API before anything is
            written.

              <info>%command.full_name% mention --endpoint=gitlab-main --active=false</info>
              <info>%command.full_name% 0193a5c4-7e2b-7c1d-9f3e-2a4b6c8d0e1f --priority=-10 --filter=</info>
            HELP."\n\n".self::MAP_VALUE_HELP);
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        try {
            $route = $this->resolveRoute($input);
        } catch (\InvalidArgumentException $e) {
            $io->error($e->getMessage());

            return self::FAILURE;
        }

        try {
            $name = self::stringOption($input, 'name');
            if (null !== $name) {
                $route->setName(trim($name));
            }
            $this->applyFieldOptions($input, $route);
        } catch (\InvalidArgumentException $e) {
            $this->entityManager->refresh($route);
            $io->error($e->getMessage());

            return self::FAILURE;
        }

        return $this->write($route, false, $io);
    }
}
