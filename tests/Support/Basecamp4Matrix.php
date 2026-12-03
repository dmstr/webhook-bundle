<?php

// file generated with AI assistance: Claude Code - 2026-12-03 23:12:40 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\Tests\Support;

use Dmstr\Webhook\Adapter\Basecamp4Parser;
use Dmstr\Webhook\Entity\WebhookEvent;
use Dmstr\Webhook\Model\IgnoreReason;

/**
 * The Basecamp 4 rows of the intake matrix, driven by the fixtures of
 * {@see Basecamp4Fixtures} through a {@see FixtureMatrix}: one
 * {@see IntakeCase} per case and mode (single request, plus its
 * byte-identical duplicate, see {@see IntakeHarness::check()}), and the
 * cases that take several deliveries as sequences ({@see self::sequences()},
 * run by {@see FixtureSequenceTests}). The unit test
 * {@see \Dmstr\Webhook\Tests\Unit\Intake\Basecamp4MatrixUnitTest} and the
 * database test {@see \Dmstr\Webhook\Tests\Integration\Intake\Basecamp4MatrixDatabaseTest}
 * run the same rows.
 *
 * Endpoint of every row unless the row says otherwise: source `basecamp4`,
 * the fixture secret as endpoint secret and as the secret path segment of
 * every request, the bot as own identity, the author of the documented
 * deliveries on the allowlist, one catch-all route `all`. Basecamp has no
 * mention fact (unknown), so no row is ignored as `not_mentioned`.
 */
final class Basecamp4Matrix
{
    private static ?FixtureMatrix $matrix = null;

    /** The Basecamp 4 fixtures with the default endpoint of every row. */
    public static function matrix(): FixtureMatrix
    {
        return self::$matrix ??= new FixtureMatrix(Basecamp4Fixtures::set(), [
            'sourceType' => Basecamp4Parser::SOURCE,
            'secret' => Basecamp4Fixtures::SECRET,
            'actorId' => Basecamp4Fixtures::BOT_ID,
            'allowedActorIds' => [Basecamp4Fixtures::ANN_ID],
            'routes' => [['name' => 'all']],
        ], Basecamp4Fixtures::SECRET);
    }

    /**
     * @return iterable<string, array{IntakeCase}>
     */
    public static function rows(): iterable
    {
        $matrix = self::matrix();
        $routed = IntakeExpectation::routed('all');
        $handed = IntakeExpectation::handedOver();
        $ignored = IntakeExpectation::ignored(...);
        $unauthorized = IntakeExpectation::rejected(401);
        $notAllowed = ['allowedActorIds' => [Basecamp4Fixtures::OTHER_ID]];
        $type = static fn (string $kind): string => Basecamp4Parser::TYPE_PREFIX.$kind;

        // Created kinds of an allowed actor, and kinds without an edit fact.
        yield 'message created' => [$matrix->case('message-created', $routed, $handed)];
        yield 'comment created' => [$matrix->case('comment-created', $routed, $handed)];
        yield 'card created' => [$matrix->case('kanban-card-created', $routed, $handed)];
        yield 'card moved (kind outside the documented list)' => [$matrix->case('kanban-card-moved', $routed, $handed)];
        yield 'message trashed (edit unknown)' => [$matrix->case('message-trashed', $routed, $handed)];
        yield 'creator id as a string' => [$matrix->case('message-created-creator-id-string', $routed, $handed)];

        // Edits: ignored in the mode process before the allowlist, handed over in the mode handler.
        yield 'message content updated' => [$matrix->case('message-content-updated', $ignored(IgnoreReason::Edit), $handed)];
        yield 'message title updated' => [$matrix->case('message-title-updated', $ignored(IgnoreReason::Edit), $handed)];
        yield 'edit by an actor outside the allowlist' => [$matrix->case('message-content-updated', $ignored(IgnoreReason::Edit), $handed, $notAllowed)];

        // Own identity: in both modes, whatever the allowlist says.
        yield 'own identity, id as int' => [$matrix->case('comment-own-identity', $ignored(IgnoreReason::OwnActor), $ignored(IgnoreReason::OwnActor))];
        yield 'own identity, id as string' => [$matrix->case('comment-own-identity-string-id', $ignored(IgnoreReason::OwnActor), $ignored(IgnoreReason::OwnActor))];
        yield 'own identity on the allowlist' => [$matrix->case('comment-own-identity', $ignored(IgnoreReason::OwnActor), $ignored(IgnoreReason::OwnActor), [
            'allowedActorIds' => [Basecamp4Fixtures::ANN_ID, Basecamp4Fixtures::BOT_ID],
        ])];
        yield 'name of the bot, another id' => [$matrix->case('comment-reused-bot-name', $ignored(IgnoreReason::ActorNotAllowed), $handed)];
        yield 'name of the bot, another id on the allowlist' => [$matrix->case('comment-reused-bot-name', $routed, $handed, [
            'allowedActorIds' => [Basecamp4Fixtures::OTHER_ID],
        ])];

        // Allowlist.
        yield 'actor outside the allowlist' => [$matrix->case('message-created-other-actor', $ignored(IgnoreReason::ActorNotAllowed), $handed)];
        yield 'allowlist without the author' => [$matrix->case('message-created', $ignored(IgnoreReason::ActorNotAllowed), $handed, $notAllowed)];
        yield 'empty allowlist' => [$matrix->case('message-created', $ignored(IgnoreReason::ActorNotAllowed), $handed, ['allowedActorIds' => []])];
        yield 'creator missing (recording creator not taken)' => [$matrix->case('message-created-without-creator', $ignored(IgnoreReason::ActorNotAllowed), $handed)];

        // No id or no valid kind: dedupe key from the body hash; the byte-identical duplicate is checked per row.
        yield 'without id' => [$matrix->case('message-created-without-id', $routed, $handed)];
        yield 'without kind' => [$matrix->case('message-created-without-kind', $routed, $handed)];
        yield 'invalid kind' => [$matrix->case('message-created-invalid-kind', $routed, $handed)];

        // Routes on the declared attributes.
        yield 'no matching route' => [$matrix->case('message-created', $ignored(IgnoreReason::NoRoute), $handed, [
            'routes' => [['name' => 'todos', 'eventType' => $type('todo_created')]],
        ])];
        yield 'route by event type and attributes' => [$matrix->case('kanban-card-moved', IntakeExpectation::routed('card-moves'), $handed, [
            'routes' => [
                ['name' => 'fallback', 'priority' => 9],
                ['name' => 'messages', 'eventType' => $type('message_created'), 'priority' => 1],
                ['name' => 'other-project', 'filters' => ['project_id' => Basecamp4Fixtures::PROJECT_ID + 1], 'priority' => 2],
                ['name' => 'card-moves', 'eventType' => $type('kanban_card_moved'), 'filters' => [
                    'kind' => 'kanban_card_moved',
                    'project_id' => Basecamp4Fixtures::PROJECT_ID,
                    'recording_type' => 'Kanban::Card',
                ], 'priority' => 3],
            ],
        ])];
        yield 'route by recording type' => [$matrix->case('comment-created', IntakeExpectation::routed('comments'), $handed, [
            'routes' => [
                ['name' => 'messages', 'filters' => ['recording_type' => 'Message'], 'priority' => 1],
                ['name' => 'comments', 'filters' => ['recording_type' => 'Comment'], 'priority' => 2],
            ],
        ])];
        yield 'route on the kind, delivery without kind' => [$matrix->case('message-created-without-kind', $ignored(IgnoreReason::NoRoute), $handed, [
            'routes' => [['name' => 'messages', 'filters' => ['kind' => 'message_created']]],
        ])];
        yield 'route on the unknown type, delivery with an invalid kind' => [$matrix->case('message-created-invalid-kind', IntakeExpectation::routed('unknown'), $handed, [
            'routes' => [['name' => 'unknown', 'eventType' => Basecamp4Parser::TYPE_UNKNOWN]],
        ])];

        // Secret path segment and endpoint.
        yield 'wrong secret' => [$matrix->case('message-created', $unauthorized, $unauthorized, pathSecret: 'another-path-secret-0123456789abcdefghij')];
        yield 'wrong endpoint secret' => [$matrix->case('message-created', $unauthorized, $unauthorized, ['secret' => 'another-endpoint-secret-0123456789abcdef'])];
        yield 'missing secret segment' => [$matrix->case('message-created', $unauthorized, $unauthorized, pathSecret: null)];
        yield 'secret with a prefix' => [$matrix->case('message-created', $unauthorized, $unauthorized, pathSecret: 'x'.Basecamp4Fixtures::SECRET)];
        yield 'secret with a suffix' => [$matrix->case('message-created', $unauthorized, $unauthorized, pathSecret: Basecamp4Fixtures::SECRET.'x')];
        yield 'prefix of the secret' => [$matrix->case('message-created', $unauthorized, $unauthorized, pathSecret: substr(Basecamp4Fixtures::SECRET, 0, -1))];
        yield 'secret with a further path segment' => [$matrix->case('message-created', $unauthorized, $unauthorized, pathSecret: Basecamp4Fixtures::SECRET.'/extra')];
        yield 'secret in a header instead of the path' => [$matrix->case('message-created', $unauthorized, $unauthorized, headers: ['Authorization' => 'Bearer '.Basecamp4Fixtures::SECRET], pathSecret: null)];
        yield 'inactive endpoint' => [$matrix->case('message-created', IntakeExpectation::rejected(404), IntakeExpectation::rejected(404), ['active' => false])];
    }

    /**
     * Cases with several deliveries to one endpoint, in the shape of
     * {@see FixtureSequenceTests::testSequence()}: the endpoint overrides,
     * the deliveries (fixture and header overrides, in order) and, per
     * mode, the event rows expected afterwards as `[status, reason]`,
     * oldest first.
     *
     * @return iterable<string, array{array{endpoint: array<string, mixed>, deliveries: list<array{string, array<string, string|null>}>, process: list<array{string, string|null}>, handler: list<array{string, string|null}>}}>
     */
    public static function sequences(): iterable
    {
        $routed = [WebhookEvent::STATUS_ROUTED, null];
        $received = [WebhookEvent::STATUS_RECEIVED, null];
        $ignored = static fn (IgnoreReason $reason): array => [WebhookEvent::STATUS_IGNORED, $reason->value];
        $otherHeaders = ['X-Request-Id' => '3b9e5c17-0d2a-4f6e-8a41-c7d0e2b5f938', 'User-Agent' => null];

        // Basecamp retries a delivery with the same event id; the
        // X-Request-Id never enters the dedupe key.
        yield 'same delivery again with another X-Request-Id' => [[
            'endpoint' => [],
            'deliveries' => [['message-created', []], ['message-created-resend', []]],
            'process' => [$routed],
            'handler' => [$received],
        ]];
        yield 'same delivery again with other headers' => [[
            'endpoint' => [],
            'deliveries' => [['message-created', []], ['message-created', $otherHeaders]],
            'process' => [$routed],
            'handler' => [$received],
        ]];
        yield 'without id, the same body again with other headers' => [[
            'endpoint' => [],
            'deliveries' => [['message-created-without-id', []], ['message-created-without-id', $otherHeaders]],
            'process' => [$routed],
            'handler' => [$received],
        ]];
        yield 'without kind, the same body again with other headers' => [[
            'endpoint' => [],
            'deliveries' => [['message-created-without-kind', []], ['message-created-without-kind', $otherHeaders]],
            'process' => [$routed],
            'handler' => [$received],
        ]];
        yield 'without id and without kind, two different bodies' => [[
            'endpoint' => [],
            'deliveries' => [['message-created-without-id', []], ['message-created-without-kind', []], ['message-created', []]],
            'process' => [$routed, $routed, $routed],
            'handler' => [$received, $received, $received],
        ]];
        yield 'created, edited twice and trashed, the same message' => [[
            'endpoint' => [],
            'deliveries' => [['message-created', []], ['message-content-updated', []], ['message-title-updated', []], ['message-trashed', []]],
            'process' => [$routed, $ignored(IgnoreReason::Edit), $ignored(IgnoreReason::Edit), $routed],
            'handler' => [$received, $received, $received, $received],
        ]];
        yield 'actor over the rate limit' => [[
            'endpoint' => ['actorRateLimit' => 1],
            'deliveries' => [['message-created', []], ['comment-created', []]],
            'process' => [$routed, $ignored(IgnoreReason::ActorRateLimited)],
            'handler' => [$received, $received],
        ]];
        yield 'filtered events and duplicates use no budget' => [[
            'endpoint' => ['actorRateLimit' => 1],
            'deliveries' => [
                ['message-content-updated', []],
                ['message-created-other-actor', []],
                ['message-created', []],
                ['message-created-resend', []],
                ['comment-created', []],
            ],
            'process' => [$ignored(IgnoreReason::Edit), $ignored(IgnoreReason::ActorNotAllowed), $routed, $ignored(IgnoreReason::ActorRateLimited)],
            'handler' => [$received, $received, $received, $received],
        ]];
    }
}
