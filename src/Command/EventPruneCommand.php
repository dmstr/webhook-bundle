<?php

// file generated with AI assistance: Claude Code - 2026-12-08 09:32:22 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\Command;

use Dmstr\Webhook\Retention\PruneWebhookEvents;
use Dmstr\Webhook\Retention\WebhookEventPruner;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Console twin of `POST /api/admin/webhook_events/prune`: deletes every
 * event received before now minus the retention, whatever its status and
 * endpoint, in batches ({@see WebhookEventPruner}).
 *
 * Options: `--days` (the retention, 1 to {@see WebhookEventPruner::MAX_DAYS};
 * default the configuration `dmstr_webhook.retention.days`), `--dry-run`
 * (counts the events a run would delete, deletes nothing) and `--async`
 * (dispatches {@see PruneWebhookEvents} on the message bus instead of running
 * here; where it runs is the application's routing of that message, which
 * the bundle does not set; not combinable with `--dry-run`).
 *
 * The output names the retention, the cutoff and the count, never an event.
 * Exit code 0 on success, 1 for an invalid option.
 */
#[AsCommand(name: 'webhook:event:prune', description: 'Delete the webhook events beyond the retention (console twin of POST /api/admin/webhook_events/prune)')]
final class EventPruneCommand extends Command
{
    public function __construct(
        private readonly WebhookEventPruner $pruner,
        private readonly MessageBusInterface $bus,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption('days', null, InputOption::VALUE_REQUIRED, \sprintf('Retention in days, 1 to %d (default: the configured retention)', WebhookEventPruner::MAX_DAYS))
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Count the events that would be deleted; delete nothing')
            ->addOption('async', null, InputOption::VALUE_NONE, 'Dispatch the message PruneWebhookEvents instead of deleting here');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        $days = null;
        $option = $input->getOption('days');
        if (null !== $option) {
            $days = filter_var($option, \FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => WebhookEventPruner::MAX_DAYS]]);
            if (false === $days) {
                $io->error(\sprintf('--days must be an integer from 1 to %d.', WebhookEventPruner::MAX_DAYS));

                return self::FAILURE;
            }
        }
        $dryRun = (bool) $input->getOption('dry-run');

        if ((bool) $input->getOption('async')) {
            if ($dryRun) {
                $io->error('--async and --dry-run cannot be combined: a dry run reports here.');

                return self::FAILURE;
            }
            $this->bus->dispatch(new PruneWebhookEvents($days));
            $io->success(\sprintf('Dispatched the prune of webhook events beyond %d days.', $days ?? $this->pruner->defaultDays()));

            return self::SUCCESS;
        }

        $result = $this->pruner->prune($days, $dryRun);
        $before = $result->before->format(\DATE_ATOM);
        if ($result->dryRun) {
            $io->note(\sprintf('Dry run: %d webhook event(s) received before %s (retention %d days) would be deleted; nothing was deleted.', $result->deleted, $before, $result->days));

            return self::SUCCESS;
        }
        $io->success(\sprintf('Deleted %d webhook event(s) received before %s (retention %d days).', $result->deleted, $before, $result->days));

        return self::SUCCESS;
    }
}
