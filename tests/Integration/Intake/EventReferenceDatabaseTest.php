<?php

// file generated with AI assistance: Claude Code - 2026-12-05 22:57:47 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\Tests\Integration\Intake;

use Dmstr\Webhook\Model\EndpointMode;
use Dmstr\Webhook\Model\IgnoreReason;
use Dmstr\Webhook\Model\Reference;
use Dmstr\Webhook\Tests\Kernel\TestDatabase;
use Dmstr\Webhook\Tests\Support\EventReferences;
use Dmstr\Webhook\Tests\Support\GitlabFixtures;
use Dmstr\Webhook\Tests\Support\GitlabMatrix;
use Dmstr\Webhook\Tests\Support\IntakeCase;
use Dmstr\Webhook\Tests\Support\IntakeExpectation;
use Dmstr\Webhook\Tests\Support\IntakeMatrix;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

/**
 * The references of the event context in the event row against the
 * database (CI only, on PostgreSQL and MySQL), through the real kernel:
 * a GitLab note on a merge request and on an issue stores project, target,
 * note and discussion (routed and ignored in the mode `process`, received
 * in the mode `handler`), an event without context stores nulls, no
 * reference column holds a text of the payload, and the admin API returns
 * the references with the event. The same without database:
 * {@see \Dmstr\Webhook\Tests\Unit\Intake\EventReferenceUnitTest}.
 */
#[Group('database')]
final class EventReferenceDatabaseTest extends IntakeMatrixDatabaseTestCase
{
    protected const string PREFIX = 'test-webhook-reference-';

    /**
     * A GitLab note fixture, the mode, the endpoint overrides, the expected
     * status and the target it is about.
     *
     * @return iterable<string, array{string, EndpointMode, array<string, mixed>, string, string, int}>
     */
    public static function notes(): iterable
    {
        $notAllowed = ['allowedActorIds' => [GitlabFixtures::OTHER_ID]];
        foreach ([
            'merge request' => ['note-merge-request-mention', Reference::MERGE_REQUEST, GitlabFixtures::MERGE_REQUEST_IID],
            'issue' => ['note-issue-mention', Reference::ISSUE, GitlabFixtures::ISSUE_IID],
        ] as $label => [$fixture, $targetKind, $targetIid]) {
            yield 'note on a '.$label.', routed' => [$fixture, EndpointMode::Process, [], 'routed', $targetKind, $targetIid];
            yield 'note on a '.$label.', ignored' => [$fixture, EndpointMode::Process, $notAllowed, 'ignored', $targetKind, $targetIid];
            yield 'note on a '.$label.', handler' => [$fixture, EndpointMode::Handler, [], 'received', $targetKind, $targetIid];
        }
    }

    /**
     * @param array<string, mixed> $endpoint
     */
    #[DataProvider('notes')]
    public function testAGitlabNoteStoresItsReferences(string $fixture, EndpointMode $mode, array $endpoint, string $status, string $targetKind, int $targetIid): void
    {
        $case = GitlabMatrix::case($fixture, IntakeExpectation::ignored(IgnoreReason::ActorNotAllowed), IntakeExpectation::handedOver(), $endpoint);
        [$slug] = $this->endpointFor($case, $mode);

        self::assertSame(202, $this->deliver($slug, $case->headers, $case->body)->getStatusCode());

        $rows = $this->referenceRows($slug);
        self::assertCount(1, $rows);
        self::assertSame($status, $rows[0]['status']);
        $references = EventReferences::of($rows[0]);
        self::assertSame(EventReferences::gitlabNote($fixture, $targetKind, $targetIid), $references);
        EventReferences::assertNoGitlabText($references, $fixture);
    }

    public function testAnEventWithoutContextStoresNulls(): void
    {
        $case = new IntakeCase(IntakeMatrix::endpoint(['sourceType' => 'passthrough']), IntakeCase::headers(), '{"plain":"'.bin2hex(random_bytes(6)).'"}', IntakeExpectation::ignored(IgnoreReason::ActorNotAllowed), IntakeExpectation::handedOver());
        [$slug] = $this->endpointFor($case, EndpointMode::Handler);

        self::assertSame(202, $this->deliver($slug, $case->headers, $case->body)->getStatusCode());

        $rows = $this->referenceRows($slug);
        self::assertCount(1, $rows);
        self::assertSame(EventReferences::none(), EventReferences::of($rows[0]));
        self::assertNull($rows[0]['start_claimed_at']);
    }

    public function testTheAdminApiReturnsTheReferences(): void
    {
        $fixture = 'note-merge-request-mention';
        $case = GitlabMatrix::case($fixture, IntakeExpectation::routed('all'), IntakeExpectation::handedOver());
        [$slug] = $this->endpointFor($case, EndpointMode::Process);
        self::assertSame(202, $this->deliver($slug, $case->headers, $case->body)->getStatusCode());
        $id = $this->eventRows($slug)[0]['id'];

        $this->client->getKernelBrowser()->request('GET', '/api/admin/webhook_events/'.TestDatabase::uuid($this->dbal(), $id), server: ['HTTP_ACCEPT' => 'application/ld+json']);
        $response = $this->client->getKernelBrowser()->getResponse();

        self::assertSame(200, $response->getStatusCode(), (string) $response->getContent());
        $event = json_decode((string) $response->getContent(), true, 512, \JSON_THROW_ON_ERROR);
        $expected = EventReferences::gitlabNote($fixture, Reference::MERGE_REQUEST, GitlabFixtures::MERGE_REQUEST_IID);
        foreach ($expected as $column => $value) {
            $property = lcfirst(str_replace('_', '', ucwords($column, '_')));
            self::assertArrayHasKey($property, $event);
            self::assertSame($value, $event[$property], $property);
        }
        self::assertArrayNotHasKey('payload', $event);
    }

    /**
     * The event rows of the endpoint with status, start claim and reference
     * columns, oldest first.
     *
     * @return list<array<string, mixed>>
     */
    private function referenceRows(string $slug): array
    {
        $columns = implode(', ', array_map(static fn (string $column): string => 'e.'.$column, ['status', 'start_claimed_at', ...EventReferences::COLUMNS]));

        /** @var list<array<string, mixed>> $rows */
        $rows = $this->dbal()->fetchAllAssociative(
            'SELECT '.$columns.' FROM webhook_event e JOIN webhook_endpoint p ON p.id = e.endpoint_id WHERE p.slug = ? ORDER BY e.id',
            [$slug],
        );

        return $rows;
    }
}
