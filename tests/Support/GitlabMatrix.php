<?php

// file generated with AI assistance: Claude Code - 2026-12-03 21:58:02 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\Tests\Support;

use Dmstr\Webhook\Adapter\GitlabParser;
use Dmstr\Webhook\Entity\WebhookEvent;
use Dmstr\Webhook\Model\IgnoreReason;

/**
 * The GitLab rows of the intake matrix, driven by the fixtures of
 * {@see GitlabFixtures} through a {@see FixtureMatrix}: one
 * {@see IntakeCase} per case of the fixture matrix and mode (single
 * request, plus its duplicate, see
 * {@see IntakeHarness::check()}), and the cases that take several
 * deliveries as sequences ({@see self::sequences()}). The unit test
 * {@see \Dmstr\Webhook\Tests\Unit\Intake\GitlabMatrixUnitTest} and the
 * database test {@see \Dmstr\Webhook\Tests\Integration\Intake\GitlabMatrixDatabaseTest}
 * run the same rows.
 *
 * Endpoint of every row unless the row says otherwise: source `gitlab`,
 * the fixture token as secret, the bot as own identity and handle, the
 * author of the captured deliveries on the allowlist, one catch-all route
 * `all`.
 */
final class GitlabMatrix
{
    private static ?FixtureMatrix $matrix = null;

    /** The GitLab fixtures with the default endpoint of every row. */
    public static function matrix(): FixtureMatrix
    {
        return self::$matrix ??= new FixtureMatrix(GitlabFixtures::set(), [
            'sourceType' => GitlabParser::SOURCE,
            'secret' => GitlabFixtures::TOKEN,
            'actorId' => GitlabFixtures::BOT_ID,
            'actorHandle' => GitlabFixtures::BOT_HANDLE,
            'allowedActorIds' => [GitlabFixtures::ANN_ID],
            'routes' => [['name' => 'all']],
        ]);
    }

    /**
     * @param array<string, mixed> $overrides
     *
     * @return array<string, mixed>
     */
    public static function endpoint(array $overrides = []): array
    {
        return self::matrix()->endpoint($overrides);
    }

    /**
     * A row: a fixture delivered to an endpoint.
     *
     * @param array<string, mixed>       $endpoint endpoint overrides
     * @param array<string, string|null> $headers  header overrides (null removes)
     */
    public static function case(string $fixture, IntakeExpectation $process, IntakeExpectation $handler, array $endpoint = [], array $headers = []): IntakeCase
    {
        return self::matrix()->case($fixture, $process, $handler, $endpoint, $headers);
    }

    /**
     * @return iterable<string, array{IntakeCase}>
     */
    public static function rows(): iterable
    {
        $routed = IntakeExpectation::routed('all');
        $handed = IntakeExpectation::handedOver();
        $ignored = IntakeExpectation::ignored(...);
        $notAllowed = ['allowedActorIds' => [GitlabFixtures::OTHER_ID]];

        yield 'note with a mention on a merge request' => [self::case('note-merge-request-mention', $routed, $handed)];
        yield 'note with a mention on an issue' => [self::case('note-issue-mention', $routed, $handed)];
        yield 'reply with a mention in a discussion' => [self::case('note-thread-reply', $routed, $handed)];
        yield 'note without a mention' => [self::case('note-thread-start', $ignored(IgnoreReason::NotMentioned), $handed)];
        yield 'mention only in code, longer handle' => [self::case('note-mention-in-code-only', $ignored(IgnoreReason::NotMentioned), $handed)];
        yield 'own note of the bot' => [self::case('note-own-bot', $ignored(IgnoreReason::OwnActor), $ignored(IgnoreReason::OwnActor))];
        yield 'system note' => [self::case('note-system', $ignored(IgnoreReason::SystemGenerated), $handed)];
        yield 'edited note' => [self::case('note-edited', $ignored(IgnoreReason::Edit), $handed)];
        yield 'note on a confidential issue' => [self::case('note-confidential-issue', $ignored(IgnoreReason::Confidential), $handed)];
        yield 'internal note' => [self::case('note-internal', $ignored(IgnoreReason::Confidential), $handed)];
        yield 'actor not on the allowlist, with a mention' => [self::case('note-merge-request-mention', $ignored(IgnoreReason::ActorNotAllowed), $handed, $notAllowed)];
        yield 'actor not on the allowlist, without a mention' => [self::case('note-thread-start', $ignored(IgnoreReason::NotMentioned), $handed, $notAllowed)];
        yield 'confidential note from outside the allowlist' => [self::case('note-confidential-issue', $ignored(IgnoreReason::Confidential), $handed, $notAllowed)];
        yield 'empty allowlist' => [self::case('note-merge-request-mention', $ignored(IgnoreReason::ActorNotAllowed), $handed, ['allowedActorIds' => []])];
        yield 'renamed actor on the allowlist (same id)' => [self::case('note-renamed-actor', $routed, $handed)];
        yield 'other actor with a reused name' => [self::case('note-reused-name', $ignored(IgnoreReason::ActorNotAllowed), $handed)];
        yield 'no matching route' => [self::case('note-merge-request-mention', $ignored(IgnoreReason::NoRoute), $handed, [
            'routes' => [['name' => 'issue-notes', 'eventType' => GitlabParser::TYPE_NOTE, 'filters' => ['noteable_type' => 'Issue']]],
        ])];
        yield 'route by event type and attributes' => [self::case('note-merge-request-mention', IntakeExpectation::routed('mr-notes'), $handed, [
            'routes' => [
                ['name' => 'fallback', 'priority' => 9],
                ['name' => 'tag-pushes', 'eventType' => GitlabParser::TYPE_TAG_PUSH, 'priority' => 1],
                ['name' => 'issue-notes', 'eventType' => GitlabParser::TYPE_NOTE, 'filters' => ['noteable_type' => 'Issue'], 'priority' => 2],
                ['name' => 'mr-notes', 'eventType' => GitlabParser::TYPE_NOTE, 'filters' => [
                    'noteable_type' => 'MergeRequest',
                    'project_id' => GitlabFixtures::PROJECT_ID,
                    'project_path' => GitlabFixtures::PROJECT_PATH,
                    'target_iid' => GitlabFixtures::MERGE_REQUEST_IID,
                ], 'priority' => 3],
            ],
        ])];
        yield 'merge request hook, open' => [self::case('merge-request-open', $ignored(IgnoreReason::NotMentioned), $handed)];
        yield 'merge request hook, update' => [self::case('merge-request-update-description', $ignored(IgnoreReason::NotMentioned), $handed)];
        yield 'merge request hook, approved' => [self::case('merge-request-approved', $ignored(IgnoreReason::NotMentioned), $handed)];
        yield 'merge request hook with a route on its type' => [self::case('merge-request-open', $ignored(IgnoreReason::NotMentioned), $handed, [
            'routes' => [['name' => 'opened', 'eventType' => GitlabParser::TYPE_MERGE_REQUEST, 'filters' => ['action' => 'open']]],
        ])];
        yield 'tag push, create' => [self::case('tag-push-create', $ignored(IgnoreReason::NotMentioned), $handed)];
        yield 'tag push, delete' => [self::case('tag-push-delete', $ignored(IgnoreReason::NotMentioned), $handed)];
        yield 'other hook kind (push)' => [self::case('push', IntakeExpectation::noEvent(), IntakeExpectation::noEvent())];
        yield 'wrong token' => [self::case('note-merge-request-mention', IntakeExpectation::rejected(401), IntakeExpectation::rejected(401), ['secret' => 'another-endpoint-secret-0123456789abcdef'])];
        yield 'missing token' => [self::case('note-merge-request-mention', IntakeExpectation::rejected(401), IntakeExpectation::rejected(401), headers: [GitlabParser::TOKEN_HEADER => null])];
        yield 'empty token' => [self::case('note-merge-request-mention', IntakeExpectation::rejected(401), IntakeExpectation::rejected(401), headers: [GitlabParser::TOKEN_HEADER => ''])];
        yield 'inactive endpoint' => [self::case('note-merge-request-mention', IntakeExpectation::rejected(404), IntakeExpectation::rejected(404), ['active' => false])];
    }

    /**
     * Cases with several deliveries to one endpoint: the endpoint
     * overrides, the deliveries (fixture and header overrides, in order)
     * and, per mode, the event rows expected afterwards as `[status,
     * reason]`, oldest first. In the mode `handler` every row is handed
     * over once; in the mode `process` none.
     *
     * @return iterable<string, array{array{endpoint: array<string, mixed>, deliveries: list<array{string, array<string, string|null>}>, process: list<array{string, string|null}>, handler: list<array{string, string|null}>}}>
     */
    public static function sequences(): iterable
    {
        $routed = [WebhookEvent::STATUS_ROUTED, null];
        $received = [WebhookEvent::STATUS_RECEIVED, null];
        $ignored = static fn (IgnoreReason $reason): array => [WebhookEvent::STATUS_IGNORED, $reason->value];
        $notMentioned = $ignored(IgnoreReason::NotMentioned);

        yield 'edited note next to its original' => [[
            'endpoint' => [],
            'deliveries' => [['note-issue-mention', []], ['note-edited', []]],
            'process' => [$routed, $ignored(IgnoreReason::Edit)],
            'handler' => [$received, $received],
        ]];
        // A "Resend Request" of GitLab 15.11 (captured): identical body, a
        // new X-Gitlab-Event-UUID. The dedupe key leaves the UUID out, so
        // the resend is a duplicate.
        yield 'resend with a new delivery UUID' => [[
            'endpoint' => [],
            'deliveries' => [['note-merge-request-mention', []], ['note-merge-request-mention-resend', []]],
            'process' => [$routed],
            'handler' => [$received],
        ]];
        yield 'merge request hook, other actions on the same merge request' => [[
            'endpoint' => [],
            'deliveries' => [['merge-request-open', []], ['merge-request-update-description', []], ['merge-request-approved', []]],
            'process' => [$notMentioned, $notMentioned, $notMentioned],
            'handler' => [$received, $received, $received],
        ]];
        // Accepted: two updates of one merge request within the same second
        // (here description, then labels) share their dedupe key.
        yield 'merge request hook, same action and same updated_at' => [[
            'endpoint' => [],
            'deliveries' => [['merge-request-update-description', []], ['merge-request-update-labels', []]],
            'process' => [$notMentioned],
            'handler' => [$received],
        ]];
        yield 'tag push, create and delete of the same tag' => [[
            'endpoint' => [],
            'deliveries' => [['tag-push-create', []], ['tag-push-delete', []]],
            'process' => [$notMentioned, $notMentioned],
            'handler' => [$received, $received],
        ]];
        yield 'actor over the rate limit' => [[
            'endpoint' => ['actorRateLimit' => 1],
            'deliveries' => [['note-merge-request-mention', []], ['note-issue-mention', []]],
            'process' => [$routed, $ignored(IgnoreReason::ActorRateLimited)],
            'handler' => [$received, $received],
        ]];
        yield 'filtered events and duplicates use no budget' => [[
            'endpoint' => ['actorRateLimit' => 1],
            'deliveries' => [
                ['note-thread-start', []],
                ['merge-request-open', []],
                ['tag-push-create', []],
                ['note-merge-request-mention', []],
                ['note-merge-request-mention', []],
                ['note-issue-mention', []],
            ],
            'process' => [$notMentioned, $notMentioned, $notMentioned, $routed, $ignored(IgnoreReason::ActorRateLimited)],
            'handler' => [$received, $received, $received, $received, $received],
        ]];
        yield 'no matching route uses budget' => [[
            'endpoint' => ['actorRateLimit' => 1, 'routes' => [['name' => 'tag-pushes', 'eventType' => GitlabParser::TYPE_TAG_PUSH]]],
            'deliveries' => [['note-merge-request-mention', []], ['note-issue-mention', []]],
            'process' => [$ignored(IgnoreReason::NoRoute), $ignored(IgnoreReason::ActorRateLimited)],
            'handler' => [$received, $received],
        ]];
    }

    /**
     * A case carrying only the endpoint of a sequence (for
     * {@see IntakeHarness::endpointFor()} and its database twin).
     *
     * @param array<string, mixed> $endpoint
     */
    public static function endpointCase(array $endpoint): IntakeCase
    {
        return self::matrix()->endpointCase($endpoint);
    }
}

// - revised 2026-12-03 (rows built through the source-neutral FixtureMatrix)
