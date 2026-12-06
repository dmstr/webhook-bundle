<?php

// file generated with AI assistance: Claude Code - 2026-12-05 23:08:54 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\Tests\Unit\Process;

use Dmstr\ApiConfiguration\Entity\ApiConfiguration;
use Dmstr\Webhook\Process\MissingProcessEngine;
use Dmstr\Webhook\Process\ProcessEngineCall;
use Dmstr\Webhook\Process\ProcessEngineException;
use Dmstr\Webhook\Process\ProcessEngineFailure;
use PHPUnit\Framework\TestCase;

/**
 * The public names of the process engine port (reason categories and
 * calls), the message of its exception, and the implementation of a kernel
 * without engine. No kernel, no database.
 */
final class ProcessEnginePortTest extends TestCase
{
    public function testTheReasonCategoriesArePublicApi(): void
    {
        self::assertSame([
            'connection_missing',
            'connection_wrong_type',
            'connection_inactive',
            'connection_invalid',
            'secret_unreadable',
            'engine_port_missing',
            'definition_not_deployed',
            'engine_rejected',
            'engine_error',
            'engine_unreachable',
        ], array_map(static fn (ProcessEngineFailure $failure): string => $failure->value, ProcessEngineFailure::cases()));
        self::assertSame(['deploy', 'start', 'find_instances'], array_map(static fn (ProcessEngineCall $call): string => $call->value, ProcessEngineCall::cases()));
    }

    public function testTheExceptionCarriesOnlyTheCategoryAndTheCall(): void
    {
        $exception = ProcessEngineException::of(ProcessEngineFailure::EngineUnreachable, ProcessEngineCall::Start);

        self::assertSame(ProcessEngineFailure::EngineUnreachable, $exception->reason);
        self::assertSame(ProcessEngineCall::Start, $exception->call);
        self::assertSame('Process engine call "start" failed: engine_unreachable.', $exception->getMessage());
        self::assertNull($exception->getPrevious());
        self::assertSame(0, $exception->getCode());
    }

    public function testEveryCallOfTheMissingEngineFailsWithEnginePortMissing(): void
    {
        $engine = new MissingProcessEngine();
        $connection = new ApiConfiguration()->setConfigJson(['type' => 'flowable', 'endpoint_type' => 'rest']);
        $calls = [
            ProcessEngineCall::Deploy->value => static fn () => $engine->deploy($connection, 'answer.bpmn20.xml', '<definitions/>', 'answer'),
            ProcessEngineCall::Start->value => static fn () => $engine->start($connection, 'answer', 'key', []),
            ProcessEngineCall::FindInstances->value => static fn () => $engine->findInstances(null, 'answer', 'key'),
        ];

        foreach ($calls as $call => $run) {
            try {
                $run();
                self::fail('No exception for '.$call);
            } catch (ProcessEngineException $e) {
                self::assertSame(ProcessEngineFailure::EnginePortMissing, $e->reason, $call);
                self::assertSame($call, $e->call->value);
            }
        }
    }
}
