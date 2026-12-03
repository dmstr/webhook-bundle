<?php

// file generated with AI assistance: Claude Code - 2026-11-27 22:07:45 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\Command;

use Dmstr\Webhook\Entity\WebhookEndpoint;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Console twin of `GET /api/admin/webhook_endpoints`: the endpoints ordered
 * by slug, optionally filtered by source type and active flag (the filters
 * of the API). The secret is shown as `********` only.
 */
#[AsCommand(name: 'webhook:endpoint:list', description: 'List webhook endpoints (console twin of GET /api/admin/webhook_endpoints)')]
final class EndpointListCommand extends AbstractEndpointCommand
{
    protected function configure(): void
    {
        $this
            ->addOption('source-type', null, InputOption::VALUE_REQUIRED, 'Only endpoints of this source type')
            ->addOption('active', null, InputOption::VALUE_REQUIRED, 'Only active (true) or inactive (false) endpoints')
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
        $sourceType = self::stringOption($input, 'source-type');
        if (null !== $sourceType && '' !== trim($sourceType)) {
            $criteria['sourceType'] = trim($sourceType);
        }
        $active = self::stringOption($input, 'active');
        if (null !== $active) {
            try {
                $criteria['active'] = self::parseBool($active, 'active');
            } catch (\InvalidArgumentException $e) {
                $io->error($e->getMessage());

                return self::FAILURE;
            }
        }

        /** @var list<WebhookEndpoint> $endpoints */
        $endpoints = $this->entityManager->getRepository(WebhookEndpoint::class)->findBy($criteria, ['slug' => 'ASC'], $limit);
        if ([] === $endpoints) {
            $io->note('No webhook endpoints found.');

            return self::SUCCESS;
        }

        $rows = [];
        foreach ($endpoints as $endpoint) {
            $rows[] = [
                (string) $endpoint->getId(),
                $endpoint->getSlug(),
                $endpoint->getSourceType(),
                $endpoint->getMode() ?? '-',
                $endpoint->isActive() ? 'yes' : 'no',
                $endpoint->getSecret() ?? '-',
                self::formatTime($endpoint->getSecretChangedAt()),
                self::formatList($endpoint->getIpAllowlist()),
                self::formatLimit($endpoint->getRateLimit(), $endpoint->effectiveRateLimit($this->defaultRateLimit)),
                self::formatLimit($endpoint->getBodyCap(), $endpoint->effectiveBodyCap($this->defaultBodyCap)),
            ];
        }
        $io->table(['ID', 'Slug', 'Source type', 'Mode', 'Active', 'Secret', 'Secret changed', 'IP allowlist', 'Rate limit', 'Body cap'], $rows);
        $io->writeln(\sprintf('%d row(s).', \count($rows)));

        return self::SUCCESS;
    }
}

// - revised 2026-12-03 (mode column)
