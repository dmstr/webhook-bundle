<?php

// file generated with AI assistance: Claude Code - 2026-12-05 23:08:54 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\Tests\Unit\Process;

use Dmstr\ApiConfiguration\Entity\ApiConfiguration;
use Dmstr\Webhook\Process\ProcessEngineCall;
use Dmstr\Webhook\Process\ProcessEngineException;
use Dmstr\Webhook\Process\ProcessEngineFailure;
use Dmstr\Webhook\Tests\Support\FakeProcessEngine;
use PHPUnit\Framework\TestCase;

/**
 * The behaviours of the test-only {@see FakeProcessEngine} that the tests of
 * the process start rely on: call counters, configured failures, the crash
 * after a start, deterministic ids, the search by business key with
 * variables, the deploy comparison and the connection checks. No kernel, no
 * database.
 */
final class FakeProcessEngineTest extends TestCase
{
    private const string KEY = 'webhook-answer';
    private const string BUSINESS_KEY = 'gitlab:note:4711';

    public function testCallsAreCountedAndIdsAreDeterministic(): void
    {
        $engine = new FakeProcessEngine();
        $connection = self::connection();
        self::assertSame(0, $engine->calls());

        self::assertSame('fake-instance-1', $engine->start($connection, self::KEY, self::BUSINESS_KEY, ['endpoint' => 'a']));
        self::assertSame('fake-instance-2', $engine->start($connection, self::KEY, self::BUSINESS_KEY, ['endpoint' => 'b']));
        $engine->findInstances($connection, self::KEY, self::BUSINESS_KEY);

        self::assertSame(3, $engine->calls());
        self::assertSame(2, $engine->calls(ProcessEngineCall::Start));
        self::assertSame(1, $engine->calls(ProcessEngineCall::FindInstances));
        self::assertSame(0, $engine->calls(ProcessEngineCall::Deploy));
        self::assertSame(['fake-instance-1', 'fake-instance-2'], array_column($engine->starts, 'instanceId'));
        self::assertSame([['endpoint' => 'a'], ['endpoint' => 'b']], array_column($engine->starts, 'variables'));
    }

    public function testInstancesAreFoundByBusinessKeyWithTheirVariablesRunningAndFinished(): void
    {
        $engine = new FakeProcessEngine();
        $connection = self::connection();
        $first = $engine->start($connection, self::KEY, self::BUSINESS_KEY, ['endpoint' => 'a']);
        $second = $engine->start($connection, self::KEY, self::BUSINESS_KEY, ['endpoint' => 'b']);
        $engine->start($connection, self::KEY, 'gitlab:note:1', ['endpoint' => 'a']);
        $engine->start($connection, 'other-process', self::BUSINESS_KEY, ['endpoint' => 'a']);
        $engine->start(self::connection(), self::KEY, self::BUSINESS_KEY, ['endpoint' => 'a']);
        $engine->finish($first);

        $found = $engine->findInstances($connection, self::KEY, self::BUSINESS_KEY);

        self::assertSame(
            [[$first, true, 'a'], [$second, false, 'b']],
            array_map(static fn ($instance): array => [$instance->id, $instance->finished, $instance->variable('endpoint')], $found),
        );
        self::assertCount(5, $engine->instances());
    }

    public function testAFailureIsConfiguredPerCallForeverOrForTheNextCalls(): void
    {
        $engine = new FakeProcessEngine()
            ->failOn(ProcessEngineCall::Start, ProcessEngineFailure::EngineUnreachable, 2)
            ->failOn(ProcessEngineCall::FindInstances, ProcessEngineFailure::EngineError);
        $connection = self::connection();

        foreach ([1, 2] as $attempt) {
            self::assertSame(ProcessEngineFailure::EngineUnreachable, self::failure(static fn () => $engine->start($connection, self::KEY, self::BUSINESS_KEY, [])), (string) $attempt);
        }
        self::assertSame('fake-instance-1', $engine->start($connection, self::KEY, self::BUSINESS_KEY, []));
        foreach ([1, 2, 3] as $attempt) {
            self::assertSame(ProcessEngineFailure::EngineError, self::failure(static fn () => $engine->findInstances($connection, self::KEY, self::BUSINESS_KEY)), (string) $attempt);
        }

        // Failing calls are counted; they created nothing.
        self::assertSame(3, $engine->calls(ProcessEngineCall::Start));
        self::assertSame(3, $engine->calls(ProcessEngineCall::FindInstances));
        self::assertCount(1, $engine->starts);
    }

    public function testACrashAfterTheStartLeavesAnInstanceThatIsFound(): void
    {
        $engine = new FakeProcessEngine()->crashAfterNextStart();
        $connection = self::connection();

        self::assertSame(ProcessEngineFailure::EngineUnreachable, self::failure(static fn () => $engine->start($connection, self::KEY, self::BUSINESS_KEY, ['endpoint' => 'a'])));

        $found = $engine->findInstances($connection, self::KEY, self::BUSINESS_KEY);
        self::assertCount(1, $found);
        self::assertSame(['fake-instance-1', false, 'a'], [$found[0]->id, $found[0]->finished, $found[0]->variable('endpoint')]);
        // Only the next start crashes.
        self::assertSame('fake-instance-2', $engine->start($connection, self::KEY, self::BUSINESS_KEY, ['endpoint' => 'b']));
    }

    public function testACrashCanThrowAnyThrowable(): void
    {
        $engine = new FakeProcessEngine()->crashAfterNextStart(new \RuntimeException('worker killed'));

        try {
            $engine->start(self::connection(), self::KEY, self::BUSINESS_KEY, []);
            self::fail('No exception.');
        } catch (\RuntimeException $e) {
            self::assertSame('worker killed', $e->getMessage());
        }
        self::assertCount(1, $engine->instances());
    }

    public function testUnchangedContentIsNotDeployedAgain(): void
    {
        $engine = new FakeProcessEngine();
        $connection = self::connection();

        $first = $engine->deploy($connection, 'answer.bpmn20.xml', '<a/>', self::KEY);
        $again = $engine->deploy($connection, 'answer.bpmn20.xml', '<a/>', self::KEY);
        $changed = $engine->deploy($connection, 'answer.bpmn20.xml', '<b/>', self::KEY);

        self::assertSame([true, 1], [$first->deployed, $first->definitionVersion]);
        self::assertSame([false, 1, $first->deploymentId, $first->definitionId], [$again->deployed, $again->definitionVersion, $again->deploymentId, $again->definitionId]);
        self::assertSame([true, 2], [$changed->deployed, $changed->definitionVersion]);
        self::assertCount(2, $engine->deployments);
        self::assertSame(3, $engine->calls(ProcessEngineCall::Deploy));
    }

    public function testTheConnectionIsCheckedLikeTheFlowableEngine(): void
    {
        $engine = new FakeProcessEngine();
        $gitlab = new ApiConfiguration()->setConfigJson(['type' => 'gitlab', 'endpoint_type' => 'rest']);

        self::assertSame(ProcessEngineFailure::ConnectionMissing, self::failure(static fn () => $engine->start(null, self::KEY, self::BUSINESS_KEY, [])));
        self::assertSame(ProcessEngineFailure::ConnectionWrongType, self::failure(static fn () => $engine->findInstances($gitlab, self::KEY, self::BUSINESS_KEY)));
        self::assertSame(ProcessEngineFailure::ConnectionInactive, self::failure(static fn () => $engine->deploy(self::connection(false), 'a.bpmn20.xml', '<a/>', self::KEY)));
        self::assertSame([], $engine->instances());

        // Without the check, any connection (or none) will do.
        self::assertSame('fake-instance-1', new FakeProcessEngine(checkConnection: false)->start(null, self::KEY, self::BUSINESS_KEY, []));
    }

    public function testAStartWithANonScalarVariableIsRejected(): void
    {
        $engine = new FakeProcessEngine();

        $this->expectException(\InvalidArgumentException::class);
        /* @phpstan-ignore argument.type */
        $engine->start(self::connection(), self::KEY, self::BUSINESS_KEY, ['list' => ['a']]);
    }

    public function testResetForgetsEverything(): void
    {
        $engine = new FakeProcessEngine()->failOn(ProcessEngineCall::Deploy, ProcessEngineFailure::EngineError);
        $engine->start(self::connection(), self::KEY, self::BUSINESS_KEY, []);

        $engine->reset();

        self::assertSame(0, $engine->calls());
        self::assertSame([], $engine->instances());
        self::assertSame([], $engine->starts);
        self::assertTrue($engine->deploy(self::connection(), 'a.bpmn20.xml', '<a/>', self::KEY)->deployed);
        self::assertSame('fake-instance-1', $engine->start(self::connection(), self::KEY, self::BUSINESS_KEY, []));
    }

    /**
     * @param \Closure(): mixed $run
     */
    private static function failure(\Closure $run): ProcessEngineFailure
    {
        try {
            $run();
        } catch (ProcessEngineException $e) {
            return $e->reason;
        }
        self::fail('No exception.');
    }

    private static function connection(bool $active = true): ApiConfiguration
    {
        return new ApiConfiguration()
            ->setName('engine')
            ->setConfigJson(['type' => 'flowable', 'endpoint_type' => 'rest'])
            ->setActive($active);
    }
}
