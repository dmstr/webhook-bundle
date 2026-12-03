<?php

// file generated with AI assistance: Claude Code - 2026-12-03 23:16:05 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\Tests\Support;

use Dmstr\Webhook\Model\EndpointMode;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * The source-neutral runner of a source's sequences: several fixture
 * deliveries to one endpoint, each with the matrix's secret path segment
 * ({@see FixtureMatrix::$pathSecret}, null for sources without one), then
 * the event rows as `[status, reason]` in order and the hand-over (every
 * row once in the mode `handler`, none in the mode `process`). Every
 * sequence runs in both modes.
 *
 * A test class names its source ({@see self::fixtureMatrix()},
 * {@see self::fixtureSequences()}) and gets the three steps from where it
 * runs: {@see IntakeHarnessSequences} without database,
 * {@see \Dmstr\Webhook\Tests\Integration\Intake\IntakeMatrixDatabaseTestCase}
 * against the database.
 *
 * @phpstan-type Sequence array{endpoint: array<string, mixed>, deliveries: list<array{string, array<string, string|null>}>, process: list<array{string, string|null}>, handler: list<array{string, string|null}>}
 */
trait FixtureSequenceTests
{
    /** The source's fixtures, default endpoint and secret path segment. */
    abstract protected static function fixtureMatrix(): FixtureMatrix;

    /**
     * The source's sequences, e.g. {@see GitlabMatrix::sequences()}.
     *
     * @return iterable<string, array{Sequence}>
     */
    abstract protected static function fixtureSequences(): iterable;

    /** Creates the endpoint (and its routes) of a sequence; its slug. */
    abstract protected function createSequenceEndpoint(IntakeCase $case, EndpointMode $mode): string;

    /**
     * One delivery to the endpoint, hand-over included; the HTTP status.
     *
     * @param array<string, string> $headers
     */
    abstract protected function deliverInSequence(string $slug, array $headers, string $body, ?string $pathSecret): int;

    /**
     * The event rows of the endpoint as `[status, reason]`, oldest first.
     *
     * @return list<array{string, string|null}>
     */
    abstract protected function sequenceEvents(string $slug): array;

    /**
     * @return iterable<string, array{Sequence, EndpointMode}>
     */
    public static function sequences(): iterable
    {
        foreach (static::fixtureSequences() as $name => [$sequence]) {
            yield $name.' [process]' => [$sequence, EndpointMode::Process];
            yield $name.' [handler]' => [$sequence, EndpointMode::Handler];
        }
    }

    /**
     * @param Sequence $sequence
     */
    #[DataProvider('sequences')]
    public function testSequence(array $sequence, EndpointMode $mode): void
    {
        $matrix = static::fixtureMatrix();
        $slug = $this->createSequenceEndpoint($matrix->endpointCase($sequence['endpoint']), $mode);

        foreach ($sequence['deliveries'] as [$fixture, $headers]) {
            self::assertSame(202, $this->deliverInSequence($slug, $matrix->fixtures->headers($fixture, $headers), $matrix->fixtures->body($fixture), $matrix->pathSecret), $fixture);
        }

        $events = $this->sequenceEvents($slug);
        self::assertSame(EndpointMode::Handler === $mode ? $sequence['handler'] : $sequence['process'], $events);
        self::assertCount(EndpointMode::Handler === $mode ? \count($events) : 0, RecordingDeliveryHandler::deliveriesOf($slug));
    }
}
