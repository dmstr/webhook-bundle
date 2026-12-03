<?php

// file generated with AI assistance: Claude Code - 2026-12-03 18:42:09 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\Command;

use Dmstr\Webhook\Entity\WebhookRoute;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Console twin of `GET /api/admin/webhook_routes`: the routes in the order
 * they are tried (priority, then creation time), optionally filtered by
 * endpoint (slug or UUID), name, event type and active flag (the filters of
 * the API).
 */
#[AsCommand(name: 'webhook:route:list', description: 'List webhook routes (console twin of GET /api/admin/webhook_routes)')]
final class RouteListCommand extends AbstractRouteCommand
{
    protected function configure(): void
    {
        // No shortcut for --endpoint: `-e` is the application's global --env.
        $this
            ->addOption('endpoint', null, InputOption::VALUE_REQUIRED, 'Only routes of this endpoint (slug or UUID)')
            ->addOption('name', null, InputOption::VALUE_REQUIRED, 'Only routes with this name')
            ->addOption('event-type', null, InputOption::VALUE_REQUIRED, 'Only routes for exactly this event type')
            ->addOption('active', null, InputOption::VALUE_REQUIRED, 'Only active (true) or inactive (false) routes')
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
        try {
            $reference = self::stringOption($input, 'endpoint');
            if (null !== $reference) {
                $criteria['endpoint'] = $this->requireEndpoint($reference);
            }
            $active = self::stringOption($input, 'active');
            if (null !== $active) {
                $criteria['active'] = self::parseBool($active, 'active');
            }
        } catch (\InvalidArgumentException $e) {
            $io->error($e->getMessage());

            return self::FAILURE;
        }
        foreach (['name' => 'name', 'event-type' => 'eventType'] as $option => $field) {
            $value = self::stringOption($input, $option);
            if (null !== $value && '' !== trim($value)) {
                $criteria[$field] = trim($value);
            }
        }

        /** @var list<WebhookRoute> $routes */
        $routes = $this->entityManager->getRepository(WebhookRoute::class)->findBy($criteria, ['priority' => 'ASC', 'createdAt' => 'ASC', 'id' => 'ASC'], $limit);
        if ([] === $routes) {
            $io->note('No webhook routes found.');

            return self::SUCCESS;
        }

        $rows = [];
        foreach ($routes as $route) {
            $rows[] = [
                (string) $route->getId(),
                $route->getEndpoint()?->getSlug() ?? '-',
                $route->getName(),
                $route->getEventType() ?? 'any',
                self::formatMap($route->getFilters()),
                $route->getProcessDefinitionKey(),
                $route->getAgent() ?? '-',
                (string) $route->getPriority(),
                $route->isActive() ? 'yes' : 'no',
            ];
        }
        $io->table(['ID', 'Endpoint', 'Name', 'Event type', 'Filters', 'Process', 'Agent', 'Priority', 'Active'], $rows);
        $io->writeln(\sprintf('%d row(s).', \count($rows)));

        return self::SUCCESS;
    }
}
