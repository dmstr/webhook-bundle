<?php

// file generated with AI assistance: Claude Code - 2026-12-05 23:58:00 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\Tests\Unit\Process\Start;

use Dmstr\Webhook\Process\ProcessEngineFailure;
use Dmstr\Webhook\Process\Start\ProcessStartFailedException;
use Dmstr\Webhook\Process\Start\ProcessStartFailure;
use Dmstr\Webhook\Process\Start\ProcessStartVariables;
use Dmstr\Webhook\Process\Start\StartProcess;
use Dmstr\Webhook\Process\Start\UnrecoverableProcessStartException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Messenger\Exception\UnrecoverableExceptionInterface;

/**
 * The value objects of the process start: the message (the event id only),
 * the failure categories with their retry decision, the exception that
 * carries nothing but its category, and the exact set of start variables.
 */
final class ProcessStartValuesTest extends TestCase
{
    private const string EVENT_ID = '0193a5b0-0000-7000-8000-000000000001';
    private const string ENDPOINT_ID = '0193a5b0-0000-7000-8000-000000000002';

    public function testTheMessageCarriesTheEventIdOnly(): void
    {
        $message = new StartProcess(self::EVENT_ID);

        self::assertSame(['eventId' => self::EVENT_ID], get_object_vars($message));
        // Serialisable for a durable transport, and back.
        self::assertEquals($message, unserialize(serialize($message)));
    }

    /** @return iterable<string, array{string, bool}> */
    public static function categories(): iterable
    {
        foreach (ProcessEngineFailure::cases() as $failure) {
            yield $failure->value => [$failure->value, \in_array($failure, [ProcessEngineFailure::EngineUnreachable, ProcessEngineFailure::EngineError], true)];
        }
        yield ProcessStartFailure::ROUTE_MISSING => [ProcessStartFailure::ROUTE_MISSING, false];
        yield ProcessStartFailure::ENDPOINT_NOT_PROCESS => [ProcessStartFailure::ENDPOINT_NOT_PROCESS, false];
        yield ProcessStartFailure::START_FAILED => [ProcessStartFailure::START_FAILED, true];
    }

    #[DataProvider('categories')]
    public function testEachCategoryIsEitherRetriedOrGivenUpAtOnce(string $category, bool $retryable): void
    {
        $exception = ProcessStartFailedException::of($category);

        self::assertSame($retryable, ProcessStartFailure::isRetryable($category));
        self::assertSame($retryable, $exception->isRetryable());
        self::assertSame(!$retryable, $exception instanceof UnrecoverableExceptionInterface);
        self::assertSame(!$retryable, $exception instanceof UnrecoverableProcessStartException);
        self::assertSame($category, $exception->category);
        self::assertSame(\sprintf(ProcessStartFailedException::MESSAGE, $category), $exception->getMessage());
        self::assertSame('Process start failed: '.$category.'.', $exception->getMessage());
        self::assertNull($exception->getPrevious());
        self::assertSame(0, $exception->getCode());
    }

    public function testEveryEngineFailureHasADecision(): void
    {
        $retried = array_values(array_filter(
            array_map(static fn (ProcessEngineFailure $failure): string => $failure->value, ProcessEngineFailure::cases()),
            ProcessStartFailure::isRetryable(...),
        ));

        self::assertSame([ProcessEngineFailure::EngineError->value, ProcessEngineFailure::EngineUnreachable->value], $retried);
    }

    public function testTheVariablesAreExactlyTheAllowedSet(): void
    {
        $variables = ProcessStartVariables::of(self::EVENT_ID, self::ENDPOINT_ID, [
            'project_kind' => 'project',
            'project_id' => '101',
            'target_kind' => 'merge_request',
            'target_id' => '12',
            'note_kind' => 'note',
            'note_id' => '5001',
            'discussion_kind' => null,
            'discussion_id' => null,
            'status' => 'routed',
            'payload' => '{"note":"free text"}',
        ], 'agent-example', [
            'channel' => 'gitlab',
            'priority' => 3,
            'urgent' => true,
            'weight' => 1.5,
        ]);

        self::assertSame([
            'channel' => 'gitlab',
            'priority' => 3,
            'urgent' => true,
            'weight' => 1.5,
            'webhookEventId' => self::EVENT_ID,
            'webhookEndpointId' => self::ENDPOINT_ID,
            'webhookProjectKind' => 'project',
            'webhookProjectId' => '101',
            'webhookTargetKind' => 'merge_request',
            'webhookTargetId' => '12',
            'webhookNoteKind' => 'note',
            'webhookNoteId' => '5001',
            'webhookAgent' => 'agent-example',
        ], $variables);
    }

    public function testTheBundlesOwnNamesWinOverRouteVariables(): void
    {
        $route = [];
        foreach (ProcessStartVariables::reservedNames() as $name) {
            $route[$name] = 'from-the-route';
        }

        $variables = ProcessStartVariables::of(self::EVENT_ID, self::ENDPOINT_ID, [], null, $route);

        self::assertSame([
            ProcessStartVariables::EVENT_ID => self::EVENT_ID,
            ProcessStartVariables::ENDPOINT_ID => self::ENDPOINT_ID,
        ], $variables);
    }

    public function testOnlyNamedScalarRouteVariablesAreKept(): void
    {
        $variables = ProcessStartVariables::of(self::EVENT_ID, self::ENDPOINT_ID, [], '', [
            0 => 'positional',
            '' => 'empty name',
            'list' => ['a', 'b'],
            'object' => new \stdClass(),
            'null' => null,
            'kept' => 'yes',
        ]);

        self::assertSame([
            'kept' => 'yes',
            ProcessStartVariables::EVENT_ID => self::EVENT_ID,
            ProcessStartVariables::ENDPOINT_ID => self::ENDPOINT_ID,
        ], $variables);
    }

    public function testAReferenceIsSetOnlyAsAPair(): void
    {
        $variables = ProcessStartVariables::of(self::EVENT_ID, self::ENDPOINT_ID, [
            'project_kind' => 'project',
            'project_id' => null,
            'target_kind' => null,
            'target_id' => '12',
            'note_kind' => '',
            'note_id' => '1',
            'discussion_kind' => 'discussion',
            'discussion_id' => 'abc',
        ], null, []);

        self::assertSame([
            ProcessStartVariables::EVENT_ID => self::EVENT_ID,
            ProcessStartVariables::ENDPOINT_ID => self::ENDPOINT_ID,
            'webhookDiscussionKind' => 'discussion',
            'webhookDiscussionId' => 'abc',
        ], $variables);
    }

    public function testTheReservedNamesAreTheBundlesNames(): void
    {
        self::assertSame([
            'webhookEventId',
            'webhookEndpointId',
            'webhookAgent',
            'webhookProjectKind',
            'webhookProjectId',
            'webhookTargetKind',
            'webhookTargetId',
            'webhookNoteKind',
            'webhookNoteId',
            'webhookDiscussionKind',
            'webhookDiscussionId',
        ], ProcessStartVariables::reservedNames());
    }
}
