<?php

// file generated with AI assistance: Claude Code - 2026-12-03 18:42:09 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\Command;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Console twin of `GET /api/admin/webhook_routes/{id}`: every field of one
 * route, the maps in the `name=value` notation of the write options.
 */
#[AsCommand(name: 'webhook:route:show', description: 'Show a webhook route (console twin of GET /api/admin/webhook_routes/{id})')]
final class RouteShowCommand extends AbstractRouteCommand
{
    protected function configure(): void
    {
        $this->addArgument('route', InputArgument::REQUIRED, 'UUID of the route, or its name with --endpoint');
        $this->addEndpointScopeOption();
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

        $io->table(['Field', 'Value'], self::routeRows($route));

        return self::SUCCESS;
    }
}
