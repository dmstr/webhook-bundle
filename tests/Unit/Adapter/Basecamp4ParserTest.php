<?php

// file generated with AI assistance: Claude Code - 2026-12-03 22:59:36 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\Tests\Unit\Adapter;

use Dmstr\Webhook\Adapter\Basecamp4Parser;
use Dmstr\Webhook\Adapter\VerificationStrategy;
use Dmstr\Webhook\Adapter\WebhookRemoteEvent;
use Dmstr\Webhook\Intake\WebhookIntake;
use Dmstr\Webhook\Model\Actor;
use Dmstr\Webhook\Model\EventContext;
use Dmstr\Webhook\Model\Fact;
use Dmstr\Webhook\Model\Reference;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Webhook\Exception\RejectWebhookException;

/**
 * The Basecamp 4 adapter on inline payloads in the documented shape
 * (invented values): path secret check, type and dedupe key per kind, the
 * actor, project and recording references, the edit rule, the declared
 * filter attributes, the event time, the unchanged payload, and that no
 * text of the delivery reaches the context.
 */
final class Basecamp4ParserTest extends TestCase
{
    private const string SECRET = 'basecamp-path-secret-0123456789abcdefgh';

    private const string TITLE = 'Invented title of the recording';
    private const string CONTENT = '<div>Invented content of the recording</div>';
    private const string DETAIL = 'invented-detail-text';
    private const string RECORDING_CREATOR = 'Robin Recorder';
    private const string BUCKET_NAME = 'Invented Project Name';

    public function testStrategyAndDeclaredAttributes(): void
    {
        $parser = new Basecamp4Parser();

        self::assertSame('basecamp4', Basecamp4Parser::SOURCE);
        self::assertSame(VerificationStrategy::PathSecret, $parser->verificationStrategy());
        self::assertSame(['kind', 'project_id', 'recording_type'], $parser->filterAttributes()->names());
        self::assertSame(Basecamp4Parser::ATTRIBUTES, $parser->filterAttributes()->all());
    }

    /**
     * @return iterable<string, array{string|null, string, array<string, string>}>
     */
    public static function rejectedSecrets(): iterable
    {
        yield 'wrong secret' => ['another-path-secret-0123456789abcdefghij', self::SECRET, []];
        yield 'missing segment' => [null, self::SECRET, []];
        yield 'empty segment' => ['', self::SECRET, []];
        yield 'empty endpoint secret' => ['', '', []];
        yield 'any segment, empty endpoint secret' => [self::SECRET, '', []];
        yield 'prefix of the secret' => [substr(self::SECRET, 0, -1), self::SECRET, []];
        yield 'secret with a suffix' => [self::SECRET.'x', self::SECRET, []];
        yield 'secret with a prefix' => ['x'.self::SECRET, self::SECRET, []];
        yield 'secret in a header instead of the path' => [null, self::SECRET, ['X-Webhook-Token' => self::SECRET]];
        yield 'secret as bearer instead of the path' => [null, self::SECRET, ['Authorization' => 'Bearer '.self::SECRET]];
    }

    /**
     * @param array<string, string> $headers
     */
    #[DataProvider('rejectedSecrets')]
    public function testRejectsAWrongMissingOrEmptyPathSecret(?string $presented, string $secret, array $headers): void
    {
        $this->expectException(RejectWebhookException::class);

        new Basecamp4Parser()->parse(self::request(self::payload(), $presented, $headers), $secret);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function kinds(): iterable
    {
        foreach (['message_created', 'comment_created', 'todo_completed', 'kanban_card_moved', 'message_content_updated', 'todo_assignment_changed', 'question_answer_created', 'some_future_kind_2'] as $kind) {
            yield $kind => [$kind];
        }
    }

    #[DataProvider('kinds')]
    public function testTypeAndKeyPerKind(string $kind): void
    {
        $event = self::parse(self::payload(['kind' => $kind]));

        self::assertSame('basecamp4.'.$kind, $event->getName());
        self::assertSame('basecamp4:event:9100000001', $event->getId());
        self::assertSame($kind, $event->getContext()->attribute('kind'));
    }

    public function testTheEventIdAsIntOrDigitStringGivesTheSameKey(): void
    {
        self::assertSame('basecamp4:event:9100000001', self::parse(self::payload(['id' => 9100000001]))->getId());
        self::assertSame('basecamp4:event:9100000001', self::parse(self::payload(['id' => '9100000001']))->getId());
    }

    /**
     * @return iterable<string, array{\Closure(array<mixed>): array<mixed>, bool}>
     */
    public static function bodyHashKeys(): iterable
    {
        yield 'no id' => [static fn (array $p): array => self::without($p, 'id'), true];
        yield 'id null' => [static fn (array $p): array => ['id' => null] + $p, true];
        yield 'negative id' => [static fn (array $p): array => ['id' => -5] + $p, true];
        yield 'id with letters' => [static fn (array $p): array => ['id' => '91abc'] + $p, true];
        yield 'id as float' => [static fn (array $p): array => ['id' => 1.5] + $p, true];
        yield 'no kind' => [static fn (array $p): array => self::without($p, 'kind'), false];
        yield 'kind with capitals' => [static fn (array $p): array => ['kind' => 'Message_Created'] + $p, false];
        yield 'kind with a dot' => [static fn (array $p): array => ['kind' => 'message.created'] + $p, false];
        yield 'empty kind' => [static fn (array $p): array => ['kind' => ''] + $p, false];
        yield 'kind too long' => [static fn (array $p): array => ['kind' => str_repeat('a', 101)] + $p, false];
        yield 'kind not a string' => [static fn (array $p): array => ['kind' => 42] + $p, false];
    }

    /**
     * @param \Closure(array<mixed>): array<mixed> $change
     */
    #[DataProvider('bodyHashKeys')]
    public function testWithoutUsableIdOrKindTheKeyIsTheBodyHash(\Closure $change, bool $kindValid): void
    {
        $body = self::json($change(self::payload()));
        $event = self::parseBody($body);

        self::assertSame('basecamp4:event:sha256:'.hash('sha256', $body), $event->getId());
        self::assertSame(self::parseBody($body)->getId(), $event->getId());
        self::assertSame($kindValid ? 'basecamp4.message_created' : Basecamp4Parser::TYPE_UNKNOWN, $event->getName());
        if (!$kindValid) {
            self::assertNull($event->getContext()->attribute('kind'));
            self::assertSame(Fact::Unknown, $event->getContext()->facts->edit);
        }
    }

    public function testDifferentBodiesWithoutIdGetDifferentKeys(): void
    {
        $a = self::parse(self::without(self::payload(), 'id'));
        $b = self::parse(self::without(self::payload(['kind' => 'comment_created']), 'id'));

        self::assertNotSame($a->getId(), $b->getId());
    }

    public function testHeadersNeverEnterTheKey(): void
    {
        $body = self::json(self::payload());
        $a = self::parseBody($body, ['X-Request-Id' => '00000000-0000-4000-8000-000000000001']);
        $b = self::parseBody($body, ['X-Request-Id' => '00000000-0000-4000-8000-000000000002']);

        self::assertSame($a->getId(), $b->getId());

        $body = self::json(self::without(self::payload(), 'id'));
        self::assertSame(self::parseBody($body, ['X-Request-Id' => 'a'])->getId(), self::parseBody($body, ['X-Request-Id' => 'b'])->getId());
    }

    public function testANonJsonBodyIsAnUnknownEventWithAnEmptyPayload(): void
    {
        $event = self::parseBody('not json');

        self::assertSame(Basecamp4Parser::TYPE_UNKNOWN, $event->getName());
        self::assertSame('basecamp4:event:sha256:'.hash('sha256', 'not json'), $event->getId());
        self::assertSame([], $event->getPayload());
        self::assertEquals(EventContext::none(), $event->getContext());
        self::assertNull($event->getTime());
    }

    public function testContext(): void
    {
        $context = self::parse(self::payload())->getContext();

        self::assertEquals(new Actor('9200000001', 'Alex Example'), $context->actor);
        self::assertEquals(new Reference(Reference::PROJECT, '9300000001'), $context->project);
        self::assertEquals(new Reference(Basecamp4Parser::RECORDING, '9400000001'), $context->target);
        self::assertSame('recording', Basecamp4Parser::RECORDING);
        self::assertNull($context->note);
        self::assertNull($context->discussion);
        self::assertSame(['kind' => 'message_created', 'project_id' => 9300000001, 'recording_type' => 'Message'], $context->attributes);
    }

    /**
     * @return iterable<string, array{mixed, ?string}>
     */
    public static function creatorIds(): iterable
    {
        yield 'int' => [9200000001, '9200000001'];
        yield 'digit string' => ['9200000001', '9200000001'];
        yield 'name instead of id' => ['Alex Example', null];
        yield 'e-mail instead of id' => ['alex@example.com', null];
        yield 'negative' => [-1, null];
        yield 'null' => [null, null];
        yield 'bool' => [true, null];
    }

    #[DataProvider('creatorIds')]
    public function testActorId(mixed $id, ?string $expected): void
    {
        $payload = self::payload();
        $payload['creator']['id'] = $id;

        self::assertSame($expected, self::parse($payload)->getContext()->actorId());
    }

    public function testWithoutCreatorThereIsNoActor(): void
    {
        self::assertNull(self::parse(self::without(self::payload(), 'creator'))->getContext()->actor);

        $payload = self::payload();
        unset($payload['creator']['name']);
        self::assertEquals(new Actor('9200000001'), self::parse($payload)->getContext()->actor);
    }

    public function testTheRecordingCreatorIsNotTheActor(): void
    {
        // The actor is the top-level creator (who caused the event), not
        // the creator of the recording.
        self::assertSame('9200000001', self::parse(self::payload())->getContext()->actorId());
        self::assertNull(self::parse(self::without(self::payload(), 'creator'))->getContext()->actorId());
    }

    public function testTheProjectComesFromTheRecordingBucketOnly(): void
    {
        $payload = self::payload();
        $payload['bucket'] = ['id' => 9399999999, 'name' => self::BUCKET_NAME, 'type' => 'Project'];
        $context = self::parse($payload)->getContext();
        self::assertSame('9300000001', $context->project?->id);
        self::assertSame(9300000001, $context->attribute('project_id'));

        unset($payload['recording']['bucket']);
        $context = self::parse($payload)->getContext();
        self::assertNull($context->project);
        self::assertNull($context->attribute('project_id'));
    }

    public function testDigitStringIdsOfProjectAndRecording(): void
    {
        $payload = self::payload();
        $payload['recording']['id'] = '9400000001';
        $payload['recording']['bucket']['id'] = '9300000001';
        $context = self::parse($payload)->getContext();

        self::assertEquals(new Reference(Reference::PROJECT, '9300000001'), $context->project);
        self::assertEquals(new Reference(Basecamp4Parser::RECORDING, '9400000001'), $context->target);
        self::assertSame(9300000001, $context->attribute('project_id'));
    }

    public function testWithoutRecordingThereIsNoProjectTargetOrType(): void
    {
        $context = self::parse(self::without(self::payload(), 'recording'))->getContext();

        self::assertNull($context->project);
        self::assertNull($context->target);
        self::assertSame(['kind' => 'message_created'], $context->attributes);
    }

    /**
     * @return iterable<string, array{string, Fact}>
     */
    public static function editFacts(): iterable
    {
        yield 'message_title_updated' => ['message_title_updated', Fact::Yes];
        yield 'message_content_updated' => ['message_content_updated', Fact::Yes];
        yield 'todo_content_updated' => ['todo_content_updated', Fact::Yes];
        yield 'kanban_card_title_updated' => ['kanban_card_title_updated', Fact::Yes];
        yield 'message_created' => ['message_created', Fact::No];
        yield 'comment_created' => ['comment_created', Fact::No];
        yield 'question_answer_created' => ['question_answer_created', Fact::No];
        yield 'message_active' => ['message_active', Fact::Unknown];
        yield 'message_copied' => ['message_copied', Fact::Unknown];
        yield 'message_archived' => ['message_archived', Fact::Unknown];
        yield 'message_trashed' => ['message_trashed', Fact::Unknown];
        yield 'message_deleted' => ['message_deleted', Fact::Unknown];
        yield 'todo_completed' => ['todo_completed', Fact::Unknown];
        yield 'kanban_card_moved' => ['kanban_card_moved', Fact::Unknown];
        yield 'todo_assignment_changed' => ['todo_assignment_changed', Fact::Unknown];
        yield 'message_subscribers_changed' => ['message_subscribers_changed', Fact::Unknown];
        yield 'unknown future kind' => ['something_new', Fact::Unknown];
    }

    #[DataProvider('editFacts')]
    public function testEditRuleAndOtherFactsUnknown(string $kind, Fact $edit): void
    {
        $facts = self::parse(self::payload(['kind' => $kind]))->getContext()->facts;

        self::assertSame($edit, $facts->edit);
        self::assertSame(Fact::Unknown, $facts->systemGenerated);
        self::assertSame(Fact::Unknown, $facts->confidential);
        self::assertSame(Fact::Unknown, $facts->mentionsEndpoint);
    }

    public function testTheEndpointHandleChangesNoFact(): void
    {
        $request = self::request(self::payload(['kind' => 'comment_created']), self::SECRET);
        $request->attributes->set(WebhookIntake::ENDPOINT_HANDLE_ATTRIBUTE, 'robin');
        $event = new Basecamp4Parser()->parse($request, self::SECRET);

        self::assertInstanceOf(WebhookRemoteEvent::class, $event);
        self::assertSame(Fact::Unknown, $event->getContext()->facts->mentionsEndpoint);
    }

    public function testAttributesAreDeclaredAndOfTheirKind(): void
    {
        $parser = new Basecamp4Parser();
        foreach (self::parse(self::payload(['kind' => 'kanban_card_moved'], ['type' => 'Kanban::Card']))->getContext()->attributes as $name => $value) {
            self::assertTrue($parser->filterAttributes()->accepts($name, $value), $name);
        }
        self::assertSame('Kanban::Card', self::parse(self::payload([], ['type' => 'Kanban::Card']))->getContext()->attribute('recording_type'));
    }

    public function testEventTime(): void
    {
        self::assertEquals(new \DateTimeImmutable('2026-11-20T10:15:30.123Z'), self::parse(self::payload())->getTime());
        self::assertEquals(new \DateTimeImmutable('2026-11-20T11:15:30.123+01:00'), self::parse(self::payload(['created_at' => '2026-11-20T11:15:30.123+01:00']))->getTime());
        self::assertNull(self::parse(self::payload(['created_at' => 'yesterday']))->getTime());
        self::assertNull(self::parse(self::payload(['created_at' => 1795773600]))->getTime());
        self::assertNull(self::parse(self::without(self::payload(), 'created_at'))->getTime());
    }

    public function testThePayloadIsTheDecodedBody(): void
    {
        $payload = self::payload();

        self::assertSame($payload, self::parse($payload)->getPayload());
    }

    public function testNoTextOfTheDeliveryLeavesThePayload(): void
    {
        $event = self::parse(self::payload());
        $context = $event->getContext();
        $exposed = json_encode([
            $event->getName(),
            $event->getId(),
            $context->project,
            $context->target,
            $context->actor?->id,
            $context->attributes,
        ], \JSON_THROW_ON_ERROR);

        foreach ([self::TITLE, self::CONTENT, self::DETAIL, self::RECORDING_CREATOR, self::BUCKET_NAME, 'Invented Board', 'alex@example.com'] as $text) {
            self::assertStringNotContainsString($text, $exposed);
            self::assertStringContainsString($text, json_encode($event->getPayload(), \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_SLASHES));
        }
        // The only name in the context is the actor's display name.
        self::assertSame('Alex Example', $context->actor?->displayName);
    }

    /**
     * A delivery in the documented shape, with invented values.
     *
     * @param array<string, mixed> $top       top-level fields to replace
     * @param array<string, mixed> $recording recording fields to replace
     *
     * @return array<string, mixed>
     */
    private static function payload(array $top = [], array $recording = []): array
    {
        return array_replace([
            'id' => 9100000001,
            'kind' => 'message_created',
            'details' => ['notified_recipient_ids' => [9200000002], 'note' => self::DETAIL],
            'created_at' => '2026-11-20T10:15:30.123Z',
            'recording' => array_replace([
                'id' => 9400000001,
                'status' => 'active',
                'created_at' => '2026-11-20T10:15:29.000Z',
                'updated_at' => '2026-11-20T10:15:30.000Z',
                'title' => self::TITLE,
                'inherits_status' => true,
                'type' => 'Message',
                'url' => 'https://basecamp.example.com/1000001/buckets/9300000001/messages/9400000001.json',
                'app_url' => 'https://basecamp.example.com/1000001/buckets/9300000001/messages/9400000001',
                'parent' => ['id' => 9400000000, 'title' => 'Invented Board', 'type' => 'Message::Board'],
                'bucket' => ['id' => 9300000001, 'name' => self::BUCKET_NAME, 'type' => 'Project'],
                'creator' => ['id' => 9200000003, 'name' => self::RECORDING_CREATOR, 'email_address' => 'robin@example.com'],
                'content' => self::CONTENT,
            ], $recording),
            'creator' => [
                'id' => 9200000001,
                'name' => 'Alex Example',
                'email_address' => 'alex@example.com',
                'personable_type' => 'User',
            ],
        ], $top);
    }

    /**
     * @param array<mixed> $payload
     *
     * @return array<mixed>
     */
    private static function without(array $payload, string $key): array
    {
        unset($payload[$key]);

        return $payload;
    }

    /**
     * @param array<mixed> $payload
     */
    private static function json(array $payload): string
    {
        return json_encode($payload, \JSON_THROW_ON_ERROR);
    }

    /**
     * @param array<mixed> $payload
     */
    private static function parse(array $payload): WebhookRemoteEvent
    {
        return self::parseBody(self::json($payload));
    }

    /**
     * @param array<string, string> $headers
     */
    private static function parseBody(string $body, array $headers = []): WebhookRemoteEvent
    {
        $event = new Basecamp4Parser()->parse(self::request($body, self::SECRET, $headers), self::SECRET);
        self::assertInstanceOf(WebhookRemoteEvent::class, $event);

        return $event;
    }

    /**
     * @param array<mixed>|string   $body
     * @param array<string, string> $headers
     */
    private static function request(array|string $body, ?string $pathSecret, array $headers = []): Request
    {
        $request = Request::create('/webhook/basecamp', 'POST', content: \is_string($body) ? $body : self::json($body));
        $request->headers->set('Content-Type', 'application/json');
        foreach ($headers as $name => $value) {
            $request->headers->set($name, $value);
        }
        if (null !== $pathSecret) {
            $request->attributes->set(WebhookIntake::PATH_SECRET_ATTRIBUTE, $pathSecret);
        }

        return $request;
    }
}
