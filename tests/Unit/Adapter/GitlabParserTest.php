<?php

// file generated with AI assistance: Claude Code - 2026-12-03 22:04:30 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\Tests\Unit\Adapter;

use Dmstr\Webhook\Adapter\GitlabParser;
use Dmstr\Webhook\Adapter\MarkdownMention;
use Dmstr\Webhook\Adapter\VerificationStrategy;
use Dmstr\Webhook\Adapter\WebhookRemoteEvent;
use Dmstr\Webhook\Model\EventContext;
use Dmstr\Webhook\Model\Fact;
use Dmstr\Webhook\Model\Reference;
use Dmstr\Webhook\Tests\Support\GitlabFixtures;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\RemoteEvent\RemoteEvent;
use Symfony\Component\Webhook\Exception\RejectWebhookException;

/**
 * The GitLab adapter on the fixtures of {@see GitlabFixtures}: token check,
 * hook kinds, event types, references, facts, the mention rule, the
 * declared filter attributes, dedupe keys (including the accepted
 * collision), the event time, and that no text of the delivery reaches the
 * context, the type or the dedupe key.
 */
final class GitlabParserTest extends TestCase
{
    private const string HANDLE = GitlabFixtures::BOT_HANDLE;

    public function testStrategyAndDeclaredAttributes(): void
    {
        $parser = new GitlabParser();

        self::assertSame(VerificationStrategy::HeaderToken, $parser->verificationStrategy());
        self::assertSame(['action', 'noteable_type', 'project_id', 'project_path', 'target_iid'], $parser->filterAttributes()->names());
        self::assertSame(GitlabParser::ATTRIBUTES, $parser->filterAttributes()->all());
    }

    /**
     * @return iterable<string, array{array<string, string|null>, string}>
     */
    public static function rejectedTokens(): iterable
    {
        yield 'wrong token' => [[GitlabParser::TOKEN_HEADER => 'another-endpoint-secret-0123456789abcdef'], GitlabFixtures::TOKEN];
        yield 'token with a suffix' => [[GitlabParser::TOKEN_HEADER => GitlabFixtures::TOKEN.'x'], GitlabFixtures::TOKEN];
        yield 'missing token' => [[GitlabParser::TOKEN_HEADER => null], GitlabFixtures::TOKEN];
        yield 'empty token' => [[GitlabParser::TOKEN_HEADER => ''], GitlabFixtures::TOKEN];
        yield 'token in another header' => [[GitlabParser::TOKEN_HEADER => null, 'X-Webhook-Token' => GitlabFixtures::TOKEN], GitlabFixtures::TOKEN];
        yield 'empty secret and empty token' => [[GitlabParser::TOKEN_HEADER => ''], ''];
    }

    /**
     * @param array<string, string|null> $headers
     */
    #[DataProvider('rejectedTokens')]
    public function testRejectsAWrongMissingOrEmptyToken(array $headers, string $secret): void
    {
        $this->expectException(RejectWebhookException::class);

        new GitlabParser()->parse(GitlabFixtures::request('note-merge-request-mention', headers: $headers), $secret);
    }

    /**
     * Every fixture: its type (null: accepted without an event).
     *
     * @return iterable<string, array{string, string|null}>
     */
    public static function types(): iterable
    {
        foreach (GitlabFixtures::names() as $name) {
            yield $name => [$name, match (true) {
                'push' === $name => null,
                str_starts_with($name, 'note-') => GitlabParser::TYPE_NOTE,
                str_starts_with($name, 'merge-request-') => GitlabParser::TYPE_MERGE_REQUEST,
                str_starts_with($name, 'tag-push-') => GitlabParser::TYPE_TAG_PUSH,
                default => 'unexpected fixture',
            }];
        }
    }

    #[DataProvider('types')]
    public function testTypeAndUnchangedPayload(string $fixture, ?string $type): void
    {
        $event = self::parse($fixture);

        if (null === $type) {
            self::assertNull($event);

            return;
        }
        self::assertInstanceOf(WebhookRemoteEvent::class, $event);
        self::assertSame($type, $event->getName());
        self::assertSame(GitlabFixtures::payload($fixture), $event->getPayload());
    }

    /**
     * @return iterable<string, array{array<string, string|null>, \Closure(array<mixed>): array<mixed>}>
     */
    public static function skipped(): iterable
    {
        $same = static fn (array $payload): array => $payload;
        yield 'note on a commit' => [[], static fn (array $payload): array => array_replace_recursive($payload, ['object_attributes' => ['noteable_type' => 'Commit']])];
        yield 'note on a snippet' => [[], static fn (array $payload): array => array_replace_recursive($payload, ['object_attributes' => ['noteable_type' => 'Snippet']])];
        yield 'note without noteable type' => [[], static function (array $payload): array {
            unset($payload['object_attributes']['noteable_type']);

            return $payload;
        }];
        yield 'issue hook' => [[GitlabParser::EVENT_HEADER => 'Issue Hook'], $same];
        yield 'pipeline hook' => [[GitlabParser::EVENT_HEADER => 'Pipeline Hook'], $same];
        yield 'no event header' => [[GitlabParser::EVENT_HEADER => null], $same];
        yield 'header and object kind disagree' => [[GitlabParser::EVENT_HEADER => GitlabParser::HOOK_MERGE_REQUEST], $same];
        yield 'object kind missing' => [[], static function (array $payload): array {
            unset($payload['object_kind']);

            return $payload;
        }];
    }

    /**
     * @param array<string, string|null>             $headers
     * @param \Closure(array<mixed>): array<mixed> $change
     */
    #[DataProvider('skipped')]
    public function testOtherHookKindsAndNoteablesGiveNoEvent(array $headers, \Closure $change): void
    {
        $body = json_encode($change(GitlabFixtures::payload('note-merge-request-mention')), \JSON_THROW_ON_ERROR);

        self::assertNull(new GitlabParser()->parse(GitlabFixtures::request('note-merge-request-mention', headers: $headers, body: $body), GitlabFixtures::TOKEN));
    }

    public function testANonJsonBodyGivesNoEvent(): void
    {
        self::assertNull(new GitlabParser()->parse(GitlabFixtures::request('note-merge-request-mention', body: 'not json'), GitlabFixtures::TOKEN));
    }

    public function testNoteOnAMergeRequest(): void
    {
        $context = self::context('note-merge-request-mention');

        self::assertSame(GitlabFixtures::ANN_ID, $context->actorId());
        self::assertSame('Ann Example', $context->actor?->displayName);
        self::assertEquals(new Reference(Reference::PROJECT, '101'), $context->project);
        self::assertEquals(new Reference(Reference::MERGE_REQUEST, '12'), $context->target);
        self::assertEquals(new Reference(Reference::NOTE, '70001'), $context->note);
        self::assertSame(Reference::DISCUSSION, $context->discussion?->kind);
        self::assertSame(GitlabFixtures::payload('note-merge-request-mention')['object_attributes']['discussion_id'], $context->discussion->id);
        self::assertSame([
            'project_id' => 101,
            'project_path' => GitlabFixtures::PROJECT_PATH,
            'noteable_type' => 'MergeRequest',
            'target_iid' => 12,
        ], $context->attributes);
        self::assertEquals(new \DateTimeImmutable('2026-01-15 09:12:23 UTC'), WebhookRemoteEvent::timeOf(self::event('note-merge-request-mention')));
    }

    public function testNoteOnAnIssue(): void
    {
        $context = self::context('note-issue-mention');

        self::assertEquals(new Reference(Reference::ISSUE, (string) GitlabFixtures::ISSUE_IID), $context->target);
        self::assertEquals(new Reference(Reference::NOTE, '70002'), $context->note);
        self::assertSame('Issue', $context->attribute('noteable_type'));
        self::assertSame(GitlabFixtures::ISSUE_IID, $context->attribute('target_iid'));
    }

    public function testAReplyCarriesTheDiscussionOfItsThread(): void
    {
        $start = self::context('note-thread-start');
        $reply = self::context('note-thread-reply');

        self::assertNotNull($reply->discussion);
        self::assertEquals($start->discussion, $reply->discussion);
        self::assertNotEquals($start->note, $reply->note);
        self::assertNotEquals(self::context('note-merge-request-mention')->discussion, $reply->discussion);
    }

    public function testMergeRequestHook(): void
    {
        $event = self::event('merge-request-open');
        $context = WebhookRemoteEvent::contextOf($event);

        self::assertSame(GitlabFixtures::ANN_ID, $context->actorId());
        self::assertEquals(new Reference(Reference::PROJECT, '101'), $context->project);
        self::assertEquals(new Reference(Reference::MERGE_REQUEST, '12'), $context->target);
        self::assertNull($context->note);
        self::assertNull($context->discussion);
        self::assertSame(['project_id' => 101, 'project_path' => GitlabFixtures::PROJECT_PATH, 'target_iid' => 12, 'action' => 'open'], $context->attributes);
        self::assertEquals(new \DateTimeImmutable('2026-01-15 09:12:20 UTC'), WebhookRemoteEvent::timeOf($event));
    }

    public function testTagPushHook(): void
    {
        $event = self::event('tag-push-create');
        $context = WebhookRemoteEvent::contextOf($event);

        self::assertSame(GitlabFixtures::ANN_ID, $context->actorId());
        self::assertSame('Ann Example', $context->actor?->displayName);
        self::assertEquals(new Reference(Reference::PROJECT, '101'), $context->project);
        self::assertEquals(new Reference(GitlabParser::TAG, '1.4.0'), $context->target);
        self::assertNull($context->note);
        self::assertSame(['project_id' => 101, 'project_path' => GitlabFixtures::PROJECT_PATH], $context->attributes);
        self::assertNull(WebhookRemoteEvent::timeOf($event));
    }

    /**
     * Facts per fixture: system generated, edit, confidential, mentions the
     * endpoint (handle {@see GitlabFixtures::BOT_HANDLE}).
     *
     * @return iterable<string, array{string, list<Fact>}>
     */
    public static function facts(): iterable
    {
        $y = Fact::Yes;
        $n = Fact::No;
        $u = Fact::Unknown;

        yield 'mention on a merge request' => ['note-merge-request-mention', [$n, $n, $n, $y]];
        yield 'mention on an issue' => ['note-issue-mention', [$n, $n, $n, $y]];
        yield 'thread start without mention' => ['note-thread-start', [$n, $n, $n, $n]];
        yield 'reply with mention' => ['note-thread-reply', [$n, $n, $n, $y]];
        yield 'mention only in code, longer handle' => ['note-mention-in-code-only', [$n, $n, $n, $n]];
        yield 'own note of the bot' => ['note-own-bot', [$n, $n, $n, $n]];
        yield 'system note' => ['note-system', [$y, $n, $n, $n]];
        yield 'edited note' => ['note-edited', [$n, $y, $n, $y]];
        yield 'confidential issue' => ['note-confidential-issue', [$n, $n, $y, $y]];
        yield 'internal note' => ['note-internal', [$n, $n, $y, $y]];
        yield 'renamed actor' => ['note-renamed-actor', [$n, $n, $n, $y]];
        yield 'reused name' => ['note-reused-name', [$n, $n, $n, $y]];
        yield 'merge request open' => ['merge-request-open', [$u, $u, $n, $n]];
        yield 'merge request update' => ['merge-request-update-labels', [$u, $u, $n, $n]];
        yield 'tag push' => ['tag-push-delete', [$u, $u, $n, $n]];
    }

    /**
     * @param list<Fact> $expected
     */
    #[DataProvider('facts')]
    public function testFacts(string $fixture, array $expected): void
    {
        $facts = self::context($fixture)->facts;

        self::assertSame($expected, [$facts->systemGenerated, $facts->edit, $facts->confidential, $facts->mentionsEndpoint]);
    }

    public function testInternalNoteIsConfidentialByItsEventTypeAlone(): void
    {
        $payload = GitlabFixtures::payload('note-internal');
        self::assertSame('confidential_note', $payload['event_type']);
        self::assertFalse($payload['issue']['confidential']);
        self::assertArrayNotHasKey('internal', $payload['object_attributes']);
        self::assertArrayNotHasKey('confidential', $payload['object_attributes']);

        self::assertSame(Fact::Yes, self::context('note-internal')->facts->confidential);
    }

    public function testConfidentialIssueCountsEvenOnThePlainNoteHook(): void
    {
        $payload = GitlabFixtures::payload('note-confidential-issue');
        $payload['event_type'] = 'note';
        $request = GitlabFixtures::request('note-confidential-issue', headers: [GitlabParser::EVENT_HEADER => GitlabParser::HOOK_NOTE], body: json_encode($payload, \JSON_THROW_ON_ERROR));

        self::assertSame(Fact::Yes, WebhookRemoteEvent::contextOf(self::parsed($request))->facts->confidential);
    }

    public function testWithoutAHandleTheMentionIsUnknown(): void
    {
        foreach ([null, ''] as $handle) {
            $event = self::parsed(GitlabFixtures::request('note-merge-request-mention', $handle));
            self::assertSame(Fact::Unknown, WebhookRemoteEvent::contextOf($event)->facts->mentionsEndpoint);
        }
        // Merge request and tag push hooks mention nobody, handle or not.
        self::assertSame(Fact::No, WebhookRemoteEvent::contextOf(self::parsed(GitlabFixtures::request('merge-request-open', null)))->facts->mentionsEndpoint);
    }

    public function testAnEditWithoutTimestampsIsUnknown(): void
    {
        $payload = GitlabFixtures::payload('note-edited');
        unset($payload['object_attributes']['created_at']);

        $event = self::parsed(GitlabFixtures::request('note-edited', body: json_encode($payload, \JSON_THROW_ON_ERROR)));

        self::assertSame(Fact::Unknown, WebhookRemoteEvent::contextOf($event)->facts->edit);
    }

    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function mentions(): iterable
    {
        yield 'at the start' => ['@agent-example please look', true];
        yield 'other case' => ['@Agent-Example please look', true];
        yield 'upper case in the middle' => ['please look, @AGENT-EXAMPLE', true];
        yield 'only word' => ['@agent-example', true];
        yield 'only word with spaces' => ["  @agent-example\n", true];
        yield 'end of sentence, full stop' => ['Please look, @agent-example.', true];
        yield 'end of sentence, question mark' => ['Can you look, @agent-example?', true];
        yield 'followed by a comma' => ['@agent-example, please look', true];
        yield 'followed by a colon' => ['@agent-example: please look', true];
        yield 'in parentheses' => ['please look (@agent-example)', true];
        yield 'after a line break' => ["First line\n@agent-example second line", true];
        yield 'longer handle with a hyphen' => ['@agent-example-bot please look', false];
        yield 'longer handle with a digit' => ['@agent-example2 please look', false];
        yield 'longer handle with an underscore' => ['@agent-example_bot please look', false];
        yield 'longer handle with a dot' => ['@agent-example.bot please look', false];
        yield 'shorter handle' => ['@agent-exampl please look', false];
        yield 'without the at sign' => ['agent-example please look', false];
        yield 'inside an e-mail address' => ['write to someone@agent-example.example.com', false];
        yield 'inside a path' => ['see group/@agent-example', false];
        yield 'inline code' => ['use `@agent-example` to ask', false];
        yield 'inline code with two backticks' => ['use ``@agent-example`` to ask', false];
        yield 'fenced code block' => ["Example:\n```\n@agent-example explain\n```\n", false];
        yield 'fenced code block with info string' => ["```text\n@agent-example explain\n```", false];
        yield 'tilde fence' => ["~~~\n@agent-example explain\n~~~", false];
        yield 'unclosed fence' => ["```\n@agent-example explain", false];
        yield 'longer closing fence' => ["```\n@agent-example\n`````\nno mention here", false];
        yield 'mention after a closed fence' => ["```\ncode\n```\n@agent-example please look", true];
        yield 'mention next to inline code' => ['run `make` and tell me, @agent-example', true];
        yield 'unmatched backtick' => ['a ` and @agent-example', true];
        yield 'code only and a longer handle' => ["Use `@agent-example` or ask @agent-example-bot:\n\n```\n@agent-example explain this\n```", false];
        yield 'empty text' => ['', false];
    }

    #[DataProvider('mentions')]
    public function testMentionRule(string $text, bool $expected): void
    {
        self::assertSame($expected, MarkdownMention::mentions($text, self::HANDLE));
        // The configured handle may carry its `@`.
        self::assertSame($expected, MarkdownMention::mentions($text, '@'.self::HANDLE));
        self::assertSame($expected, MarkdownMention::mentions($text, strtoupper(self::HANDLE)));

        $payload = GitlabFixtures::payload('note-merge-request-mention');
        $payload['object_attributes']['note'] = $text;
        $event = self::parsed(GitlabFixtures::request('note-merge-request-mention', body: json_encode($payload, \JSON_THROW_ON_ERROR)));
        self::assertSame(Fact::fromBool($expected), WebhookRemoteEvent::contextOf($event)->facts->mentionsEndpoint);
    }

    public function testAnEmptyHandleIsNeverMentioned(): void
    {
        self::assertFalse(MarkdownMention::mentions('@ hello', ''));
        self::assertFalse(MarkdownMention::mentions('@ hello', '@'));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function dedupeKeys(): iterable
    {
        yield 'note' => ['note-merge-request-mention', 'gitlab:note:101:70001:2026-01-15 09:12:23 UTC'];
        yield 'note on an issue' => ['note-issue-mention', 'gitlab:note:101:70002:2026-01-15 09:12:24 UTC'];
        yield 'edited note' => ['note-edited', 'gitlab:note:101:70002:2026-01-15 09:16:40 UTC'];
        yield 'merge request open' => ['merge-request-open', 'gitlab:merge_request:101:12:open:2026-01-15 09:12:20 UTC'];
        yield 'merge request update' => ['merge-request-update-description', 'gitlab:merge_request:101:12:update:2026-01-15 09:12:32 UTC'];
        yield 'merge request approved' => ['merge-request-approved', 'gitlab:merge_request:101:12:approved:2026-01-15 09:12:32 UTC'];
        yield 'tag push create' => ['tag-push-create', 'gitlab:tag_push:101:refs/tags/1.4.0:0000000000000000000000000000000000000000:3f2a9c1e7b4d8a6f0e5c2b9d1a7f4e8c6b3d0a92'];
        yield 'tag push delete' => ['tag-push-delete', 'gitlab:tag_push:101:refs/tags/1.4.0:3f2a9c1e7b4d8a6f0e5c2b9d1a7f4e8c6b3d0a92:0000000000000000000000000000000000000000'];
    }

    #[DataProvider('dedupeKeys')]
    public function testDedupeKey(string $fixture, string $expected): void
    {
        self::assertSame($expected, self::event($fixture)->getId());
    }

    public function testDedupeKeysTellApartWhatIsNew(): void
    {
        $key = static fn (string $fixture): string => self::event($fixture)->getId();

        // Original and edit, two actions on one merge request, create and
        // delete of one tag: distinct events.
        self::assertNotSame($key('note-issue-mention'), $key('note-edited'));
        self::assertNotSame($key('merge-request-open'), $key('merge-request-update-description'));
        self::assertNotSame($key('merge-request-update-description'), $key('merge-request-approved'));
        self::assertNotSame($key('tag-push-create'), $key('tag-push-delete'));

        // Accepted collision: two updates of one merge request within the
        // same second (description, then labels) are one event.
        self::assertNotSame(GitlabFixtures::body('merge-request-update-description'), GitlabFixtures::body('merge-request-update-labels'));
        self::assertSame($key('merge-request-update-description'), $key('merge-request-update-labels'));
    }

    public function testTheDeliveryUuidIsNotPartOfTheKey(): void
    {
        // A captured "Resend Request": the identical body with a new UUID.
        $uuid = GitlabFixtures::headers('note-merge-request-mention')['X-Gitlab-Event-UUID'];
        self::assertSame(GitlabFixtures::body('note-merge-request-mention'), GitlabFixtures::body('note-merge-request-mention-resend'));
        self::assertNotSame($uuid, GitlabFixtures::headers('note-merge-request-mention-resend')['X-Gitlab-Event-UUID']);
        $original = self::event('note-merge-request-mention');
        $resend = self::event('note-merge-request-mention-resend');
        $without = self::parsed(GitlabFixtures::request('note-merge-request-mention', headers: ['X-Gitlab-Event-UUID' => null]));

        self::assertSame($original->getId(), $resend->getId());
        self::assertSame($original->getId(), $without->getId());
        foreach (GitlabFixtures::names() as $fixture) {
            $event = self::parse($fixture);
            if (null !== $event) {
                self::assertStringNotContainsString(GitlabFixtures::headers($fixture)['X-Gitlab-Event-UUID'], $event->getId(), $fixture);
            }
        }
        self::assertStringNotContainsString($uuid, $original->getId());
    }

    public function testAKeyWithAMissingPartFallsBackToTheBodyHash(): void
    {
        $payload = GitlabFixtures::payload('merge-request-open');
        unset($payload['object_attributes']['action']);
        $body = json_encode($payload, \JSON_THROW_ON_ERROR);

        $event = self::parsed(GitlabFixtures::request('merge-request-open', body: $body));

        self::assertSame('gitlab:merge_request:sha256:'.hash('sha256', $body), $event->getId());
        self::assertSame(['project_id' => 101, 'project_path' => GitlabFixtures::PROJECT_PATH, 'target_iid' => 12], WebhookRemoteEvent::contextOf($event)->attributes);
    }

    #[DataProvider('types')]
    public function testAttributesAreDeclaredAndOfTheirKind(string $fixture, ?string $type): void
    {
        $event = self::parse($fixture);
        if (null === $type || null === $event) {
            self::assertNull($event);

            return;
        }

        $declared = new GitlabParser()->filterAttributes();
        $attributes = WebhookRemoteEvent::contextOf($event)->attributes;
        self::assertNotSame([], $attributes);
        foreach ($attributes as $name => $value) {
            self::assertTrue($declared->accepts($name, $value), $fixture.': '.$name);
        }
    }

    /**
     * No free text of the delivery (note body, titles, descriptions, commit
     * messages) in the context, the type or the dedupe key.
     */
    #[DataProvider('types')]
    public function testNoTextOfTheDeliveryLeavesThePayload(string $fixture, ?string $type): void
    {
        $event = self::parse($fixture);
        if (null === $type || null === $event) {
            self::assertNull($event);

            return;
        }

        $texts = GitlabFixtures::texts(GitlabFixtures::payload($fixture));
        if (str_starts_with($fixture, 'note-')) {
            self::assertContains(trim(GitlabFixtures::payload($fixture)['object_attributes']['note']), $texts);
        }
        $exposed = var_export(WebhookRemoteEvent::contextOf($event), true).$event->getName().$event->getId();
        foreach ($texts as $text) {
            self::assertStringNotContainsString($text, $exposed, $fixture);
        }
    }

    private static function parse(string $fixture): ?RemoteEvent
    {
        $event = new GitlabParser()->parse(GitlabFixtures::request($fixture), GitlabFixtures::TOKEN);
        self::assertTrue(null === $event || $event instanceof RemoteEvent);

        return $event;
    }

    private static function event(string $fixture): RemoteEvent
    {
        $event = self::parse($fixture);
        self::assertInstanceOf(RemoteEvent::class, $event);

        return $event;
    }

    private static function parsed(Request $request): RemoteEvent
    {
        $event = new GitlabParser()->parse($request, GitlabFixtures::TOKEN);
        self::assertInstanceOf(RemoteEvent::class, $event);

        return $event;
    }

    private static function context(string $fixture): EventContext
    {
        return WebhookRemoteEvent::contextOf(self::event($fixture));
    }
}
