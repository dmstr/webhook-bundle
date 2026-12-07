<?php

// file generated with AI assistance: Claude Code - 2026-12-07 11:56:08 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\Tests\Unit\Answer\Reply;

use Dmstr\ApiConfiguration\Entity\ApiConfiguration;
use Dmstr\ApiConfiguration\Security\ConfigSecrets;
use Dmstr\ApiConfiguration\Security\SecretSchemaResolver;
use Dmstr\ApiConfiguration\Service\ApiExtensionRegistry;
use Dmstr\ApiPlatformUtils\Service\CredentialEncryption;
use Dmstr\OpenApiJsonSchema\Service\SchemaRegistry;
use Dmstr\Webhook\Answer\Reply\AnswerReplyResult;
use Dmstr\Webhook\Answer\Reply\Gitlab\GitlabAnswerReplyPort;
use Dmstr\Webhook\Entity\WebhookEndpoint;
use Dmstr\Webhook\Entity\WebhookEvent;
use Dmstr\Webhook\Reply\Gitlab\GitlabReplyClient;
use Dmstr\Webhook\Tests\Support\GitlabReplyFixtures;
use Dmstr\Webhook\Tests\Support\RecordingGitlabHttpClient;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use Psr\Log\NullLogger;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * The GitLab reply port over the real {@see GitlabReplyClient} on the
 * recording HTTP fake: reply in the discussion (one request), the fallback
 * to one new note after a 404 or 400 of the reply (two requests, the note
 * being quote, blank line, body), a new note without a discussion, the
 * results of unsupported targets (no request), of an unusable connection
 * (no request) and of failed requests, body and quote passed unchanged, and
 * no body, quote or token in any log record.
 */
final class GitlabAnswerReplyPortTest extends TestCase
{
    private const string BODY = "Sample answer of the agent.\n\n- with *markdown*";
    private const string QUOTE = '> @agent-example what does this change?';

    private const string MR = 'merge_request';
    private const string ISSUE = 'issue';

    private CredentialEncryption $encryption;
    private RecordingGitlabHttpClient $http;

    /** Records every log record as `<level> <message> <context as JSON>` in `$records`. */
    private AbstractLogger $logger;

    protected function setUp(): void
    {
        $this->encryption = new CredentialEncryption(random_bytes(\SODIUM_CRYPTO_SECRETBOX_KEYBYTES));
        $this->http = new RecordingGitlabHttpClient();
        $this->logger = new class extends AbstractLogger {
            /** @var list<string> */
            public array $records = [];

            public function log($level, string|\Stringable $message, array $context = []): void
            {
                $this->records[] = $level.' '.$message.' '.json_encode($context, \JSON_THROW_ON_ERROR);
            }
        };
    }

    public function testSupportsGitlabEventsOnly(): void
    {
        self::assertTrue($this->port()->supports($this->event()));
        self::assertFalse($this->port()->supports($this->event(source: 'basecamp4')));
        self::assertFalse($this->port()->supports($this->event(source: 'passthrough')));
    }

    /**
     * @return iterable<string, array{string, int, string, string}>
     */
    public static function replies(): iterable
    {
        $thread = GitlabReplyFixtures::DISCUSSION_ID;
        yield 'merge request' => [self::MR, GitlabReplyFixtures::MERGE_REQUEST_IID, 'discussion-reply-merge-request', '/api/v4/projects/101/merge_requests/12/discussions/'.$thread.'/notes'];
        yield 'issue' => [self::ISSUE, GitlabReplyFixtures::ISSUE_IID, 'discussion-reply-issue', '/api/v4/projects/101/issues/3/discussions/'.$thread.'/notes'];
    }

    #[DataProvider('replies')]
    public function testRepliesInTheDiscussion(string $targetKind, int $iid, string $fixture, string $path): void
    {
        $this->http->queue(GitlabReplyFixtures::response($fixture));

        $result = $this->port()->post($this->event(targetKind: $targetKind, targetId: (string) $iid), self::BODY, self::QUOTE);

        $request = $this->http->single();
        self::assertSame('reply_to_discussion', $request['operation']);
        self::assertSame($path, $request['path']);
        self::assertSame(['body' => self::BODY], $request['body'], 'the body is posted unchanged, without the quote');
        self::assertEquals(AnswerReplyResult::posted((string) GitlabReplyFixtures::payload($fixture)['id']), $result);
        $this->assertCleanLogs();
    }

    /**
     * @return iterable<string, array{string, string, int, string, string}>
     */
    public static function fallbacks(): iterable
    {
        yield 'discussion not found, merge request' => ['discussion-not-found', self::MR, GitlabReplyFixtures::MERGE_REQUEST_IID, 'note-merge-request', '/api/v4/projects/101/merge_requests/12/notes'];
        yield 'discussion not repliable, merge request' => ['discussion-not-repliable', self::MR, GitlabReplyFixtures::MERGE_REQUEST_IID, 'note-merge-request', '/api/v4/projects/101/merge_requests/12/notes'];
        yield 'discussion not found, issue' => ['discussion-not-found', self::ISSUE, GitlabReplyFixtures::ISSUE_IID, 'note-issue', '/api/v4/projects/101/issues/3/notes'];
        yield 'discussion not repliable, issue' => ['discussion-not-repliable', self::ISSUE, GitlabReplyFixtures::ISSUE_IID, 'note-issue', '/api/v4/projects/101/issues/3/notes'];
    }

    #[DataProvider('fallbacks')]
    public function testFallsBackToOneNewNoteWithTheQuote(string $replyFixture, string $targetKind, int $iid, string $noteFixture, string $notePath): void
    {
        $this->http->queue(GitlabReplyFixtures::response($replyFixture), GitlabReplyFixtures::response($noteFixture));

        $result = $this->port()->post($this->event(targetKind: $targetKind, targetId: (string) $iid), self::BODY, self::QUOTE);

        self::assertCount(2, $this->http->requests);
        [$reply, $note] = $this->http->requests;
        self::assertSame('reply_to_discussion', $reply['operation']);
        self::assertSame(['body' => self::BODY], $reply['body']);
        self::assertSame('add_note', $note['operation']);
        self::assertSame($notePath, $note['path']);
        self::assertSame(['body' => self::QUOTE."\n\n".self::BODY], $note['body']);
        self::assertEquals(AnswerReplyResult::posted((string) GitlabReplyFixtures::payload($noteFixture)['id']), $result);
        $this->assertCleanLogs();
    }

    /**
     * @return iterable<string, array{string|null, string|null, string|null, string}>
     */
    public static function newNotes(): iterable
    {
        yield 'no discussion, quote' => [null, null, self::QUOTE, self::QUOTE."\n\n".self::BODY];
        yield 'no discussion, no quote' => [null, null, null, self::BODY];
        yield 'no discussion, empty quote' => [null, null, '', self::BODY];
        yield 'discussion id of another kind' => ['thread', GitlabReplyFixtures::DISCUSSION_ID, self::QUOTE, self::QUOTE."\n\n".self::BODY];
    }

    #[DataProvider('newNotes')]
    public function testPostsANewNoteWithoutADiscussion(?string $discussionKind, ?string $discussionId, ?string $quote, string $expected): void
    {
        $this->http->queue(GitlabReplyFixtures::response('note-merge-request'));

        $result = $this->port()->post($this->event(discussionKind: $discussionKind, discussionId: $discussionId), self::BODY, $quote);

        $request = $this->http->single();
        self::assertSame('add_note', $request['operation']);
        self::assertSame('/api/v4/projects/101/merge_requests/12/notes', $request['path']);
        self::assertSame(['body' => $expected], $request['body']);
        self::assertEquals(AnswerReplyResult::posted((string) GitlabReplyFixtures::payload('note-merge-request')['id']), $result);
    }

    public function testPostsBodyAndQuoteUnchanged(): void
    {
        $body = "  <b>raw</b> & `code` \u{00e4}\n\n\n";
        $quote = "> line one\n> line two  ";
        $this->http->queue(GitlabReplyFixtures::response('discussion-not-found'), GitlabReplyFixtures::response('note-merge-request'));

        $this->port()->post($this->event(), $body, $quote);

        self::assertSame(['body' => $body], $this->http->requests[0]['body']);
        self::assertSame(['body' => $quote."\n\n".$body], $this->http->requests[1]['body']);
    }

    /**
     * @return iterable<string, array{array<string, string|null>}>
     */
    public static function unsupportedTargets(): iterable
    {
        yield 'commit target' => [['targetKind' => 'commit', 'targetId' => 'a1b2c3d4']];
        yield 'tag target' => [['targetKind' => 'tag', 'targetId' => 'v1.0.0']];
        yield 'no target' => [['targetKind' => null, 'targetId' => null]];
        yield 'target without id' => [['targetId' => null]];
        yield 'non-numeric target id' => [['targetId' => '12a']];
        yield 'zero target id' => [['targetId' => '0']];
        yield 'no project' => [['projectKind' => null, 'projectId' => null]];
        yield 'project without id' => [['projectId' => null]];
        yield 'empty project id' => [['projectId' => ' ']];
        yield 'project of another kind' => [['projectKind' => 'group']];
        yield 'event of another source' => [['source' => 'basecamp4']];
    }

    /**
     * @param array<string, string|null> $override
     */
    #[DataProvider('unsupportedTargets')]
    public function testAnUnsupportedTargetSendsNothing(array $override): void
    {
        $result = $this->port()->post($this->event(...$override), self::BODY, self::QUOTE);

        self::assertEquals(AnswerReplyResult::targetUnsupported(), $result);
        self::assertSame([], $this->http->requests);
        $this->assertCleanLogs();
    }

    public function testAnUnusableConnectionSendsNothing(): void
    {
        self::assertEquals(AnswerReplyResult::connectionUnusable(), $this->port()->post($this->event(connection: false), self::BODY, self::QUOTE));
        self::assertEquals(AnswerReplyResult::connectionUnusable(), $this->port()->post($this->event(connection: false, discussionKind: null, discussionId: null), self::BODY));
        self::assertEquals(AnswerReplyResult::connectionUnusable(), $this->port()->post($this->event(connectionConfig: ['token' => null]), self::BODY));
        self::assertSame([], $this->http->requests);
        $this->assertCleanLogs();
    }

    /**
     * @return iterable<string, array{list<MockResponse>, list<string>, bool}>
     */
    public static function failures(): iterable
    {
        $json = ['response_headers' => ['Content-Type: application/json']];
        $error = static fn (int $status): MockResponse => new MockResponse('{"message":"'.$status.' error"}', ['http_code' => $status] + $json);

        yield 'reply: server error' => [[$error(500)], ['reply_to_discussion'], true];
        yield 'reply: unauthorized' => [[$error(401)], ['reply_to_discussion'], true];
        yield 'reply: forbidden' => [[$error(403)], ['reply_to_discussion'], true];
        yield 'reply: transport error' => [[new MockResponse('', ['error' => 'connection reset'])], ['reply_to_discussion'], true];
        yield 'reply: redirect' => [[new MockResponse('', ['http_code' => 302, 'response_headers' => ['Location: https://gitlab.example.com/elsewhere']])], ['reply_to_discussion'], true];
        yield 'reply: response of another shape' => [[new MockResponse('["no note"]', ['http_code' => 201] + $json)], ['reply_to_discussion'], true];
        yield 'fallback note: server error' => [[GitlabReplyFixtures::response('discussion-not-found'), $error(500)], ['reply_to_discussion', 'add_note'], true];
        yield 'fallback note: not found' => [[GitlabReplyFixtures::response('discussion-not-repliable'), $error(404)], ['reply_to_discussion', 'add_note'], true];
        yield 'new note: server error' => [[$error(500)], ['add_note'], false];
        yield 'new note: not found' => [[$error(404)], ['add_note'], false];
        yield 'new note: bad request' => [[$error(400)], ['add_note'], false];
    }

    /**
     * @param list<MockResponse> $responses
     * @param list<string>       $operations
     */
    #[DataProvider('failures')]
    public function testAFailedRequestIsAFailure(array $responses, array $operations, bool $discussion): void
    {
        $this->http->queue(...$responses);
        $event = $discussion ? $this->event() : $this->event(discussionKind: null, discussionId: null);

        $result = $this->port()->post($event, self::BODY, self::QUOTE);

        self::assertEquals(AnswerReplyResult::failed(), $result);
        self::assertSame($operations, array_column($this->http->requests, 'operation'), 'the fallback is tried at most once');
        $this->assertCleanLogs();
    }

    public function testAnyOtherThrowableIsAFailure(): void
    {
        $http = new MockHttpClient(static function (): never {
            throw new \LogicException('unexpected '.self::BODY);
        });

        $result = $this->port($http)->post($this->event(), self::BODY, self::QUOTE);

        self::assertEquals(AnswerReplyResult::failed(), $result);
        $this->assertCleanLogs();
    }

    private function port(?HttpClientInterface $http = null): GitlabAnswerReplyPort
    {
        $client = new GitlabReplyClient($this->configSecrets(), $http ?? $this->http->client(), $this->logger);

        return new GitlabAnswerReplyPort($client, $this->logger);
    }

    /**
     * A stored event of a GitLab note on merge request !12 of project 101 in
     * a discussion, as GitlabParser writes its references; every argument
     * overrides one column.
     *
     * @param array<string, mixed> $connectionConfig overrides of the reply connection's config; null removes a key
     */
    private function event(
        string $source = 'gitlab',
        ?string $projectKind = 'project',
        ?string $projectId = '101',
        ?string $targetKind = self::MR,
        ?string $targetId = '12',
        ?string $discussionKind = 'discussion',
        ?string $discussionId = GitlabReplyFixtures::DISCUSSION_ID,
        bool $connection = true,
        array $connectionConfig = [],
    ): WebhookEvent {
        $endpoint = new WebhookEndpoint()->setSourceType($source);
        if ($connection) {
            $config = array_merge([
                'type' => GitlabReplyClient::CONNECTION_TYPE,
                'endpoint_type' => 'rest',
                'base_url' => GitlabReplyFixtures::BASE_URL,
                'token' => ConfigSecrets::PREFIX.$this->encryption->encrypt(['v' => GitlabReplyFixtures::TOKEN]),
            ], $connectionConfig);
            $apiConfiguration = new ApiConfiguration();
            $apiConfiguration->setName('GitLab reply');
            $apiConfiguration->setConfigJson(array_filter($config, static fn (mixed $value): bool => null !== $value));
            $endpoint->setReplyConnection($apiConfiguration);
        }

        $event = new WebhookEvent($endpoint, 'gitlab:note:101:5001:2026-12-01', '{}', '/webhook/sample', 'gitlab.note');
        foreach ([
            'projectKind' => $projectKind,
            'projectId' => $projectId,
            'targetKind' => $targetKind,
            'targetId' => $targetId,
            'noteKind' => 'note',
            'noteId' => '5001',
            'discussionKind' => $discussionKind,
            'discussionId' => $discussionId,
        ] as $property => $value) {
            new \ReflectionProperty(WebhookEvent::class, $property)->setValue($event, $value);
        }

        return $event;
    }

    private function configSecrets(): ConfigSecrets
    {
        $encryption = $this->encryption;

        return new ConfigSecrets(
            new SecretSchemaResolver(new SchemaRegistry(new ArrayAdapter(), new NullLogger()), new ApiExtensionRegistry()),
            static fn (): CredentialEncryption => $encryption,
        );
    }

    /** No log record carries the body, the quote or the token. */
    private function assertCleanLogs(): void
    {
        foreach ($this->logger->records as $record) {
            self::assertStringNotContainsString('Sample answer', $record);
            self::assertStringNotContainsString('what does this change', $record);
            self::assertStringNotContainsString(GitlabReplyFixtures::TOKEN, $record);
        }
    }
}
