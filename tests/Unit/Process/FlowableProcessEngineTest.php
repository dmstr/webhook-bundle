<?php

// file generated with AI assistance: Claude Code - 2026-12-05 23:08:54 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\Tests\Unit\Process;

use Dmstr\ApiConfiguration\Entity\ApiConfiguration;
use Dmstr\ApiConfiguration\Security\SecretEncryptionException;
use Dmstr\Flowable\Client\FlowableClientInterface;
use Dmstr\Flowable\Exception\FlowableApiException;
use Dmstr\Webhook\Process\Flowable\FlowableProcessEngine;
use Dmstr\Webhook\Process\ProcessEngineCall;
use Dmstr\Webhook\Process\ProcessEngineException;
use Dmstr\Webhook\Process\ProcessEngineFailure;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;

/**
 * The Flowable implementation of the process engine port against a stubbed
 * {@see FlowableClientInterface} and a stand-in for the client locator, no
 * engine: the own connection checks before the locator, the reason category
 * of every failure of the locator and the engine (no engine text, no
 * previous exception), the start payload with only the caller's variables,
 * the instance search over runtime and history with the variables on the
 * conservative path, and the deploy comparison. No kernel, no database.
 */
final class FlowableProcessEngineTest extends TestCase
{
    private const string KEY = 'webhook-answer';
    private const string RESOURCE = 'webhook-answer.bpmn20.xml';
    private const string XML = '<definitions id="a"/>';
    private const string BUSINESS_KEY = 'gitlab:note:4711';
    private const string ENGINE_TEXT = 'engine-text-must-not-travel';

    /** @var list<array{string, list<mixed>}> client calls: method and arguments */
    private array $requests = [];

    /** @var list<string> the selectors the locator stand-in was asked for */
    private array $resolved = [];

    /** @var array<string, mixed> answer per client method: a value, a \Throwable to throw, or a \Closure called with the arguments */
    private array $answers = [];

    private ?\Throwable $resolveFailure = null;

    protected function setUp(): void
    {
        $this->requests = [];
        $this->resolved = [];
        $this->answers = [];
        $this->resolveFailure = null;
    }

    /**
     * @return iterable<string, array{?ApiConfiguration, ProcessEngineFailure}>
     */
    public static function unusableConnections(): iterable
    {
        yield 'no connection' => [null, ProcessEngineFailure::ConnectionMissing];
        yield 'another type' => [self::connection('gitlab'), ProcessEngineFailure::ConnectionWrongType];
        yield 'inactive' => [self::connection(active: false), ProcessEngineFailure::ConnectionInactive];
    }

    /**
     * @return iterable<string, array{ProcessEngineCall, ?ApiConfiguration, ProcessEngineFailure}>
     */
    public static function unusableConnectionsPerCall(): iterable
    {
        foreach (ProcessEngineCall::cases() as $call) {
            foreach (self::unusableConnections() as $name => [$connection, $failure]) {
                yield $call->value.', '.$name => [$call, $connection, $failure];
            }
        }
    }

    #[DataProvider('unusableConnectionsPerCall')]
    public function testTheConnectionIsCheckedBeforeTheLocator(ProcessEngineCall $call, ?ApiConfiguration $connection, ProcessEngineFailure $failure): void
    {
        $this->assertFailure($call, $failure, fn () => $this->invoke($call, $connection));
        self::assertSame([], $this->resolved);
        self::assertSame([], $this->requests);
    }

    public function testTheLocatorIsAskedWithTheFullUuidOfTheConnection(): void
    {
        $connection = self::connection();
        $this->answers['startProcessInstance'] = ['id' => 'instance-1'];

        self::assertSame('instance-1', $this->engine()->start($connection, self::KEY, self::BUSINESS_KEY, []));
        self::assertSame([$connection->getId()->toRfc4122()], $this->resolved);
    }

    /**
     * @return iterable<string, array{\Throwable, ProcessEngineFailure}>
     */
    public static function locatorFailures(): iterable
    {
        yield 'secret not decryptable' => [new SecretEncryptionException('Cannot decrypt '.self::ENGINE_TEXT), ProcessEngineFailure::SecretUnreadable];
        yield 'configuration without base_url' => [new BadRequestHttpException('Flowable API configuration is missing base_url or auth_type. '.self::ENGINE_TEXT), ProcessEngineFailure::ConnectionInvalid];
    }

    #[DataProvider('locatorFailures')]
    public function testFailuresOfTheLocator(\Throwable $thrown, ProcessEngineFailure $failure): void
    {
        $this->resolveFailure = $thrown;

        foreach (ProcessEngineCall::cases() as $call) {
            $this->assertFailure($call, $failure, fn () => $this->invoke($call, self::connection()));
        }
        self::assertSame([], $this->requests);
    }

    /**
     * @return iterable<string, array{ProcessEngineCall, \Throwable, ProcessEngineFailure}>
     */
    public static function engineFailures(): iterable
    {
        $statuses = [
            'not found' => 404,
            'rejected' => 422,
            'backend error' => 502,
            'unreachable' => 504,
            'other status' => 500,
        ];
        $expected = [
            // A rejected start asks for the definitions of the key; the stub
            // lists none by default ({@see self::testARejectedStartAsksWhetherTheDefinitionExists()}).
            ProcessEngineCall::Start->value => [404 => ProcessEngineFailure::DefinitionNotDeployed, 422 => ProcessEngineFailure::DefinitionNotDeployed, 502 => ProcessEngineFailure::EngineError, 504 => ProcessEngineFailure::EngineUnreachable, 500 => ProcessEngineFailure::EngineError],
            ProcessEngineCall::FindInstances->value => [404 => ProcessEngineFailure::EngineError, 422 => ProcessEngineFailure::EngineRejected, 502 => ProcessEngineFailure::EngineError, 504 => ProcessEngineFailure::EngineUnreachable, 500 => ProcessEngineFailure::EngineError],
            ProcessEngineCall::Deploy->value => [404 => ProcessEngineFailure::EngineError, 422 => ProcessEngineFailure::EngineRejected, 502 => ProcessEngineFailure::EngineError, 504 => ProcessEngineFailure::EngineUnreachable, 500 => ProcessEngineFailure::EngineError],
        ];
        foreach (ProcessEngineCall::cases() as $call) {
            foreach ($statuses as $name => $status) {
                // Messages before flowable-bundle 0.14.0 carried the engine or
                // transport text; the mapping must never pass any of it on.
                yield $call->value.', '.$name => [$call, new FlowableApiException($status, 'Flowable said: '.self::ENGINE_TEXT), $expected[$call->value][$status]];
            }
            yield $call->value.', invalid id from engine data' => [$call, new BadRequestHttpException('Invalid Flowable id '.self::ENGINE_TEXT), ProcessEngineFailure::EngineError];
            yield $call->value.', other exception' => [$call, new \RuntimeException(self::ENGINE_TEXT), ProcessEngineFailure::EngineError];
        }
    }

    #[DataProvider('engineFailures')]
    public function testFailuresOfTheEngine(ProcessEngineCall $call, \Throwable $thrown, ProcessEngineFailure $failure): void
    {
        // The first request of each call fails.
        $method = match ($call) {
            ProcessEngineCall::Deploy => 'listProcessDefinitions',
            ProcessEngineCall::Start => 'startProcessInstance',
            ProcessEngineCall::FindInstances => 'listProcessInstances',
        };
        $this->answers[$method] = $thrown;

        $this->assertFailure($call, $failure, fn () => $this->invoke($call, self::connection()));
        self::assertSame($method, $this->requests[0][0] ?? null);
    }

    public function testTheStartSendsOnlyTheCallersVariables(): void
    {
        $this->answers['startProcessInstance'] = ['id' => 'instance-7', 'variables' => [['name' => 'other', 'value' => 'x']]];

        $id = $this->engine()->start(self::connection(), self::KEY, self::BUSINESS_KEY, [
            'endpoint' => '0193a1b2-0000-7000-8000-000000000001',
            'small' => 42,
            'large' => 4294967296,
            'ratio' => 0.5,
            'confidential' => false,
        ]);

        self::assertSame('instance-7', $id);
        self::assertSame([['startProcessInstance', [[
            'processDefinitionKey' => self::KEY,
            'businessKey' => self::BUSINESS_KEY,
            'variables' => [
                ['name' => 'endpoint', 'type' => 'string', 'value' => '0193a1b2-0000-7000-8000-000000000001'],
                ['name' => 'small', 'type' => 'integer', 'value' => 42],
                ['name' => 'large', 'type' => 'long', 'value' => 4294967296],
                ['name' => 'ratio', 'type' => 'double', 'value' => 0.5],
                ['name' => 'confidential', 'type' => 'boolean', 'value' => false],
            ],
        ]]]], $this->requests);
    }

    public function testAStartWithoutVariablesSendsAnEmptyList(): void
    {
        $this->answers['startProcessInstance'] = ['id' => 'instance-8'];

        $this->engine()->start(self::connection(), self::KEY, self::BUSINESS_KEY, []);

        self::assertSame([], $this->requests[0][1][0]['variables']);
    }

    /**
     * @return iterable<string, array{array<mixed>}>
     */
    public static function invalidVariables(): iterable
    {
        yield 'array value' => [['list' => ['a']]];
        yield 'null value' => [['nothing' => null]];
        yield 'object value' => [['object' => new \stdClass()]];
        yield 'integer name' => [[0 => 'value']];
    }

    /**
     * @param array<mixed> $variables
     */
    #[DataProvider('invalidVariables')]
    public function testAStartWithANonScalarVariableIsRejectedBeforeAnyRequest(array $variables): void
    {
        try {
            /* @phpstan-ignore argument.type */
            $this->engine()->start(self::connection(), self::KEY, self::BUSINESS_KEY, $variables);
            self::fail('No exception.');
        } catch (\InvalidArgumentException) {
        }
        self::assertSame([], $this->resolved);
        self::assertSame([], $this->requests);
    }

    /**
     * The answer of the definition lookup after a start the engine rejected
     * with 400 (422): a value, or a \Throwable the lookup throws.
     *
     * @return iterable<string, array{mixed, ProcessEngineFailure}>
     */
    public static function definitionLookups(): iterable
    {
        yield 'no definition of the key' => [['data' => []], ProcessEngineFailure::DefinitionNotDeployed];
        yield 'a definition of the key' => [['data' => [['id' => self::KEY.':1:d-1', 'deploymentId' => 'd-1', 'version' => 1]]], ProcessEngineFailure::EngineRejected];
        yield 'an answer without data' => [['total' => 0], ProcessEngineFailure::EngineRejected];
        yield 'the lookup is rejected' => [new FlowableApiException(422, 'Flowable said: '.self::ENGINE_TEXT), ProcessEngineFailure::EngineRejected];
        yield 'the lookup is unreachable' => [new FlowableApiException(504, 'Flowable said: '.self::ENGINE_TEXT), ProcessEngineFailure::EngineRejected];
        yield 'the lookup fails otherwise' => [new \RuntimeException(self::ENGINE_TEXT), ProcessEngineFailure::EngineRejected];
    }

    /**
     * Flowable answers the start of a key without deployed definition with
     * 400 (422 here), not 404; whether the definition exists decides the
     * category, never the message text.
     */
    #[DataProvider('definitionLookups')]
    public function testARejectedStartAsksWhetherTheDefinitionExists(mixed $lookup, ProcessEngineFailure $failure): void
    {
        $this->answers['startProcessInstance'] = new FlowableApiException(422, 'Flowable said: no deployed process definition found with key '.self::ENGINE_TEXT);
        $this->answers['listProcessDefinitions'] = $lookup;

        $this->assertFailure(ProcessEngineCall::Start, $failure, fn () => $this->invoke(ProcessEngineCall::Start, self::connection()));
        self::assertSame(['startProcessInstance', 'listProcessDefinitions'], array_column($this->requests, 0));
        self::assertSame([['key' => self::KEY, 'latest' => 'true', 'size' => 1]], $this->requests[1][1]);
    }

    public function testOnlyARejectedStartAsksForTheDefinition(): void
    {
        foreach ([404 => ProcessEngineFailure::DefinitionNotDeployed, 502 => ProcessEngineFailure::EngineError, 504 => ProcessEngineFailure::EngineUnreachable] as $status => $failure) {
            $this->requests = [];
            $this->answers['startProcessInstance'] = new FlowableApiException($status, 'Flowable said: '.self::ENGINE_TEXT);

            $this->assertFailure(ProcessEngineCall::Start, $failure, fn () => $this->invoke(ProcessEngineCall::Start, self::connection()));
            self::assertSame(['startProcessInstance'], array_column($this->requests, 0), (string) $status);
        }
    }

    public function testAStartAnswerWithoutInstanceIdIsAnEngineError(): void
    {
        $this->answers['startProcessInstance'] = ['businessKey' => self::BUSINESS_KEY];

        $this->assertFailure(ProcessEngineCall::Start, ProcessEngineFailure::EngineError, fn () => $this->invoke(ProcessEngineCall::Start, self::connection()));
    }

    public function testRunningAndFinishedInstancesAreFoundWithTheirVariables(): void
    {
        $this->answers['listProcessInstances'] = ['data' => [
            // Running, the engine returned its variables inline.
            ['id' => 'running', 'businessKey' => self::BUSINESS_KEY, 'ended' => false, 'variables' => [['name' => 'endpoint', 'type' => 'string', 'value' => 'endpoint-a', 'scope' => 'global']]],
        ], 'total' => 1];
        $this->answers['listHistoricProcessInstances'] = ['data' => [
            // The same instance in the history, without inline variables.
            ['id' => 'running', 'businessKey' => self::BUSINESS_KEY, 'endTime' => null, 'variables' => []],
            // Finished; the engine ignored includeProcessVariables.
            ['id' => 'finished', 'businessKey' => self::BUSINESS_KEY, 'endTime' => '2026-12-05T10:00:00.000+00:00', 'variables' => []],
            // Another business key: the engine ignored the filter.
            ['id' => 'foreign', 'businessKey' => 'gitlab:note:1', 'endTime' => null, 'variables' => []],
        ], 'total' => 3];
        $this->answers['listHistoricVariables'] = static fn (array $query): array => 'finished' === $query['processInstanceId']
            ? ['data' => [['id' => 'v1', 'processInstanceId' => 'finished', 'variable' => ['name' => 'endpoint', 'type' => 'string', 'value' => 'endpoint-b', 'scope' => 'global']]]]
            : ['data' => []];

        $instances = $this->engine()->findInstances(self::connection(), self::KEY, self::BUSINESS_KEY);

        self::assertCount(2, $instances);
        [$running, $finished] = $instances;
        self::assertSame(['running', self::BUSINESS_KEY, false, ['endpoint' => 'endpoint-a']], [$running->id, $running->businessKey, $running->finished, $running->variables]);
        self::assertSame(['finished', self::BUSINESS_KEY, true, ['endpoint' => 'endpoint-b']], [$finished->id, $finished->businessKey, $finished->finished, $finished->variables]);
        self::assertSame('endpoint-b', $finished->variable('endpoint'));
        self::assertNull($finished->variable('missing'));

        $query = ['processDefinitionKey' => self::KEY, 'businessKey' => self::BUSINESS_KEY, 'includeProcessVariables' => 'true', 'size' => 100];
        self::assertSame([
            ['listProcessInstances', [$query]],
            ['listHistoricProcessInstances', [$query]],
            // Only the instance without inline variables.
            ['listHistoricVariables', [['processInstanceId' => 'finished', 'excludeTaskVariables' => 'true', 'size' => 100]]],
        ], $this->requests);
    }

    public function testInstancesOnlyInTheHistoryOrOnlyAtRuntimeAreFound(): void
    {
        $this->answers['listProcessInstances'] = ['data' => [
            ['id' => 'not-yet-in-history', 'businessKey' => self::BUSINESS_KEY, 'ended' => false, 'variables' => []],
        ]];
        $this->answers['listHistoricProcessInstances'] = ['data' => [
            ['id' => 'history-only', 'businessKey' => self::BUSINESS_KEY, 'endTime' => '2026-12-05T10:00:00.000+00:00', 'variables' => [['name' => 'endpoint', 'value' => 'endpoint-c']]],
        ]];
        $this->answers['listHistoricVariables'] = ['data' => [['variable' => ['name' => 'endpoint', 'value' => 'endpoint-d']]]];

        $instances = $this->engine()->findInstances(self::connection(), self::KEY, self::BUSINESS_KEY);

        self::assertSame(
            [['not-yet-in-history', false, ['endpoint' => 'endpoint-d']], ['history-only', true, ['endpoint' => 'endpoint-c']]],
            array_map(static fn ($instance): array => [$instance->id, $instance->finished, $instance->variables], $instances),
        );
    }

    public function testNoInstanceIsAnEmptyList(): void
    {
        self::assertSame([], $this->engine()->findInstances(self::connection(), self::KEY, self::BUSINESS_KEY));
        self::assertSame(['listProcessInstances', 'listHistoricProcessInstances'], array_column($this->requests, 0));
    }

    public function testUnchangedContentIsNotDeployedAgain(): void
    {
        $this->answers['listProcessDefinitions'] = ['data' => [['id' => self::KEY.':3:d-3', 'key' => self::KEY, 'version' => 3, 'deploymentId' => 'd-3']]];
        $this->answers['getDeploymentResource'] = self::XML;

        $deployment = $this->engine()->deploy(self::connection(), self::RESOURCE, self::XML, self::KEY);

        self::assertFalse($deployment->deployed);
        self::assertSame(['d-3', self::KEY.':3:d-3', 3], [$deployment->deploymentId, $deployment->definitionId, $deployment->definitionVersion]);
        self::assertSame([
            ['listProcessDefinitions', [['key' => self::KEY, 'latest' => 'true', 'size' => 1]]],
            ['getDeploymentResource', ['d-3', self::RESOURCE]],
        ], $this->requests);
    }

    /**
     * @return iterable<string, array{array<string, mixed>, ?string}>
     */
    public static function changedDeployments(): iterable
    {
        $latest = ['data' => [['id' => self::KEY.':3:d-3', 'key' => self::KEY, 'version' => 3, 'deploymentId' => 'd-3']]];

        yield 'changed content' => [$latest, '<definitions id="b"/>'];
        yield 'the latest deployment has no resource of that name' => [$latest, null];
        yield 'no definition of the key yet' => [['data' => [], 'total' => 0], null];
    }

    /**
     * @param array<string, mixed> $latest
     */
    #[DataProvider('changedDeployments')]
    public function testChangedContentIsDeployed(array $latest, ?string $deployedContent): void
    {
        $this->answers['listProcessDefinitions'] = static fn (array $query): array => isset($query['latest'])
            ? $latest
            : ['data' => [['id' => self::KEY.':4:d-4', 'key' => self::KEY, 'version' => 4, 'deploymentId' => 'd-4']]];
        $this->answers['getDeploymentResource'] = $deployedContent;
        $this->answers['createDeployment'] = ['id' => 'd-4', 'name' => self::RESOURCE];

        $deployment = $this->engine()->deploy(self::connection(), self::RESOURCE, self::XML, self::KEY);

        self::assertTrue($deployment->deployed);
        self::assertSame(['d-4', self::KEY.':4:d-4', 4], [$deployment->deploymentId, $deployment->definitionId, $deployment->definitionVersion]);
        self::assertContains(['createDeployment', [self::RESOURCE, self::XML, ['deployment-name' => self::RESOURCE]]], $this->requests);
        self::assertSame(['listProcessDefinitions', [['deploymentId' => 'd-4', 'key' => self::KEY]]], $this->requests[array_key_last($this->requests)]);
    }

    public function testADeploymentAnswerWithoutIdIsAnEngineError(): void
    {
        $this->answers['createDeployment'] = [];

        $this->assertFailure(ProcessEngineCall::Deploy, ProcessEngineFailure::EngineError, fn () => $this->invoke(ProcessEngineCall::Deploy, self::connection()));
    }

    private function invoke(ProcessEngineCall $call, ?ApiConfiguration $connection): mixed
    {
        $engine = $this->engine();

        return match ($call) {
            ProcessEngineCall::Deploy => $engine->deploy($connection, self::RESOURCE, self::XML, self::KEY),
            ProcessEngineCall::Start => $engine->start($connection, self::KEY, self::BUSINESS_KEY, ['endpoint' => 'endpoint-a']),
            ProcessEngineCall::FindInstances => $engine->findInstances($connection, self::KEY, self::BUSINESS_KEY),
        };
    }

    /**
     * @param \Closure(): mixed $run
     */
    private function assertFailure(ProcessEngineCall $call, ProcessEngineFailure $failure, \Closure $run): void
    {
        try {
            $run();
            self::fail('No exception.');
        } catch (ProcessEngineException $e) {
            self::assertSame($failure, $e->reason);
            self::assertSame($call, $e->call);
            self::assertSame(\sprintf('Process engine call "%s" failed: %s.', $call->value, $failure->value), $e->getMessage());
            self::assertNull($e->getPrevious());
            self::assertStringNotContainsString(self::ENGINE_TEXT, $e->getMessage());
        }
    }

    private function engine(): FlowableProcessEngine
    {
        $client = $this->createStub(FlowableClientInterface::class);
        $defaults = [
            'listProcessDefinitions' => ['data' => []],
            'getDeploymentResource' => null,
            'createDeployment' => ['id' => 'd-1'],
            'startProcessInstance' => ['id' => 'instance-1'],
            'listProcessInstances' => ['data' => []],
            'listHistoricProcessInstances' => ['data' => []],
            'listHistoricVariables' => ['data' => []],
        ];
        foreach ($defaults as $method => $default) {
            $client->method($method)->willReturnCallback(function (mixed ...$arguments) use ($method, $default): mixed {
                $this->requests[] = [$method, $arguments];
                $answer = \array_key_exists($method, $this->answers) ? $this->answers[$method] : $default;
                if ($answer instanceof \Throwable) {
                    throw $answer;
                }

                return $answer instanceof \Closure ? $answer(...$arguments) : $answer;
            });
        }

        return new FlowableProcessEngine(function (string $selector) use ($client): FlowableClientInterface {
            $this->resolved[] = $selector;
            if (null !== $this->resolveFailure) {
                throw $this->resolveFailure;
            }

            return $client;
        });
    }

    private static function connection(string $type = FlowableProcessEngine::CONNECTION_TYPE, bool $active = true): ApiConfiguration
    {
        return new ApiConfiguration()
            ->setName('engine')
            ->setConfigJson(['type' => $type, 'endpoint_type' => 'rest', 'base_url' => 'https://flowable.example.com', 'auth_type' => 'basic'])
            ->setActive($active);
    }
}
