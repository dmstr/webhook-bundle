<?php

// file generated with AI assistance: Claude Code - 2026-12-03 22:02:11 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\Tests\Unit\Intake;

use Dmstr\Webhook\Adapter\GitlabParser;
use Dmstr\Webhook\Model\EndpointMode;
use Dmstr\Webhook\Tests\Support\GitlabFixtures;
use Dmstr\Webhook\Tests\Support\GitlabMatrix;
use Dmstr\Webhook\Tests\Support\IntakeCase;
use Dmstr\Webhook\Tests\Support\IntakeHarness;
use Dmstr\Webhook\Tests\Support\RecordingDeliveryHandler;
use Monolog\LogRecord;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Every GitLab row of {@see GitlabMatrix} in both endpoint modes, without
 * kernel and database ({@see IntakeHarness}): exact status and reason,
 * route, writes, hand-over exactly once with the payload unchanged or none,
 * the duplicate of the same request; the sequences of several deliveries;
 * an unknown slug; and the log lines of the intake, which carry neither the
 * token nor any text of a fixture. The same rows against the database are
 * {@see \Dmstr\Webhook\Tests\Integration\Intake\GitlabMatrixDatabaseTest}.
 */
final class GitlabMatrixUnitTest extends TestCase
{
    /**
     * @return iterable<string, array{IntakeCase}>
     */
    public static function rows(): iterable
    {
        yield from GitlabMatrix::rows();
    }

    #[DataProvider('rows')]
    public function testModeProcess(IntakeCase $case): void
    {
        new IntakeHarness($this)->check($case, EndpointMode::Process);
    }

    #[DataProvider('rows')]
    public function testModeHandler(IntakeCase $case): void
    {
        new IntakeHarness($this)->check($case, EndpointMode::Handler);
    }

    /**
     * @return iterable<string, array{array{endpoint: array<string, mixed>, deliveries: list<array{string, array<string, string|null>}>, process: list<array{string, string|null}>, handler: list<array{string, string|null}>}, EndpointMode}>
     */
    public static function sequences(): iterable
    {
        foreach (GitlabMatrix::sequences() as $name => [$sequence]) {
            yield $name.' [process]' => [$sequence, EndpointMode::Process];
            yield $name.' [handler]' => [$sequence, EndpointMode::Handler];
        }
    }

    /**
     * @param array{endpoint: array<string, mixed>, deliveries: list<array{string, array<string, string|null>}>, process: list<array{string, string|null}>, handler: list<array{string, string|null}>} $sequence
     */
    #[DataProvider('sequences')]
    public function testSequence(array $sequence, EndpointMode $mode): void
    {
        $harness = new IntakeHarness($this);
        $slug = 'gitlab-'.$mode->value;
        [$endpoint] = $harness->endpointFor(GitlabMatrix::endpointCase($sequence['endpoint']), $mode, $slug);

        foreach ($sequence['deliveries'] as [$fixture, $headers]) {
            self::assertSame(202, $harness->deliver($slug, GitlabFixtures::headers($fixture, $headers), GitlabFixtures::body($fixture))->statusCode(), $fixture);
        }

        $expected = EndpointMode::Handler === $mode ? $sequence['handler'] : $sequence['process'];
        $rows = $harness->store->rowsOf($endpoint);
        self::assertSame($expected, array_map(static fn (array $row): array => [$row['status'], $row['reason']], $rows));
        self::assertCount(EndpointMode::Handler === $mode ? \count($rows) : 0, RecordingDeliveryHandler::deliveriesOf($slug));
    }

    public function testAHandlerEndpointGetsNoteMergeRequestAndTagPushEventsOnceAndUnchanged(): void
    {
        $harness = new IntakeHarness($this);
        $harness->endpointFor(GitlabMatrix::endpointCase([]), EndpointMode::Handler, 'gitlab-handler');
        $fixtures = ['note-merge-request-mention', 'merge-request-open', 'tag-push-create'];

        foreach ([...$fixtures, ...$fixtures] as $fixture) {
            self::assertSame(202, $harness->deliver('gitlab-handler', GitlabFixtures::headers($fixture), GitlabFixtures::body($fixture))->statusCode());
        }

        $delivered = RecordingDeliveryHandler::deliveriesOf('gitlab-handler');
        self::assertSame([GitlabParser::TYPE_NOTE, GitlabParser::TYPE_MERGE_REQUEST, GitlabParser::TYPE_TAG_PUSH], array_map(static fn ($delivery): string => $delivery->event->getName(), $delivered));
        foreach ($fixtures as $i => $fixture) {
            self::assertSame(GitlabFixtures::payload($fixture), $delivered[$i]->event->getPayload(), $fixture);
            self::assertSame(GitlabFixtures::body($fixture), $harness->row($delivered[$i]->eventId)['payload'], $fixture);
        }
    }

    public function testAnUnknownSlugIs404(): void
    {
        $harness = new IntakeHarness($this);

        $outcome = $harness->deliver('gitlab-unknown', GitlabFixtures::headers('note-merge-request-mention'), GitlabFixtures::body('note-merge-request-mention'));

        self::assertSame(404, $outcome->statusCode());
        self::assertSame([], $harness->store->rows);
    }

    public function testTheLogCarriesNeitherTheTokenNorAnyTextOfTheDelivery(): void
    {
        $harness = new IntakeHarness($this);
        $harness->endpointFor(GitlabMatrix::endpointCase([]), EndpointMode::Process, 'gitlab-log');
        $harness->endpointFor(GitlabMatrix::endpointCase(['secret' => 'another-endpoint-secret-0123456789abcdef']), EndpointMode::Process, 'gitlab-log-401');

        foreach (GitlabFixtures::names() as $fixture) {
            $harness->deliver('gitlab-log', GitlabFixtures::headers($fixture), GitlabFixtures::body($fixture));
            self::assertSame(401, $harness->deliver('gitlab-log-401', GitlabFixtures::headers($fixture), GitlabFixtures::body($fixture))->statusCode());
        }

        $log = implode("\n", array_map(static fn (LogRecord $record): string => $record->message.var_export($record->context, true).var_export($record->extra, true), $harness->log->getRecords()));
        self::assertStringContainsString('verification_failed', $log);
        self::assertStringContainsString("'status' => 'routed'", $log);
        self::assertStringNotContainsString(GitlabFixtures::TOKEN, $log);
        foreach (GitlabFixtures::names() as $fixture) {
            foreach (GitlabFixtures::texts(GitlabFixtures::payload($fixture)) as $text) {
                self::assertStringNotContainsString($text, $log, $fixture);
            }
        }
    }
}
