<?php

// file generated with AI assistance: Claude Code - 2026-12-03 23:20:31 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\Tests\Unit\Intake;

use Dmstr\Webhook\Adapter\Basecamp4Parser;
use Dmstr\Webhook\Adapter\WebhookRemoteEvent;
use Dmstr\Webhook\Model\EndpointMode;
use Dmstr\Webhook\Tests\Support\Basecamp4Fixtures;
use Dmstr\Webhook\Tests\Support\Basecamp4Matrix;
use Dmstr\Webhook\Tests\Support\FixtureMatrix;
use Dmstr\Webhook\Tests\Support\IntakeCase;
use Dmstr\Webhook\Tests\Support\IntakeHarness;
use Dmstr\Webhook\Tests\Support\IntakeHarnessSequences;
use Dmstr\Webhook\Tests\Support\RecordingDeliveryHandler;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\RemoteEvent\RemoteEvent;

/**
 * Every Basecamp 4 row of {@see Basecamp4Matrix} in both endpoint modes,
 * without kernel and database ({@see IntakeHarness}): exact status and
 * reason, route, writes, hand-over exactly once with the payload unchanged
 * or none, the byte-identical duplicate of the same request; the sequences
 * of several deliveries (the shared runner {@see IntakeHarnessSequences},
 * with the secret path segment); the hand-over of every kind in the mode
 * `handler`; an empty secret segment and an unknown slug; and that no text
 * of a fixture reaches the event context. The same rows against the
 * database are {@see \Dmstr\Webhook\Tests\Integration\Intake\Basecamp4MatrixDatabaseTest}.
 */
final class Basecamp4MatrixUnitTest extends TestCase
{
    use IntakeHarnessSequences;

    /**
     * @return iterable<string, array{IntakeCase}>
     */
    public static function rows(): iterable
    {
        yield from Basecamp4Matrix::rows();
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

    protected static function fixtureMatrix(): FixtureMatrix
    {
        return Basecamp4Matrix::matrix();
    }

    protected static function fixtureSequences(): iterable
    {
        return Basecamp4Matrix::sequences();
    }

    public function testAHandlerEndpointGetsEveryKindOnceAndUnchanged(): void
    {
        $harness = new IntakeHarness($this);
        $harness->endpointFor(Basecamp4Matrix::matrix()->endpointCase([]), EndpointMode::Handler, 'basecamp4-handler');
        $set = Basecamp4Fixtures::set();
        $fixtures = [
            'message-created' => 'basecamp4.message_created',
            'comment-created' => 'basecamp4.comment_created',
            'kanban-card-created' => 'basecamp4.kanban_card_created',
            'kanban-card-moved' => 'basecamp4.kanban_card_moved',
            'message-content-updated' => 'basecamp4.message_content_updated',
            'message-title-updated' => 'basecamp4.message_title_updated',
            'message-trashed' => 'basecamp4.message_trashed',
            'message-created-other-actor' => 'basecamp4.message_created',
            'message-created-without-creator' => 'basecamp4.message_created',
            'message-created-without-id' => 'basecamp4.message_created',
            'message-created-without-kind' => Basecamp4Parser::TYPE_UNKNOWN,
            'message-created-invalid-kind' => Basecamp4Parser::TYPE_UNKNOWN,
        ];

        foreach ([...array_keys($fixtures), ...array_keys($fixtures), 'message-created-resend'] as $fixture) {
            self::assertSame(202, $harness->deliver('basecamp4-handler', $set->headers($fixture), $set->body($fixture), Basecamp4Fixtures::SECRET)->statusCode(), $fixture);
        }

        $delivered = RecordingDeliveryHandler::deliveriesOf('basecamp4-handler');
        self::assertSame(array_values($fixtures), array_map(static fn ($delivery): string => $delivery->event->getName(), $delivered));
        foreach (array_keys($fixtures) as $i => $fixture) {
            self::assertSame($set->payload($fixture), $delivered[$i]->event->getPayload(), $fixture);
            self::assertSame($set->body($fixture), $harness->row($delivered[$i]->eventId)['payload'], $fixture);
        }
    }

    /** Not a matrix row: against the database, `/webhook/<slug>/` with an empty segment does not reach the intake. */
    public function testAnEmptySecretSegmentIs401(): void
    {
        $harness = new IntakeHarness($this);
        [$endpoint] = $harness->endpointFor(Basecamp4Matrix::matrix()->endpointCase([]), EndpointMode::Handler, 'basecamp4-empty');
        $set = Basecamp4Fixtures::set();

        $outcome = $harness->deliver('basecamp4-empty', $set->headers('message-created'), $set->body('message-created'), '');

        self::assertSame(401, $outcome->statusCode());
        self::assertSame([], $harness->store->rowsOf($endpoint));
    }

    public function testAnUnknownSlugIs404(): void
    {
        $harness = new IntakeHarness($this);
        $set = Basecamp4Fixtures::set();

        $outcome = $harness->deliver('basecamp4-unknown', $set->headers('message-created'), $set->body('message-created'), Basecamp4Fixtures::SECRET);

        self::assertSame(404, $outcome->statusCode());
        self::assertSame([], $harness->store->rows);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function fixtureNames(): iterable
    {
        foreach (Basecamp4Fixtures::set()->names() as $name) {
            yield $name => [$name];
        }
    }

    /**
     * The context of every fixture (actor, references, facts, filter
     * attributes) carries no title, content or bio of the delivery, and no
     * name but the actor's display name.
     */
    #[DataProvider('fixtureNames')]
    public function testNoTextOfTheDeliveryInTheContext(string $fixture): void
    {
        $event = new Basecamp4Parser()->parse(Basecamp4Fixtures::request($fixture), Basecamp4Fixtures::SECRET);
        self::assertInstanceOf(RemoteEvent::class, $event);
        $context = WebhookRemoteEvent::contextOf($event);
        $exported = var_export($context, true);

        $payload = Basecamp4Fixtures::set()->payload($fixture);
        $texts = Basecamp4Fixtures::texts($payload);
        self::assertNotSame([], $texts, 'the fixture has texts to look for');
        foreach ([...$texts, 'Sample Project', 'Example Company'] as $text) {
            self::assertStringNotContainsString($text, $exported, $fixture);
        }
        foreach ($context->attributes as $name => $value) {
            self::assertContains($name, array_keys(Basecamp4Parser::ATTRIBUTES), $fixture);
            self::assertNotContains($value, $texts, $fixture);
        }
    }

    public function testTheContextOfADocumentedDelivery(): void
    {
        $event = new Basecamp4Parser()->parse(Basecamp4Fixtures::request('kanban-card-moved'), Basecamp4Fixtures::SECRET);
        self::assertInstanceOf(RemoteEvent::class, $event);
        $context = WebhookRemoteEvent::contextOf($event);

        self::assertSame('basecamp4.kanban_card_moved', $event->getName());
        self::assertSame('basecamp4:event:61000004', $event->getId());
        self::assertSame(Basecamp4Fixtures::ANN_ID, $context->actorId());
        self::assertSame(['kind' => 'kanban_card_moved', 'project_id' => Basecamp4Fixtures::PROJECT_ID, 'recording_type' => 'Kanban::Card'], $context->attributes);
    }
}
