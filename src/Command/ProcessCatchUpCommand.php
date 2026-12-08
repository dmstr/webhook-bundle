<?php

// file generated with AI assistance: Claude Code - 2026-12-06 00:10:58 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\Command;

use Dmstr\Webhook\Classifier\ClassificationCatchUpResult;
use Dmstr\Webhook\Process\Start\ProcessStartCatchUp;
use Dmstr\Webhook\Process\Start\ProcessStartCatchUpResult;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\Uid\Uuid;

/**
 * Console twin of the catch-up of the process start
 * ({@see ProcessStartCatchUp}): starts the routed events without process
 * instance between the configured minimum age and age limit whose claim is
 * empty or expired, oldest first, directly through the starter (not through
 * the transport `webhook`).
 *
 * Options: `--limit` (at most this many events, default
 * {@see ProcessStartCatchUp::DEFAULT_LIMIT}) and `--dry-run` (lists the
 * events a run would start; claims nothing and calls nothing on the engine).
 *
 * One row per event: its id and the result (a start outcome, `failed:
 * <category>` when the event was set to `failed`, `retrying: <category>`
 * when it stays `routed` for the next run), then the counts. The output
 * names only reason categories, never text of the engine, a secret or a
 * payload.
 *
 * The same run catches up the classification of events no route rule
 * matched ({@see \Dmstr\Webhook\Classifier\ClassificationCatchUp}): one
 * more line names how many `classifying` events were dispatched again to
 * the classifier (only where a classifier is available), how many could
 * not be dispatched (left for the next run) and how many expired
 * (`ignored`, `classifier_expired`). These counts do not change the exit
 * code. The dry run lists the start candidates only.
 *
 * Exit code 0 when no event failed permanently, also when some stay
 * `routed` after a retryable failure (a warning names them; the next run
 * tries again, and a schedule must not alarm on every run while the engine
 * is down) and when there is nothing to catch up; 1 when an event was set
 * to `failed` (an operator has to fix its connection, route or definition;
 * the event is not selected again, so a schedule alarms once per event) or
 * the limit is invalid.
 */
#[AsCommand(name: 'webhook:process:catch-up', description: 'Start the process of routed webhook events without process instance (catch-up of lost or failed dispatches)')]
final class ProcessCatchUpCommand extends Command
{
    public function __construct(private readonly ProcessStartCatchUp $catchUp)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption('limit', 'l', InputOption::VALUE_REQUIRED, 'Maximum number of events', (string) ProcessStartCatchUp::DEFAULT_LIMIT)
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'List the events that would be started; claim and start nothing');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        $limit = filter_var($input->getOption('limit'), \FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if (false === $limit) {
            $io->error('--limit must be a positive integer.');

            return self::FAILURE;
        }
        $dryRun = (bool) $input->getOption('dry-run');

        $io->writeln(\sprintf(
            'Routed events without process instance, received %d to %d seconds ago%s:',
            $this->catchUp->minAgeSeconds,
            $this->catchUp->maxAgeSeconds,
            $dryRun ? ' (dry run)' : '',
        ));

        if ($dryRun) {
            $candidates = $this->catchUp->candidates($limit);
            if ([] === $candidates) {
                $io->note('No routed event without process instance to catch up.');

                return self::SUCCESS;
            }
            $io->table(['Event'], array_map(static fn (Uuid $id): array => [$id->toRfc4122()], $candidates));
            $io->note(\sprintf('Dry run: %d event(s) would be started; nothing was claimed or started.', \count($candidates)));

            return self::SUCCESS;
        }

        $result = $this->catchUp->run($limit);
        $io->writeln(self::classificationSummary($result->classification));
        if (0 === $result->selected) {
            $io->note('No routed event without process instance to catch up.');

            return self::SUCCESS;
        }

        $rows = [];
        foreach ($result->results as $eventId => $eventResult) {
            $rows[] = [$eventId, $eventResult];
        }
        $io->table(['Event', 'Result'], $rows);

        $summary = self::summary($result);
        if ($result->hasFailures()) {
            $io->error($summary);

            return self::FAILURE;
        }
        if (0 < $result->retryingCount()) {
            $io->warning($summary);

            return self::SUCCESS;
        }
        $io->success($summary);

        return self::SUCCESS;
    }

    private static function classificationSummary(ClassificationCatchUpResult $result): string
    {
        return \sprintf(
            'Classifying events: %s, %d not dispatched (left for the next run), %d expired.',
            $result->dispatching ? \sprintf('%d dispatched again to the classifier', $result->dispatched) : 'none dispatched again (no classifier available)',
            $result->dispatchFailed,
            $result->expired,
        );
    }

    private static function summary(ProcessStartCatchUpResult $result): string
    {
        return \sprintf(
            '%d event(s): %d started, %d found existing, %d nothing to do, %d claim lost, %d not recorded, %d failed, %d left for the next run.',
            $result->selected,
            $result->started,
            $result->foundExisting,
            $result->nothingToDo,
            $result->claimLost,
            $result->notRecorded,
            $result->failedCount(),
            $result->retryingCount(),
        );
    }
}

// - revised 2026-12-08 (classifier: counts of the catch-up of the classification)
