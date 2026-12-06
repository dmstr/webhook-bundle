<?php

// file generated with AI assistance: Claude Code - 2026-12-05 23:27:24 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\Tests\Unit\Command;

use Dmstr\ApiConfiguration\Entity\ApiConfiguration;
use Dmstr\Webhook\Command\ProcessDeployCommand;
use Dmstr\Webhook\Entity\WebhookEndpoint;
use Dmstr\Webhook\Model\EndpointMode;
use Dmstr\Webhook\Process\AnswerProcess;
use Dmstr\Webhook\Process\ProcessEngineCall;
use Dmstr\Webhook\Process\ProcessEngineFailure;
use Dmstr\Webhook\Tests\Support\FakeProcessEngine;
use Dmstr\Webhook\Tests\Support\InMemoryWebhookStore;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * Kernel- and database-free: `webhook:process:deploy` against
 * {@see InMemoryWebhookStore} and the in-memory {@see FakeProcessEngine}
 * (which compares the deployed content per connection and key). The first
 * run deploys the shipped BPMN, the second reports it unchanged without a
 * second deployment, changed content deploys a new version, endpoints
 * sharing a connection deploy once, a failing target names its reason
 * category and exits non-zero while the others are still deployed, and no
 * target is a note with exit code 0. The wiring in the kernel is covered by
 * {@see \Dmstr\Webhook\Tests\Integration\Command\ProcessDeployCommandDatabaseTest}.
 */
final class ProcessDeployCommandTest extends TestCase
{
    private const string SECRET = 'deploy-secret-0123456789abcdefghijklmnop';

    private InMemoryWebhookStore $store;
    private FakeProcessEngine $engine;

    protected function setUp(): void
    {
        $this->store = new InMemoryWebhookStore();
        $this->engine = new FakeProcessEngine();
    }

    public function testTheFirstRunDeploysAndTheSecondReportsUnchanged(): void
    {
        $connection = $this->connection('engine-main');
        $this->endpoint('alpha', $connection);

        $first = $this->deploy([]);
        self::assertSame(Command::SUCCESS, $first->getStatusCode(), $first->getDisplay());
        $display = self::flat($first->getDisplay());
        self::assertStringContainsString('Process definition '.AnswerProcess::PROCESS_DEFINITION_KEY.' ('.AnswerProcess::RESOURCE_NAME.')', $display);
        self::assertMatchesRegularExpression('/\balpha deployed fake-deployment-1 webhookAnswer:1:fake-deployment-1 1\b/', $display);
        self::assertStringContainsString('1 target(s): 1 deployed, 0 unchanged, 0 failed.', $display);

        self::assertCount(1, $this->engine->deployments);
        $deployment = $this->engine->deployments[0];
        self::assertSame($connection->getId()->toRfc4122(), $deployment['connection']);
        self::assertSame(AnswerProcess::RESOURCE_NAME, $deployment['resourceName']);
        self::assertSame(AnswerProcess::PROCESS_DEFINITION_KEY, $deployment['key']);
        self::assertSame(AnswerProcess::resourceContent(), $deployment['content']);

        $second = $this->deploy([]);
        self::assertSame(Command::SUCCESS, $second->getStatusCode(), $second->getDisplay());
        $display = self::flat($second->getDisplay());
        self::assertMatchesRegularExpression('/\balpha unchanged fake-deployment-1 webhookAnswer:1:fake-deployment-1 1\b/', $display);
        self::assertStringContainsString('1 target(s): 0 deployed, 1 unchanged, 0 failed.', $display);
        self::assertCount(1, $this->engine->deployments);
        self::assertSame(2, $this->engine->calls(ProcessEngineCall::Deploy));
    }

    public function testChangedContentDeploysANewVersion(): void
    {
        $connection = $this->connection('engine-main');
        $this->endpoint('alpha', $connection);
        // An earlier release of the definition, deployed before.
        $this->engine->deploy($connection, AnswerProcess::RESOURCE_NAME, '<definitions/>', AnswerProcess::PROCESS_DEFINITION_KEY);

        $run = $this->deploy([]);
        self::assertSame(Command::SUCCESS, $run->getStatusCode(), $run->getDisplay());
        self::assertMatchesRegularExpression('/\balpha deployed fake-deployment-2 webhookAnswer:2:fake-deployment-2 2\b/', self::flat($run->getDisplay()));
        self::assertCount(2, $this->engine->deployments);
        self::assertSame(AnswerProcess::resourceContent(), $this->engine->deployments[1]['content']);

        $again = $this->deploy([]);
        self::assertSame(Command::SUCCESS, $again->getStatusCode(), $again->getDisplay());
        self::assertMatchesRegularExpression('/\balpha unchanged fake-deployment-2 webhookAnswer:2:fake-deployment-2 2\b/', self::flat($again->getDisplay()));
        self::assertCount(2, $this->engine->deployments);
    }

    public function testEndpointsSharingAConnectionDeployOnce(): void
    {
        $shared = $this->connection('engine-shared');
        $other = $this->connection('engine-other');
        $this->endpoint('beta', $shared);
        $this->endpoint('alpha', $shared);
        $this->endpoint('gamma', $other);

        $run = $this->deploy([]);

        self::assertSame(Command::SUCCESS, $run->getStatusCode(), $run->getDisplay());
        $display = self::flat($run->getDisplay());
        self::assertMatchesRegularExpression('/\balpha, beta deployed fake-deployment-1\b/', $display);
        self::assertMatchesRegularExpression('/\bgamma deployed fake-deployment-2\b/', $display);
        self::assertStringContainsString('2 target(s): 2 deployed, 0 unchanged, 0 failed.', $display);
        self::assertSame(2, $this->engine->calls(ProcessEngineCall::Deploy));
        self::assertSame(
            [$shared->getId()->toRfc4122(), $other->getId()->toRfc4122()],
            array_column($this->engine->deployments, 'connection'),
        );
    }

    public function testAFailingTargetIsReportedAndTheOthersAreStillDeployed(): void
    {
        $this->endpoint('alpha', $this->connection('engine-down'));
        $this->endpoint('beta', $this->connection('engine-off', active: false));
        $up = $this->connection('engine-up');
        $this->endpoint('gamma', $up);
        // The first deploy call (alpha) gets no answer.
        $this->engine->failOn(ProcessEngineCall::Deploy, ProcessEngineFailure::EngineUnreachable, 1);

        $run = $this->deploy([]);

        self::assertSame(Command::FAILURE, $run->getStatusCode(), $run->getDisplay());
        $display = self::flat($run->getDisplay());
        self::assertMatchesRegularExpression('/\balpha failed: engine_unreachable - - -/', $display);
        self::assertMatchesRegularExpression('/\bbeta failed: connection_inactive - - -/', $display);
        self::assertMatchesRegularExpression('/\bgamma deployed fake-deployment-1 webhookAnswer:1:fake-deployment-1 1\b/', $display);
        self::assertStringContainsString('3 target(s): 1 deployed, 0 unchanged, 2 failed.', $display);
        self::assertSame(3, $this->engine->calls(ProcessEngineCall::Deploy));
        self::assertSame([$up->getId()->toRfc4122()], array_column($this->engine->deployments, 'connection'));
        // Only the category, never the message of an exception.
        self::assertStringNotContainsString('Process engine call', $display);
    }

    public function testNoTargetIsANoteAndSucceeds(): void
    {
        $run = $this->deploy([]);

        self::assertSame(Command::SUCCESS, $run->getStatusCode(), $run->getDisplay());
        self::assertStringContainsString('nothing to deploy', self::flat($run->getDisplay()));
        self::assertSame(0, $this->engine->calls());
    }

    public function testOnlyActiveProcessEndpointsWithAConnectionAreTargets(): void
    {
        $connection = $this->connection('engine-main');
        $this->endpoint('handler-endpoint', $connection, EndpointMode::Handler);
        $this->endpoint('inactive-endpoint', $connection)->setActive(false);
        $this->endpoint('unconnected-endpoint', null);

        $run = $this->deploy([]);

        self::assertSame(Command::SUCCESS, $run->getStatusCode(), $run->getDisplay());
        $display = self::flat($run->getDisplay());
        self::assertStringContainsString('Skipped, no Flowable connection: unconnected-endpoint.', $display);
        self::assertStringContainsString('nothing to deploy', $display);
        self::assertSame(0, $this->engine->calls());
    }

    public function testTheEndpointOptionDeploysToThatEndpointOnly(): void
    {
        $handlerConnection = $this->connection('engine-handler');
        $this->endpoint('handler-endpoint', $handlerConnection, EndpointMode::Handler);
        $this->endpoint('alpha', $this->connection('engine-main'));

        $run = $this->deploy(['--endpoint' => 'handler-endpoint']);

        self::assertSame(Command::SUCCESS, $run->getStatusCode(), $run->getDisplay());
        self::assertMatchesRegularExpression('/\bhandler-endpoint deployed fake-deployment-1\b/', self::flat($run->getDisplay()));
        self::assertSame([$handlerConnection->getId()->toRfc4122()], array_column($this->engine->deployments, 'connection'));
        self::assertSame(1, $this->engine->calls());
    }

    public function testTheEndpointOptionFailsForAnUnknownEndpointOrOneWithoutConnection(): void
    {
        $endpoint = $this->endpoint('unconnected-endpoint', null);

        $unknown = $this->deploy(['--endpoint' => 'no-such-endpoint']);
        self::assertSame(Command::FAILURE, $unknown->getStatusCode());
        self::assertStringContainsString('Webhook endpoint "no-such-endpoint" not found.', self::flat($unknown->getDisplay()));
        self::assertSame(0, $this->engine->calls());

        $missing = $this->deploy(['--endpoint' => (string) $endpoint->getId()]);
        self::assertSame(Command::FAILURE, $missing->getStatusCode(), $missing->getDisplay());
        $display = self::flat($missing->getDisplay());
        self::assertMatchesRegularExpression('/\bunconnected-endpoint failed: connection_missing - - -/', $display);
        self::assertStringContainsString('1 target(s): 0 deployed, 0 unchanged, 1 failed.', $display);
        self::assertSame(1, $this->engine->calls(ProcessEngineCall::Deploy));
        self::assertSame([], $this->engine->deployments);
    }

    /**
     * @param array<string, mixed> $input
     */
    private function deploy(array $input): CommandTester
    {
        $tester = new CommandTester(new ProcessDeployCommand($this->store->entityManager($this), $this->engine));
        $tester->execute($input, ['interactive' => false]);

        return $tester;
    }

    private function connection(string $name, bool $active = true): ApiConfiguration
    {
        $connection = new ApiConfiguration()
            ->setName($name)
            ->setConfigJson(['type' => 'flowable', 'endpoint_type' => 'rest'])
            ->setActive($active);
        $this->store->connections[(string) $connection->getId()] = $connection;

        return $connection;
    }

    private function endpoint(string $slug, ?ApiConfiguration $flowable, EndpointMode $mode = EndpointMode::Process): WebhookEndpoint
    {
        return $this->store->stored($slug, self::SECRET, null, $mode)->setFlowableConnection($flowable);
    }

    /**
     * The output as one line: the line prefix `!` of note blocks dropped,
     * every run of white space (line breaks, padding, table spacing) one
     * space.
     */
    private static function flat(string $display): string
    {
        return trim((string) preg_replace('/\s+/', ' ', (string) preg_replace('/^\s*!\s?/m', '', $display)));
    }
}
