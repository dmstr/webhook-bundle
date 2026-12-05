<?php

// file generated with AI assistance: Claude Code - 2026-12-05 23:27:24 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\Command;

use Dmstr\ApiConfiguration\Entity\ApiConfiguration;
use Dmstr\Webhook\Entity\WebhookEndpoint;
use Dmstr\Webhook\Model\EndpointMode;
use Dmstr\Webhook\Process\AnswerProcess;
use Dmstr\Webhook\Process\ProcessEngineException;
use Dmstr\Webhook\Process\ProcessEngineInterface;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Deploys the answer process the bundle ships ({@see AnswerProcess}) to the
 * Flowable engines of the webhook endpoints, through the process engine
 * port ({@see ProcessEngineInterface::deploy()}). Idempotent: where the
 * latest definition of the key already has the same content, nothing is
 * deployed and the target is reported `unchanged`, so a second run creates
 * no new definition version.
 *
 * Targets are Flowable connections, each deployed to once:
 *  - without options, the distinct Flowable connections of the active
 *    endpoints in the mode `process`; such endpoints without a connection
 *    are named in a warning and skipped;
 *  - with `--endpoint=<slug|uuid>`, the Flowable connection of that one
 *    endpoint, whatever its mode; without a connection the target fails
 *    with `connection_missing`.
 *
 * One row per target: the connection, the endpoints that use it, the result
 * (`deployed`, `unchanged` or `failed: <reason category>`), deployment id,
 * definition id and version. A failed target does not stop the others; the
 * output names only the reason category of the engine port, never text of
 * the engine, a secret or a payload.
 *
 * Exit code 0 when every target was deployed or unchanged, and when there is
 * no target at all (a note says so; an installation without process
 * endpoints has nothing to deploy, and a deployment pipeline must not fail
 * on it); 1 when a target failed, the endpoint of `--endpoint` does not
 * exist or the resource cannot be read.
 */
#[AsCommand(name: 'webhook:process:deploy', description: 'Deploy the answer process definition to the Flowable connections of the webhook endpoints (idempotent)')]
final class ProcessDeployCommand extends AbstractEndpointCommand
{
    public function __construct(
        EntityManagerInterface $entityManager,
        private readonly ProcessEngineInterface $processEngine,
    ) {
        parent::__construct($entityManager);
    }

    protected function configure(): void
    {
        $this->addOption('endpoint', null, InputOption::VALUE_REQUIRED, 'Deploy only to the Flowable connection of this endpoint (slug or UUID)');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        $reference = self::stringOption($input, 'endpoint');
        if (null !== $reference) {
            $endpoint = $this->findEndpoint($reference);
            if (null === $endpoint) {
                $io->error(\sprintf('Webhook endpoint "%s" not found.', $reference));

                return self::FAILURE;
            }
            $targets = self::targets([$endpoint], true);
        } else {
            /** @var list<WebhookEndpoint> $endpoints */
            $endpoints = $this->entityManager->getRepository(WebhookEndpoint::class)->findBy(
                ['mode' => EndpointMode::Process->value, 'active' => true],
                ['slug' => 'ASC'],
            );
            $targets = self::targets($endpoints, false);
            $skipped = array_values(array_map(
                static fn (WebhookEndpoint $endpoint): string => $endpoint->getSlug(),
                array_filter($endpoints, static fn (WebhookEndpoint $endpoint): bool => null === $endpoint->getFlowableConnection()),
            ));
            if ([] !== $skipped) {
                $io->warning(\sprintf('Skipped, no Flowable connection: %s.', implode(', ', $skipped)));
            }
        }

        if ([] === $targets) {
            $io->note('No active webhook endpoint in the mode process has a Flowable connection; nothing to deploy.');

            return self::SUCCESS;
        }

        try {
            $content = AnswerProcess::resourceContent();
        } catch (\RuntimeException $e) {
            $io->error($e->getMessage());

            return self::FAILURE;
        }

        $io->writeln(\sprintf('Process definition %s (%s):', AnswerProcess::PROCESS_DEFINITION_KEY, AnswerProcess::RESOURCE_NAME));

        $rows = [];
        $counts = ['deployed' => 0, 'unchanged' => 0, 'failed' => 0];
        foreach ($targets as $target) {
            $connection = $target['connection'];
            $label = self::formatConnection($connection);
            $slugs = implode(', ', $target['endpoints']);
            try {
                $deployment = $this->processEngine->deploy($connection, AnswerProcess::RESOURCE_NAME, $content, AnswerProcess::PROCESS_DEFINITION_KEY);
            } catch (ProcessEngineException $e) {
                ++$counts['failed'];
                $rows[] = [$label, $slugs, 'failed: '.$e->reason->value, '-', '-', '-'];

                continue;
            }

            $result = $deployment->deployed ? 'deployed' : 'unchanged';
            ++$counts[$result];
            $rows[] = [
                $label,
                $slugs,
                $result,
                $deployment->deploymentId,
                $deployment->definitionId ?? '-',
                null === $deployment->definitionVersion ? '-' : (string) $deployment->definitionVersion,
            ];
        }

        $io->table(['Connection', 'Endpoints', 'Result', 'Deployment', 'Definition', 'Version'], $rows);

        $summary = \sprintf('%d target(s): %d deployed, %d unchanged, %d failed.', \count($rows), $counts['deployed'], $counts['unchanged'], $counts['failed']);
        if (0 < $counts['failed']) {
            $io->error($summary);

            return self::FAILURE;
        }
        $io->success($summary);

        return self::SUCCESS;
    }

    /**
     * The targets in the order of the endpoints: one per distinct Flowable
     * connection with the slugs of its endpoints. An endpoint without a
     * connection is a target of its own (null connection) only when
     * $withoutConnection is true.
     *
     * @param list<WebhookEndpoint> $endpoints
     *
     * @return list<array{connection: ?ApiConfiguration, endpoints: list<string>}>
     */
    private static function targets(array $endpoints, bool $withoutConnection): array
    {
        $targets = [];
        foreach ($endpoints as $endpoint) {
            $connection = $endpoint->getFlowableConnection();
            if (null === $connection && !$withoutConnection) {
                continue;
            }
            $key = null === $connection ? 'endpoint:'.$endpoint->getId() : 'connection:'.$connection->getId();
            $targets[$key] ??= ['connection' => $connection, 'endpoints' => []];
            $targets[$key]['endpoints'][] = $endpoint->getSlug();
        }

        return array_values($targets);
    }
}
