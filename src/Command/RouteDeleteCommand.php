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
 * Console twin of `DELETE /api/admin/webhook_routes/{id}`: removes the
 * route. Events that name it keep its id. Asks for confirmation unless
 * `--force` is given; without a terminal and without `--force` nothing is
 * deleted.
 */
#[AsCommand(name: 'webhook:route:delete', description: 'Delete a webhook route (console twin of DELETE /api/admin/webhook_routes/{id})')]
final class RouteDeleteCommand extends AbstractRouteCommand
{
    protected function configure(): void
    {
        $this
            ->addArgument('route', InputArgument::REQUIRED, 'UUID of the route, or its name with --endpoint')
            ->addOption('force', 'f', InputOption::VALUE_NONE, 'Delete without asking');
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

        $name = $route->getName();
        $id = (string) $route->getId();
        $endpoint = $route->getEndpoint()?->getSlug() ?? '-';

        if (!$input->getOption('force')
            && !$io->confirm(\sprintf('Delete webhook route "%s" (%s) of endpoint "%s"?', $name, $id, $endpoint), false)) {
            $io->warning('Nothing deleted.');

            return self::FAILURE;
        }

        $this->entityManager->remove($route);
        $this->entityManager->flush();

        $io->success(\sprintf('Webhook route "%s" (%s) of endpoint "%s" deleted.', $name, $id, $endpoint));

        return self::SUCCESS;
    }
}
