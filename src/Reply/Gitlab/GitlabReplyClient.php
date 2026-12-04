<?php

// file generated with AI assistance: Claude Code - 2026-12-04 16:36:53 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\Reply\Gitlab;

use Dmstr\ApiConfiguration\Entity\ApiConfiguration;
use Dmstr\ApiConfiguration\Security\ConfigSecrets;
use Dmstr\Webhook\Entity\WebhookEndpoint;
use Dmstr\Webhook\Reply\Gitlab\Exception\DiscussionNotFoundException;
use Dmstr\Webhook\Reply\Gitlab\Exception\DiscussionNotRepliableException;
use Dmstr\Webhook\Reply\Gitlab\Exception\GitlabRequestFailedException;
use Dmstr\Webhook\Reply\Gitlab\Exception\ReplyConnectionException;
use Gitlab\Api\Issues;
use Gitlab\Api\MergeRequests;
use Gitlab\Client;
use Gitlab\Exception\ExceptionInterface as GitlabException;
use Gitlab\HttpClient\Builder;
use Http\Client\Common\Plugin\RedirectPlugin;
use Psr\Http\Client\ClientExceptionInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpClient\Psr18Client;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Posts answers to GitLab with the reply connection of a webhook endpoint,
 * and nothing else: a reply in an existing discussion, a new note on a merge
 * request or an issue, and the token's own user.
 *
 * The connection is an {@see ApiConfiguration} of the type `gitlab` with the
 * config keys `base_url` (the GitLab root URL, e.g.
 * `https://gitlab.example.com`) and `token` (stored encrypted, decrypted
 * through {@see ConfigSecrets::decrypt()} only for the request). A missing or
 * unusable connection fails with {@see ReplyConnectionException} before any
 * request is sent.
 *
 * Built on m4tthumphrey/php-gitlab-api over the given Symfony HTTP client;
 * the library's client stays internal. Redirects are never followed: neither
 * by the HTTP client (`max_redirects: 0`) nor by the library (its redirect
 * plugin is removed); a redirect fails with
 * {@see GitlabRequestFailedException}. The token never appears in exception
 * messages or log records, and no exception of the library or the HTTP client
 * is chained. The client checks no permission; that is the caller's concern.
 */
final class GitlabReplyClient
{
    /** The `type` of the reply connection. */
    public const string CONNECTION_TYPE = 'gitlab';
    /** The config key of the GitLab root URL. */
    public const string BASE_URL_KEY = 'base_url';
    /** The config key of the (encrypted) access token. */
    public const string TOKEN_KEY = 'token';

    private const string MASK = '********';
    private const int MAX_MESSAGE_LENGTH = 300;

    private readonly HttpClientInterface $httpClient;

    /**
     * @param HttpClientInterface $httpClient the HTTP transport; tests pass a `MockHttpClient`
     */
    public function __construct(
        private readonly ConfigSecrets $configSecrets,
        HttpClientInterface $httpClient,
        private readonly ?LoggerInterface $webhookLogger = null,
    ) {
        $this->httpClient = $httpClient->withOptions(['max_redirects' => 0]);
    }

    /**
     * Replies in an existing discussion of a merge request or an issue
     * (`POST /projects/:id/<noteable>/:iid/discussions/:discussion_id/notes`);
     * a single note without a thread (`individual_note`) is turned into a
     * thread by GitLab.
     *
     * @param int|string $projectId the numeric id or the full path of the project
     *
     * @throws ReplyConnectionException       the reply connection is missing or unusable (no request sent)
     * @throws DiscussionNotFoundException     GitLab answered 404
     * @throws DiscussionNotRepliableException GitLab answered 400
     * @throws GitlabRequestFailedException    any other failure
     */
    public function replyToDiscussion(WebhookEndpoint $endpoint, GitlabNoteable $noteable, int|string $projectId, int $iid, string $discussionId, string $body): GitlabNote
    {
        return $this->postNote($endpoint, $noteable, $projectId, $iid, $discussionId, $body);
    }

    /**
     * Adds a new note to a merge request or an issue
     * (`POST /projects/:id/<noteable>/:iid/notes`).
     *
     * @param int|string $projectId the numeric id or the full path of the project
     *
     * @throws ReplyConnectionException    the reply connection is missing or unusable (no request sent)
     * @throws GitlabRequestFailedException any failure of the request
     */
    public function addNote(WebhookEndpoint $endpoint, GitlabNoteable $noteable, int|string $projectId, int $iid, string $body): GitlabNote
    {
        return $this->postNote($endpoint, $noteable, $projectId, $iid, null, $body);
    }

    /**
     * The user of the reply connection's token (`GET /user`).
     *
     * @throws ReplyConnectionException    the reply connection is missing or unusable (no request sent)
     * @throws GitlabRequestFailedException any failure of the request
     */
    public function currentUser(WebhookEndpoint $endpoint): GitlabUser
    {
        $user = $this->send($endpoint, 'current_user', [], static fn (Client $client): mixed => $client->users()->me());

        $id = $user['id'] ?? null;
        $username = $user['username'] ?? null;
        if (!\is_int($id) || !\is_string($username)) {
            throw self::unexpectedResponse('current_user');
        }

        return new GitlabUser($id, $username, \is_string($user['name'] ?? null) ? $user['name'] : $username, true === ($user['bot'] ?? false));
    }

    /**
     * The one path of a reply ($discussionId set) and a new note (null), for
     * merge requests and issues alike.
     */
    private function postNote(WebhookEndpoint $endpoint, GitlabNoteable $noteable, int|string $projectId, int $iid, ?string $discussionId, string $body): GitlabNote
    {
        $operation = null === $discussionId ? 'add_note' : 'reply_to_discussion';
        $context = ['noteable' => $noteable->value, 'project' => $projectId, 'iid' => $iid];
        $note = $this->send($endpoint, $operation, $context, static function (Client $client) use ($noteable, $projectId, $iid, $discussionId, $body): mixed {
            $api = self::api($client, $noteable);

            return null === $discussionId
                ? $api->addNote($projectId, $iid, $body)
                : $api->addDiscussionNote($projectId, $iid, $discussionId, $body);
        });

        $id = $note['id'] ?? null;
        $author = $note['author'] ?? null;
        if (!\is_int($id) || !\is_array($author) || !\is_int($author['id'] ?? null) || !\is_string($author['username'] ?? null)) {
            throw self::unexpectedResponse($operation);
        }

        return new GitlabNote(
            $id,
            \is_string($note['type'] ?? null) ? $note['type'] : null,
            $author['id'],
            $author['username'],
            \is_string($note['noteable_type'] ?? null) ? $note['noteable_type'] : '',
            \is_int($note['noteable_iid'] ?? null) ? $note['noteable_iid'] : null,
            \is_string($note['created_at'] ?? null) ? $note['created_at'] : null,
        );
    }

    private static function api(Client $client, GitlabNoteable $noteable): MergeRequests|Issues
    {
        return match ($noteable) {
            GitlabNoteable::MergeRequest => $client->mergeRequests(),
            GitlabNoteable::Issue => $client->issues(),
        };
    }

    /**
     * Resolves the connection (before any request), sends one request through
     * a fresh library client and turns every failure into an own exception.
     *
     * @param array<string, int|string>    $context log context of the operation
     * @param \Closure(Client): mixed      $request
     *
     * @return array<mixed> the decoded JSON object of a 2xx response
     */
    private function send(WebhookEndpoint $endpoint, string $operation, array $context, \Closure $request): array
    {
        [$baseUrl, $token] = $this->connection($endpoint);
        $client = $this->client($baseUrl, $token);
        $context = ['operation' => $operation, 'endpoint' => $endpoint->getId()->toRfc4122()] + $context;

        try {
            $result = $request($client);
        } catch (GitlabException $e) {
            $status = $client->getLastResponse()?->getStatusCode() ?? (\is_int($e->getCode()) && $e->getCode() >= 100 ? $e->getCode() : null);
            throw $this->failed($operation, $status, self::redact($e->getMessage(), $token), $context);
        } catch (ClientExceptionInterface) {
            throw $this->failed($operation, null, 'no response (transport error)', $context);
        }

        $status = $client->getLastResponse()?->getStatusCode();
        if (null === $status || $status < 200 || $status >= 300) {
            throw $this->failed($operation, $status, null !== $status && $status >= 300 && $status < 400 ? 'redirect not followed' : 'unexpected status', $context);
        }
        if (!\is_array($result)) {
            throw $this->failed($operation, $status, 'the response is not a JSON object', $context);
        }

        $this->webhookLogger?->info('GitLab reply client: {operation} answered with HTTP {status}.', $context + ['status' => $status]);

        return $result;
    }

    /**
     * The GitLab root URL and the plain token of the endpoint's reply
     * connection.
     *
     * @return array{string, string}
     */
    private function connection(WebhookEndpoint $endpoint): array
    {
        $connection = $endpoint->getReplyConnection() ?? throw ReplyConnectionException::missing($endpoint->getId());
        $config = $connection->getConfigJson();

        $type = ConfigSecrets::typeOf($config);
        if (self::CONNECTION_TYPE !== $type) {
            throw ReplyConnectionException::wrongType($connection->getId(), $type, self::CONNECTION_TYPE);
        }

        $baseUrl = $config[self::BASE_URL_KEY] ?? null;
        if (!\is_string($baseUrl) || '' === trim($baseUrl)) {
            throw ReplyConnectionException::missingBaseUrl($connection->getId());
        }
        $baseUrl = self::rootUrl($baseUrl) ?? throw ReplyConnectionException::invalidBaseUrl($connection->getId());

        if (!\is_string($config[self::TOKEN_KEY] ?? null) || '' === $config[self::TOKEN_KEY]) {
            throw ReplyConnectionException::missingToken($connection->getId());
        }
        $token = $this->configSecrets->decrypt([self::TOKEN_KEY => $config[self::TOKEN_KEY]])[self::TOKEN_KEY] ?? null;
        if (!\is_string($token) || '' === trim($token)) {
            throw ReplyConnectionException::missingToken($connection->getId());
        }

        return [$baseUrl, $token];
    }

    /**
     * `scheme://host[:port]` of an absolute http(s) URL without path (a
     * trailing slash is fine), query, fragment or credentials; null otherwise.
     * The library puts `/api/v4/…` on the host only, so a path prefix would
     * be dropped silently.
     */
    private static function rootUrl(string $url): ?string
    {
        $parts = parse_url(trim($url));
        if (false === $parts || !isset($parts['scheme'], $parts['host']) || !\in_array(strtolower($parts['scheme']), ['http', 'https'], true)) {
            return null;
        }
        if (isset($parts['user']) || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment']) || !\in_array($parts['path'] ?? '', ['', '/'], true)) {
            return null;
        }

        return strtolower($parts['scheme']).'://'.$parts['host'].(isset($parts['port']) ? ':'.$parts['port'] : '');
    }

    private function client(string $baseUrl, #[\SensitiveParameter] string $token): Client
    {
        // The Psr18Client is also the PSR-17 request, stream and URI factory,
        // so the library needs no discovery.
        $psr18 = new Psr18Client($this->httpClient);
        $builder = new Builder($psr18, $psr18, $psr18, $psr18);
        $client = new Client($builder);
        // The library follows redirects through this plugin; a redirect must
        // not take the request (or its body) to another host.
        $builder->removePlugin(RedirectPlugin::class);
        $client->setUrl($baseUrl);
        $client->authenticate($token, Client::AUTH_HTTP_TOKEN);

        return $client;
    }

    /**
     * @param array<string, int|string> $context
     */
    private function failed(string $operation, ?int $status, string $reason, array $context): GitlabRequestFailedException
    {
        $this->webhookLogger?->warning('GitLab reply client: {operation} failed with HTTP {status}.', $context + ['status' => $status ?? 'none']);

        $message = null === $status
            ? \sprintf('GitLab request "%s" failed: %s.', $operation, $reason)
            : \sprintf('GitLab request "%s" failed with HTTP %d: %s.', $operation, $status, $reason);

        return match (true) {
            'reply_to_discussion' === $operation && 404 === $status => new DiscussionNotFoundException($message, $status),
            'reply_to_discussion' === $operation && 400 === $status => new DiscussionNotRepliableException($message, $status),
            default => new GitlabRequestFailedException($message, $status),
        };
    }

    private static function unexpectedResponse(string $operation): GitlabRequestFailedException
    {
        return new GitlabRequestFailedException(\sprintf('GitLab request "%s" returned a response of an unexpected shape.', $operation));
    }

    /** GitLab's error message without the token, shortened. */
    private static function redact(string $message, #[\SensitiveParameter] string $token): string
    {
        $message = str_replace($token, self::MASK, rtrim(trim($message), '.'));

        return \strlen($message) > self::MAX_MESSAGE_LENGTH ? substr($message, 0, self::MAX_MESSAGE_LENGTH).'...' : $message;
    }
}
