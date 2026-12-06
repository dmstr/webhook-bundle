<?php

// file generated with AI assistance: Claude Code - 2026-12-05 23:27:24 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\Tests\Integration\Command;

use Dmstr\Webhook\Process\ProcessEngineCall;
use Dmstr\Webhook\Tests\Kernel\TestDatabase;
use Dmstr\Webhook\Tests\Kernel\TestKernel;
use Dmstr\Webhook\Tests\Support\FakeProcessEngine;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * `webhook:process:deploy` in the kernel with the host's fake engine
 * ({@see TestKernel::ENV_FAKE_ENGINE}) against the database (group
 * `database`): the command is wired to the engine port, finds an endpoint
 * through Doctrine, reads the shipped BPMN and reports the reason category
 * of a failed target. Its behaviour per target is covered without kernel by
 * {@see \Dmstr\Webhook\Tests\Unit\Command\ProcessDeployCommandTest}.
 *
 * Endpoints carry the slug prefix {@see PREFIX} and are removed by SQL
 * ({@see TestDatabase::removeEndpoints()}).
 */
#[Group('database')]
final class ProcessDeployCommandDatabaseTest extends KernelTestCase
{
    private const string PREFIX = 'test-process-deploy-';
    private const string SECRET = 'deploy-secret-0123456789abcdefghijklmnop';

    protected function setUp(): void
    {
        self::cleanUp();
    }

    protected function tearDown(): void
    {
        self::cleanUp();
        parent::tearDown();
    }

    public function testTheCommandDeploysThroughTheHostsEnginePort(): void
    {
        $slug = self::PREFIX.'unconnected';
        $application = new Application(self::bootKernel(['environment' => TestKernel::ENV_FAKE_ENGINE]));
        /** @var FakeProcessEngine $engine */
        $engine = self::getContainer()->get(FakeProcessEngine::class);

        $create = self::execute($application, 'webhook:endpoint:create', ['slug' => $slug, '--mode' => 'process', '--secret' => self::SECRET]);
        self::assertSame(Command::SUCCESS, $create->getStatusCode(), $create->getDisplay());

        $unknown = self::execute($application, 'webhook:process:deploy', ['--endpoint' => self::PREFIX.'unknown']);
        self::assertSame(Command::FAILURE, $unknown->getStatusCode());
        self::assertSame(0, $engine->calls());

        // The endpoint has no Flowable connection: the port refuses the
        // target with its category, after the command read the resource.
        $deploy = self::execute($application, 'webhook:process:deploy', ['--endpoint' => $slug]);
        self::assertSame(Command::FAILURE, $deploy->getStatusCode(), $deploy->getDisplay());
        self::assertMatchesRegularExpression('/\b'.preg_quote($slug, '/').'\s+failed: connection_missing\b/', $deploy->getDisplay());
        self::assertSame(1, $engine->calls(ProcessEngineCall::Deploy));
        self::assertSame([], $engine->deployments);
    }

    /**
     * @param array<string, mixed> $input
     */
    private static function execute(Application $application, string $name, array $input): CommandTester
    {
        $tester = new CommandTester($application->find($name));
        $tester->execute($input, ['interactive' => false]);

        return $tester;
    }

    private static function cleanUp(): void
    {
        static::ensureKernelShutdown();
        $kernel = static::bootKernel(['environment' => TestKernel::ENV_FAKE_ENGINE]);
        TestDatabase::migrate($kernel);
        TestDatabase::removeEndpoints(TestDatabase::connection($kernel), self::PREFIX);
        static::ensureKernelShutdown();
    }
}
