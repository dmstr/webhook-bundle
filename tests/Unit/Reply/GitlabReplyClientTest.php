<?php

// file generated with AI assistance: Claude Code - 2026-12-04 16:36:53 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\Tests\Unit\Reply;

use Dmstr\ApiConfiguration\Entity\ApiConfiguration;
use Dmstr\ApiConfiguration\Security\ConfigSecrets;
use Dmstr\ApiConfiguration\Security\SecretSchemaResolver;
use Dmstr\ApiConfiguration\Service\ApiExtensionRegistry;
use Dmstr\ApiPlatformUtils\Service\CredentialEncryption;
use Dmstr\OpenApiJsonSchema\Service\SchemaRegistry;
use Dmstr\Webhook\Entity\WebhookEndpoint;
use Dmstr\Webhook\Reply\Gitlab\Exception\DiscussionNotFoundException;
use Dmstr\Webhook\Reply\Gitlab\Exception\DiscussionNotRepliableException;
use Dmstr\Webhook\Reply\Gitlab\Exception\GitlabReplyException;
use Dmstr\Webhook\Reply\Gitlab\Exception\GitlabRequestFailedException;
use Dmstr\Webhook\Reply\Gitlab\Exception\ReplyConnectionException;
use Dmstr\Webhook\Reply\Gitlab\GitlabNote;
use Dmstr\Webhook\Reply\Gitlab\GitlabNoteable;
use Dmstr\Webhook\Reply\Gitlab\GitlabReplyClient;
use Dmstr\Webhook\Tests\Support\GitlabReplyFixtures;
use Dmstr\Webhook\Tests\Support\RecordingGitlabHttpClient;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use Psr\Log\NullLogger;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * The GitLab reply client against a recording HTTP fake and the documented
 * GitLab 15.11 responses: the three operations for merge requests and
 * issues, the errors of a missing or unusable reply connection (no request
 * sent), GitLab's 404 and 400 on a reply, no redirect followed, the token in
 * no exception message and no log record, and no library type in the public
 * API.
 */
final class GitlabReplyClientTest extends TestCase
{
    private const string TEXT = 'Sample answer of the agent.';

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

    /**
     * @return iterable<string, array{GitlabNoteable, int|string, int, string|null, string, string, string|null}>
     */
    public static function noteCases(): iterable
    {
        $mr = GitlabReplyFixtures::MERGE_REQUEST_IID;
        $issue = GitlabReplyFixtures::ISSUE_IID;
        $project = GitlabReplyFixtures::PROJECT_ID;
        $thread = GitlabReplyFixtures::DISCUSSION_ID;

        yield 'new note on a merge request' => [GitlabNoteable::MergeRequest, $project, $mr, null, 'note-merge-request', "/api/v4/projects/101/merge_requests/$mr/notes", null];
        yield 'new note on an issue' => [GitlabNoteable::Issue, $project, $issue, null, 'note-issue', "/api/v4/projects/101/issues/$issue/notes", null];
        yield 'reply in a thread of a merge request' => [GitlabNoteable::MergeRequest, $project, $mr, $thread, 'discussion-reply-merge-request', "/api/v4/projects/101/merge_requests/$mr/discussions/$thread/notes", 'DiscussionNote'];
        yield 'reply in a thread of an issue' => [GitlabNoteable::Issue, $project, $issue, $thread, 'discussion-reply-issue', "/api/v4/projects/101/issues/$issue/discussions/$thread/notes", 'DiscussionNote'];
        yield 'new note, project by path' => [GitlabNoteable::MergeRequest, GitlabReplyFixtures::PROJECT_PATH, $mr, null, 'note-merge-request', "/api/v4/projects/example-group%2Fsample-project/merge_requests/$mr/notes", null];
    }

    #[DataProvider('noteCases')]
    public function testPostsANoteOrAReply(GitlabNoteable $noteable, int|string $project, int $iid, ?string $discussionId, string $fixture, string $path, ?string $type): void
    {
        $this->http->queue(GitlabReplyFixtures::response($fixture));
        $endpoint = $this->endpoint();

        $note = null === $discussionId
            ? $this->client()->addNote($endpoint, $noteable, $project, $iid, self::TEXT)
            : $this->client()->replyToDiscussion($endpoint, $noteable, $project, $iid, $discussionId, self::TEXT);

        $request = $this->http->single();
        self::assertSame('POST', $request['method']);
        self::assertSame($path, $request['path']);
        self::assertSame(GitlabReplyFixtures::BASE_URL.$path, $request['url']);
        self::assertSame(['body' => self::TEXT], $request['body']);
        self::assertSame([GitlabReplyFixtures::TOKEN], $request['headers']['private-token'] ?? null);

        $payload = GitlabReplyFixtures::payload($fixture);
        self::assertEquals(new GitlabNote(
            $payload['id'],
            $type,
            GitlabReplyFixtures::BOT_ID,
            GitlabReplyFixtures::BOT_HANDLE,
            GitlabNoteable::MergeRequest === $noteable ? 'MergeRequest' : 'Issue',
            $iid,
            $payload['created_at'],
        ), $note);
        $this->assertNoTokenInLogs();
    }

    public function testRepliesToASingleNoteWithoutAThread(): void
    {
        $this->http->queue(GitlabReplyFixtures::response('discussion-reply-individual-note'));
        $discussion = GitlabReplyFixtures::INDIVIDUAL_NOTE_DISCUSSION_ID;

        $note = $this->client()->replyToDiscussion($this->endpoint(), GitlabNoteable::MergeRequest, GitlabReplyFixtures::PROJECT_ID, GitlabReplyFixtures::MERGE_REQUEST_IID, $discussion, self::TEXT);

        $request = $this->http->single();
        self::assertSame('reply_to_discussion', $request['operation']);
        self::assertSame('/api/v4/projects/101/merge_requests/12/discussions/'.$discussion.'/notes', $request['path']);
        self::assertSame(['body' => self::TEXT], $request['body']);
        self::assertSame('DiscussionNote', $note->type);
        self::assertSame(GitlabReplyFixtures::payload('discussion-reply-individual-note')['id'], $note->id);
    }

    public function testReadsTheOwnIdentity(): void
    {
        $this->http->queue(GitlabReplyFixtures::response('current-user'));

        $user = $this->client()->currentUser($this->endpoint());

        $request = $this->http->single();
        self::assertSame('GET', $request['method']);
        self::assertSame(GitlabReplyFixtures::BASE_URL.'/api/v4/user', $request['url']);
        self::assertNull($request['body']);
        self::assertSame([GitlabReplyFixtures::TOKEN], $request['headers']['private-token'] ?? null);
        self::assertSame(GitlabReplyFixtures::BOT_ID, $user->id);
        self::assertSame(GitlabReplyFixtures::BOT_HANDLE, $user->username);
        self::assertSame('Agent Example', $user->name);
        self::assertTrue($user->bot);
    }

    public function testATrailingSlashOfTheBaseUrlIsAccepted(): void
    {
        $this->http->queue(GitlabReplyFixtures::response('current-user'));

        $this->client()->currentUser($this->endpoint(['base_url' => GitlabReplyFixtures::BASE_URL.'/']));

        self::assertSame(GitlabReplyFixtures::BASE_URL.'/api/v4/user', $this->http->single()['url']);
    }

    /**
     * @return iterable<string, array{GitlabNoteable, string, class-string<GitlabRequestFailedException>, int}>
     */
    public static function replyFailures(): iterable
    {
        yield 'unknown discussion of a merge request' => [GitlabNoteable::MergeRequest, 'discussion-not-found', DiscussionNotFoundException::class, 404];
        yield 'unknown discussion of an issue' => [GitlabNoteable::Issue, 'discussion-not-found', DiscussionNotFoundException::class, 404];
        yield 'discussion of a merge request that cannot be replied to' => [GitlabNoteable::MergeRequest, 'discussion-not-repliable', DiscussionNotRepliableException::class, 400];
        yield 'discussion of an issue that cannot be replied to' => [GitlabNoteable::Issue, 'discussion-not-repliable', DiscussionNotRepliableException::class, 400];
    }

    /**
     * @param class-string<GitlabRequestFailedException> $expected
     */
    #[DataProvider('replyFailures')]
    public function testAFailedReplyThrowsItsOwnException(GitlabNoteable $noteable, string $fixture, string $expected, int $status): void
    {
        $this->http->queue(GitlabReplyFixtures::response($fixture));

        $e = $this->catch(fn () => $this->client()->replyToDiscussion($this->endpoint(), $noteable, GitlabReplyFixtures::PROJECT_ID, 7, GitlabReplyFixtures::DISCUSSION_ID, self::TEXT));

        self::assertInstanceOf($expected, $e);
        self::assertSame($status, $e->statusCode);
        self::assertStringContainsString((string) GitlabReplyFixtures::payload($fixture)['message'], $e->getMessage());
        $this->assertNoToken($e);
        $this->assertNoTokenInLogs();
        self::assertCount(1, $this->http->requests);
    }

    public function testA404OnANewNoteIsNoUnknownDiscussion(): void
    {
        $this->http->queue(new MockResponse('{"message":"404 Merge Request Not Found"}', ['http_code' => 404, 'response_headers' => ['Content-Type: application/json']]));

        $e = $this->catch(fn () => $this->client()->addNote($this->endpoint(), GitlabNoteable::MergeRequest, GitlabReplyFixtures::PROJECT_ID, 99, self::TEXT));

        self::assertInstanceOf(GitlabRequestFailedException::class, $e);
        self::assertNotInstanceOf(DiscussionNotFoundException::class, $e);
        self::assertSame(404, $e->statusCode);
    }

    /**
     * @return iterable<string, array{array<string, mixed>|null, string}>
     */
    public static function unusableConnections(): iterable
    {
        yield 'no reply connection' => [null, 'has no reply connection'];
        yield 'connection of another type' => [['type' => 'github'], 'has the type "github", expected "gitlab"'];
        yield 'connection without a type' => [['type' => null], 'has the type "", expected "gitlab"'];
        yield 'no base_url' => [['base_url' => null], 'has no "base_url"'];
        yield 'empty base_url' => [['base_url' => ' '], 'has no "base_url"'];
        yield 'base_url with a path' => [['base_url' => 'https://gitlab.example.com/gitlab'], 'must be an absolute http or https URL'];
        yield 'base_url without a scheme' => [['base_url' => 'gitlab.example.com'], 'must be an absolute http or https URL'];
        yield 'base_url with credentials' => [['base_url' => 'https://user:pass@gitlab.example.com'], 'must be an absolute http or https URL'];
        yield 'no token' => [['token' => null], 'has no "token" or an empty one'];
        yield 'empty token' => [['token' => ''], 'has no "token" or an empty one'];
        yield 'encrypted empty token' => [['token' => 'encrypted-empty'], 'has no "token" or an empty one'];
    }

    /**
     * @param array<string, mixed>|null $override config overrides (null removes a key); null: no reply connection
     */
    #[DataProvider('unusableConnections')]
    public function testAnUnusableConnectionFailsBeforeAnyRequest(?array $override, string $message): void
    {
        if (null !== $override && 'encrypted-empty' === ($override['token'] ?? null)) {
            $override['token'] = $this->encrypted('');
        }
        $endpoint = null === $override ? new WebhookEndpoint() : $this->endpoint($override);

        foreach ([
            fn () => $this->client()->addNote($endpoint, GitlabNoteable::Issue, 1, 1, self::TEXT),
            fn () => $this->client()->replyToDiscussion($endpoint, GitlabNoteable::MergeRequest, 1, 1, GitlabReplyFixtures::DISCUSSION_ID, self::TEXT),
            fn () => $this->client()->currentUser($endpoint),
        ] as $call) {
            $e = $this->catch($call);
            self::assertInstanceOf(ReplyConnectionException::class, $e);
            self::assertStringContainsString($message, $e->getMessage());
            $this->assertNoToken($e);
        }
        self::assertSame([], $this->http->requests);
    }

    public function testNoRedirectIsFollowedToAnotherHost(): void
    {
        $this->http->queue(new MockResponse('', ['http_code' => 302, 'response_headers' => ['Location: https://gitlab.other-host.test/api/v4/projects/101/merge_requests/12/notes']]));

        $e = $this->catch(fn () => $this->client()->addNote($this->endpoint(), GitlabNoteable::MergeRequest, GitlabReplyFixtures::PROJECT_ID, GitlabReplyFixtures::MERGE_REQUEST_IID, self::TEXT));

        self::assertInstanceOf(GitlabRequestFailedException::class, $e);
        self::assertSame(302, $e->statusCode);
        self::assertStringContainsString('redirect not followed', $e->getMessage());
        self::assertCount(1, $this->http->requests);
        $this->assertNoToken($e);
    }

    /**
     * @return iterable<string, array{MockResponse}>
     */
    public static function leakingFailures(): iterable
    {
        $json = ['response_headers' => ['Content-Type: application/json']];
        yield 'error message echoing the token' => [new MockResponse('{"message":"401 Unauthorized: '.GitlabReplyFixtures::TOKEN.'"}', ['http_code' => 401] + $json)];
        yield 'server error echoing the token' => [new MockResponse('{"error":"'.GitlabReplyFixtures::TOKEN.'"}', ['http_code' => 500] + $json)];
        yield 'transport error naming the token' => [new MockResponse('', ['error' => 'connection reset, token '.GitlabReplyFixtures::TOKEN])];
        yield 'invalid JSON echoing the token' => [new MockResponse('{'.GitlabReplyFixtures::TOKEN, ['http_code' => 201] + $json)];
        yield 'JSON that is no note' => [new MockResponse('["'.GitlabReplyFixtures::TOKEN.'"]', ['http_code' => 201] + $json)];
    }

    #[DataProvider('leakingFailures')]
    public function testTheTokenAppearsInNoExceptionMessageAndNoLogRecord(MockResponse $response): void
    {
        $this->http->queue($response);

        $e = $this->catch(fn () => $this->client()->addNote($this->endpoint(), GitlabNoteable::Issue, GitlabReplyFixtures::PROJECT_ID, GitlabReplyFixtures::ISSUE_IID, self::TEXT));

        self::assertInstanceOf(GitlabRequestFailedException::class, $e);
        $this->assertNoToken($e);
        $this->assertNoTokenInLogs();
        self::assertNotSame([], $this->logger->records);
    }

    public function testThePublicApiExposesNoGitlabLibraryType(): void
    {
        $classes = [GitlabReplyClient::class, GitlabNote::class, GitlabNoteable::class, \Dmstr\Webhook\Reply\Gitlab\GitlabUser::class, ReplyConnectionException::class, GitlabRequestFailedException::class, DiscussionNotFoundException::class, DiscussionNotRepliableException::class, GitlabReplyException::class];
        foreach ($classes as $class) {
            $reflection = new \ReflectionClass($class);
            foreach ($reflection->getMethods(\ReflectionMethod::IS_PUBLIC) as $method) {
                $types = [(string) $method->getReturnType()];
                foreach ($method->getParameters() as $parameter) {
                    $types[] = (string) $parameter->getType();
                }
                foreach ($types as $type) {
                    self::assertStringNotContainsString('Gitlab\\', str_replace('Dmstr\\Webhook\\Reply\\Gitlab\\', '', $type), $class.'::'.$method->getName());
                }
            }
            foreach ($reflection->getProperties(\ReflectionProperty::IS_PUBLIC) as $property) {
                self::assertStringNotContainsString('Gitlab\\', str_replace('Dmstr\\Webhook\\Reply\\Gitlab\\', '', (string) $property->getType()), $class.'::$'.$property->getName());
            }
        }

        $client = new \ReflectionClass(GitlabReplyClient::class);
        self::assertSame([], $client->getProperties(\ReflectionProperty::IS_PUBLIC));
        self::assertSame(['__construct', 'replyToDiscussion', 'addNote', 'currentUser'], array_map(static fn (\ReflectionMethod $m): string => $m->getName(), $client->getMethods(\ReflectionMethod::IS_PUBLIC)));
    }

    private function client(): GitlabReplyClient
    {
        return new GitlabReplyClient($this->configSecrets(), $this->http->client(), $this->logger);
    }

    private function configSecrets(): ConfigSecrets
    {
        $encryption = $this->encryption;

        return new ConfigSecrets(
            new SecretSchemaResolver(new SchemaRegistry(new ArrayAdapter(), new NullLogger()), new ApiExtensionRegistry()),
            static fn (): CredentialEncryption => $encryption,
        );
    }

    /** A token as ConfigSecrets stores it. */
    private function encrypted(string $token): string
    {
        return ConfigSecrets::PREFIX.$this->encryption->encrypt(['v' => $token]);
    }

    /**
     * An endpoint with a GitLab reply connection; an override with the value
     * null removes the key.
     *
     * @param array<string, mixed> $override
     */
    private function endpoint(array $override = []): WebhookEndpoint
    {
        $config = array_merge([
            'type' => GitlabReplyClient::CONNECTION_TYPE,
            'endpoint_type' => 'rest',
            'base_url' => GitlabReplyFixtures::BASE_URL,
            'token' => $this->encrypted(GitlabReplyFixtures::TOKEN),
        ], $override);
        $connection = new ApiConfiguration();
        $connection->setName('GitLab reply');
        $connection->setConfigJson(array_filter($config, static fn (mixed $value): bool => null !== $value));

        return new WebhookEndpoint()->setReplyConnection($connection);
    }

    private function catch(\Closure $call): GitlabReplyException
    {
        try {
            $call();
        } catch (GitlabReplyException $e) {
            return $e;
        }

        self::fail('No GitlabReplyException thrown.');
    }

    private function assertNoToken(\Throwable $e): void
    {
        for ($current = $e; null !== $current; $current = $current->getPrevious()) {
            self::assertStringNotContainsString(GitlabReplyFixtures::TOKEN, $current->getMessage(), $current::class);
            self::assertStringNotContainsString(GitlabReplyFixtures::TOKEN, (string) $current, $current::class.' as string');
        }
    }

    private function assertNoTokenInLogs(): void
    {
        foreach ($this->logger->records as $record) {
            self::assertStringNotContainsString(GitlabReplyFixtures::TOKEN, $record);
        }
    }
}
