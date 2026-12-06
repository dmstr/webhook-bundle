<?php

// file generated with AI assistance: Claude Code - 2026-12-06 00:10:00 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\Tests\Integration\Process;

use Dmstr\Webhook\Entity\WebhookEvent;
use Dmstr\Webhook\Process\ProcessEngineFailure;
use Dmstr\Webhook\Process\Start\StartProcess;
use Dmstr\Webhook\Process\Start\UnrecoverableProcessStartException;
use Dmstr\Webhook\Tests\Kernel\TestDatabase;
use Dmstr\Webhook\Tests\Kernel\TestKernel;
use Dmstr\Webhook\Tests\Support\TransportDrain;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Uid\Uuid;

/**
 * The process start in a host without process engine and without
 * MonologBundle ({@see TestKernel::ENV_MINIMAL}, group `database`, CI only):
 * the handler and the failure listener are wired, the start fails at once
 * with `engine_port_missing`, and the routed event ends `failed` with that
 * reason.
 */
#[Group('database')]
final class ProcessStartWithoutEngineDatabaseTest extends KernelTestCase
{
    private const string PREFIX = 'test-start-minimal-';
    private const string SECRET = 'minimal-secret-0123456789abcdefghijklmnop';

    protected function setUp(): void
    {
        self::cleanUp();
    }

    protected function tearDown(): void
    {
        self::cleanUp();
        parent::tearDown();
    }

    public function testARoutedEventFailsWithEnginePortMissing(): void
    {
        $kernel = self::bootKernel(['environment' => TestKernel::ENV_MINIMAL]);
        $application = new Application($kernel);
        $dbal = TestDatabase::connection($kernel);
        $slug = self::PREFIX.'endpoint';
        foreach ([
            ['webhook:endpoint:create', ['slug' => $slug, '--mode' => 'process', '--secret' => self::SECRET]],
            ['webhook:route:create', ['name' => 'all', '--endpoint' => $slug, '--process-definition-key' => 'answer-mention']],
        ] as [$name, $input]) {
            $tester = new CommandTester($application->find($name));
            $tester->execute($input, ['interactive' => false]);
            self::assertSame(Command::SUCCESS, $tester->getStatusCode(), $tester->getDisplay());
        }
        $routeId = $dbal->fetchOne('SELECT r.id FROM webhook_route r JOIN webhook_endpoint e ON e.id = r.endpoint_id WHERE e.slug = ?', [$slug]);
        self::assertNotFalse($routeId);
        $eventId = TestDatabase::insertEvent($dbal, TestDatabase::endpointId($dbal, $slug), 'minimal-'.bin2hex(random_bytes(4)));
        $dbal->update(WebhookEvent::TABLE, [
            'status' => WebhookEvent::STATUS_ROUTED,
            'route' => TestDatabase::uuid($dbal, $routeId),
        ], ['id' => Uuid::fromString($eventId)], ['id' => 'uuid']);

        $bus = self::getContainer()->get('messenger.default_bus');
        self::assertInstanceOf(MessageBusInterface::class, $bus);
        $bus->dispatch(new StartProcess($eventId));
        $drain = new TransportDrain(self::getContainer());
        self::assertSame([$eventId], $drain->sentEventIds());
        self::assertSame(1, $drain->run());

        self::assertCount(1, $drain->failures);
        self::assertFalse($drain->failures[0]['willRetry']);
        $throwable = $drain->failures[0]['throwable'];
        self::assertInstanceOf(HandlerFailedException::class, $throwable);
        self::assertInstanceOf(UnrecoverableProcessStartException::class, $throwable->getPrevious());
        $row = $dbal->fetchAssociative('SELECT status, reason, process_instance_id FROM webhook_event WHERE id = ?', [Uuid::fromString($eventId)], ['uuid']);
        self::assertSame([
            'status' => WebhookEvent::STATUS_FAILED,
            'reason' => ProcessEngineFailure::EnginePortMissing->value,
            'process_instance_id' => null,
        ], $row);
    }

    private static function cleanUp(): void
    {
        static::ensureKernelShutdown();
        $kernel = static::bootKernel(['environment' => TestKernel::ENV_MINIMAL]);
        TestDatabase::migrate($kernel);
        TestDatabase::removeEndpoints(TestDatabase::connection($kernel), self::PREFIX);
        static::ensureKernelShutdown();
    }
}
