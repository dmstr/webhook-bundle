<?php

// file generated with AI assistance: Claude Code - 2026-12-05 22:57:47 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\Tests\Unit\Intake;

use Dmstr\Webhook\Adapter\GitlabParser;
use Dmstr\Webhook\Command\WebhookDeliverCommand;
use Dmstr\Webhook\Entity\WebhookEndpoint;
use Dmstr\Webhook\Entity\WebhookEvent;
use Dmstr\Webhook\Model\EndpointMode;
use Dmstr\Webhook\Model\EventContext;
use Dmstr\Webhook\Model\IgnoreReason;
use Dmstr\Webhook\Model\Reference;
use Dmstr\Webhook\Tests\Kernel\ContextTestAdapter;
use Dmstr\Webhook\Tests\Support\EventReferences;
use Dmstr\Webhook\Tests\Support\GitlabFixtures;
use Dmstr\Webhook\Tests\Support\IntakeCase;
use Dmstr\Webhook\Tests\Support\IntakeHarness;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\RemoteEvent\RemoteEvent;
use Symfony\Component\Uid\Uuid;

/**
 * The references of the event context stored with the event row, without
 * kernel and database ({@see IntakeHarness} over the in-memory rows): a
 * GitLab note on a merge request and on an issue in both modes (routed,
 * ignored by a filter, received for the delivery handlers), the console
 * twin `webhook:deliver`, an event without context, a reference that does
 * not fit its column, and the direct insert without context. The insert is
 * the only write that carries them, and no reference column holds a text
 * of the payload. Against the database:
 * {@see \Dmstr\Webhook\Tests\Integration\Intake\EventReferenceDatabaseTest}.
 */
final class EventReferenceUnitTest extends TestCase
{
    private IntakeHarness $harness;

    protected function setUp(): void
    {
        $this->harness = new IntakeHarness($this);
    }

    /**
     * The GitLab note fixtures and the target they are about.
     *
     * @return iterable<string, array{string, string, int}>
     */
    public static function notes(): iterable
    {
        yield 'note on a merge request' => ['note-merge-request-mention', Reference::MERGE_REQUEST, GitlabFixtures::MERGE_REQUEST_IID];
        yield 'note on an issue' => ['note-issue-mention', Reference::ISSUE, GitlabFixtures::ISSUE_IID];
    }

    #[DataProvider('notes')]
    public function testAGitlabNoteStoresItsReferencesWithTheRoutedEvent(string $fixture, string $targetKind, int $targetIid): void
    {
        $this->gitlabEndpoint('reference-routed', EndpointMode::Process);

        $eventId = $this->deliverGitlab('reference-routed', $fixture, WebhookEvent::STATUS_ROUTED);

        $this->assertReferences(EventReferences::gitlabNote($fixture, $targetKind, $targetIid), $fixture, $eventId);
        // Written by the insert; the routing changes only status and route.
        self::assertSame(['insert', 'update'], $this->harness->store->writesOf($eventId));
    }

    #[DataProvider('notes')]
    public function testAGitlabNoteIgnoredByAFilterStoresItsReferencesInTheOneInsert(string $fixture, string $targetKind, int $targetIid): void
    {
        $this->gitlabEndpoint('reference-ignored', EndpointMode::Process, [GitlabFixtures::OTHER_ID]);

        $eventId = $this->deliverGitlab('reference-ignored', $fixture, WebhookEvent::STATUS_IGNORED);

        self::assertSame(IgnoreReason::ActorNotAllowed->value, $this->harness->row($eventId)['reason']);
        $this->assertReferences(EventReferences::gitlabNote($fixture, $targetKind, $targetIid), $fixture, $eventId);
        self::assertSame(['insert'], $this->harness->store->writesOf($eventId));
    }

    #[DataProvider('notes')]
    public function testAGitlabNoteForTheDeliveryHandlersStoresItsReferences(string $fixture, string $targetKind, int $targetIid): void
    {
        $this->gitlabEndpoint('reference-handler', EndpointMode::Handler);

        $eventId = $this->deliverGitlab('reference-handler', $fixture, WebhookEvent::STATUS_RECEIVED);

        $this->assertReferences(EventReferences::gitlabNote($fixture, $targetKind, $targetIid), $fixture, $eventId);
        self::assertSame(['insert'], $this->harness->store->writesOf($eventId));
    }

    public function testTheConsoleTwinStoresTheReferences(): void
    {
        $endpoint = $this->gitlabEndpoint('reference-console', EndpointMode::Process);
        $fixture = 'note-merge-request-mention';
        $file = tempnam(sys_get_temp_dir(), 'webhook');
        self::assertIsString($file);
        $headers = [];
        foreach (GitlabFixtures::headers($fixture) as $name => $value) {
            $headers[] = $name.': '.$value;
        }
        $command = new CommandTester(new WebhookDeliverCommand($this->harness->intake, $this->harness->handOff));

        try {
            file_put_contents($file, GitlabFixtures::body($fixture));
            self::assertSame(0, $command->execute(['slug' => 'reference-console', 'file' => $file, '--header' => $headers]));
        } finally {
            unlink($file);
        }

        $rows = $this->harness->store->rowsOf($endpoint);
        self::assertCount(1, $rows);
        self::assertSame(WebhookEvent::STATUS_ROUTED, $rows[0]['status']);
        $this->assertReferences(EventReferences::gitlabNote($fixture, Reference::MERGE_REQUEST, GitlabFixtures::MERGE_REQUEST_IID), $fixture, (string) $rows[0]['id']);
    }

    public function testAnEventWithoutContextStoresNoReferences(): void
    {
        $endpoint = $this->harness->endpoint('reference-none', 'passthrough');

        $outcome = $this->harness->receive('reference-none', IntakeCase::headers(), '{"plain":"no references here"}');

        self::assertSame(202, $outcome->statusCode());
        $rows = $this->harness->store->rowsOf($endpoint);
        self::assertCount(1, $rows);
        self::assertSame(EventReferences::none(), EventReferences::of($rows[0]));
    }

    public function testAReferenceThatDoesNotFitItsColumnIsStoredAsNone(): void
    {
        $this->harness->endpoint('reference-long');
        $body = ContextTestAdapter::body('reference-long', extra: [
            'project' => 'p-1',
            'target' => ['k'.str_repeat('x', WebhookEvent::MAX_REFERENCE_KIND_LENGTH), '7'],
            'note' => str_repeat('9', WebhookEvent::MAX_REFERENCE_LENGTH + 1),
            'discussion' => str_repeat('d', WebhookEvent::MAX_REFERENCE_LENGTH),
        ]);

        $outcome = $this->harness->receive('reference-long', IntakeCase::headers(), $body);

        $eventId = $outcome->events[0]->eventId;
        self::assertNotNull($eventId);
        $row = $this->harness->row($eventId);
        self::assertSame([
            'project_kind' => Reference::PROJECT,
            'project_id' => 'p-1',
            'target_kind' => null,
            'target_id' => null,
            'note_kind' => null,
            'note_id' => null,
            'discussion_kind' => Reference::DISCUSSION,
            'discussion_id' => str_repeat('d', WebhookEvent::MAX_REFERENCE_LENGTH),
        ], EventReferences::of($row));
    }

    public function testTheInsertWithoutContextStoresNoReferencesAndWithOneStoresThem(): void
    {
        $endpoint = $this->harness->endpoint('reference-store', mode: EndpointMode::Process);

        $without = $this->harness->events->insert($endpoint, new RemoteEvent('note', 'without', []), ContextTestAdapter::SOURCE, '{}');
        $with = $this->harness->events->insert($endpoint, new RemoteEvent('note', 'with', []), ContextTestAdapter::SOURCE, '{}', context: new EventContext(
            project: new Reference(Reference::PROJECT, '5'),
            target: new Reference('recording', '9'),
        ));

        self::assertNotNull($without);
        self::assertNotNull($with);
        self::assertSame(EventReferences::none(), EventReferences::of($this->harness->row($without)));
        self::assertSame([
            'project_kind' => Reference::PROJECT,
            'project_id' => '5',
            'target_kind' => 'recording',
            'target_id' => '9',
            'note_kind' => null,
            'note_id' => null,
            'discussion_kind' => null,
            'discussion_id' => null,
        ], EventReferences::of($this->harness->row($with)));
    }

    /**
     * A GitLab endpoint as in the fixture matrix: the bot as own identity,
     * the author of the fixtures on the allowlist (unless $allowed says
     * otherwise), one catch-all route.
     *
     * @param list<string> $allowed
     */
    private function gitlabEndpoint(string $slug, EndpointMode $mode, array $allowed = [GitlabFixtures::ANN_ID]): WebhookEndpoint
    {
        $endpoint = $this->harness->endpoint($slug, GitlabParser::SOURCE, GitlabFixtures::TOKEN, $mode, [
            'actorId' => GitlabFixtures::BOT_ID,
            'actorHandle' => GitlabFixtures::BOT_HANDLE,
            'allowedActorIds' => $allowed,
        ]);
        $this->harness->store->route($endpoint, 'all');

        return $endpoint;
    }

    /** Delivers a GitLab fixture, asserts the status of its one event; its id. */
    private function deliverGitlab(string $slug, string $fixture, string $status): Uuid
    {
        $outcome = $this->harness->receive($slug, GitlabFixtures::headers($fixture), GitlabFixtures::body($fixture));

        self::assertSame(202, $outcome->statusCode());
        self::assertCount(1, $outcome->events);
        $eventId = $outcome->events[0]->eventId;
        self::assertNotNull($eventId);
        self::assertSame($status, $this->harness->row($eventId)['status']);

        return $eventId;
    }

    /**
     * The reference columns of the event row are exactly $expected, and none
     * of them contains a text of the fixture's payload.
     *
     * @param array<string, string> $expected
     */
    private function assertReferences(array $expected, string $fixture, Uuid|string $eventId): void
    {
        $references = EventReferences::of($this->harness->row($eventId));
        self::assertSame($expected, $references);
        EventReferences::assertNoGitlabText($references, $fixture);
    }
}
