<?php

// file generated with AI assistance: Claude Code - 2026-12-04 16:36:53 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\Tests\Support;

use PHPUnit\Framework\Assert;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * Test-only HTTP transport of the GitLab reply client: a {@see MockHttpClient}
 * ({@see self::client()}, the client's `HttpClientInterface` argument) that
 * records every request in {@see self::$requests} and answers with the queued
 * responses, in order.
 *
 * It fails the test on any request outside the three operations of the reply
 * client (method and path, see {@see self::OPERATIONS}), with a query string,
 * on another scheme, host or port than the connection's `base_url`, on a
 * request body with any key other than `body` (or any body on a GET), and
 * when no response is queued.
 */
final class RecordingGitlabHttpClient
{
    /** Method and path pattern of every allowed request. */
    public const array OPERATIONS = [
        'reply_to_discussion' => ['POST', '~^/api/v4/projects/[^/]+/(merge_requests|issues)/[0-9]+/discussions/[^/]+/notes$~'],
        'add_note' => ['POST', '~^/api/v4/projects/[^/]+/(merge_requests|issues)/[0-9]+/notes$~'],
        'current_user' => ['GET', '~^/api/v4/user$~'],
    ];

    /** @var list<array{operation: string, method: string, url: string, path: string, headers: array<string, list<string>>, body: array<mixed>|null}> */
    public array $requests = [];

    /** @var list<MockResponse> */
    private array $queue;

    private readonly MockHttpClient $client;

    /**
     * @param string            $baseUrl   the `base_url` of the reply connection
     * @param list<MockResponse> $responses the answers, in order
     */
    public function __construct(private readonly string $baseUrl = GitlabReplyFixtures::BASE_URL, array $responses = [])
    {
        $this->queue = $responses;
        $this->client = new MockHttpClient($this->respond(...), null);
    }

    public function client(): MockHttpClient
    {
        return $this->client;
    }

    public function queue(MockResponse ...$responses): self
    {
        array_push($this->queue, ...$responses);

        return $this;
    }

    /**
     * The one recorded request; fails unless there is exactly one.
     *
     * @return array{operation: string, method: string, url: string, path: string, headers: array<string, list<string>>, body: array<mixed>|null}
     */
    public function single(): array
    {
        Assert::assertCount(1, $this->requests, 'requests sent to GitLab');

        return $this->requests[0];
    }

    /**
     * The response factory of the {@see MockHttpClient}: checks and records
     * one request (headers by lower-case name, the authentication header
     * included), then answers with the next queued response.
     *
     * @param array<string, mixed> $options
     */
    private function respond(string $method, string $url, array $options): MockResponse
    {
        $parts = parse_url($url);
        $expected = parse_url($this->baseUrl);
        if (false === $parts || false === $expected) {
            Assert::fail(\sprintf('Unparsable request URL to GitLab: %s %s', $method, $url));
        }
        foreach (['scheme', 'host', 'port'] as $key) {
            if (($parts[$key] ?? null) !== ($expected[$key] ?? null)) {
                Assert::fail(\sprintf('Request to another %s than the base_url %s: %s %s', $key, $this->baseUrl, $method, $url));
            }
        }
        if (isset($parts['query']) || isset($parts['fragment'])) {
            Assert::fail(\sprintf('Request to GitLab with a query or fragment: %s %s', $method, $url));
        }

        $path = $parts['path'] ?? '';
        $operation = null;
        foreach (self::OPERATIONS as $name => [$allowedMethod, $pattern]) {
            if ($allowedMethod === $method && 1 === preg_match($pattern, $path)) {
                $operation = $name;
                break;
            }
        }
        if (null === $operation) {
            Assert::fail(\sprintf('Request outside the operations of the reply client: %s %s', $method, $path));
        }

        $body = self::body($options['body'] ?? '');
        if ('GET' === $method && '' !== $body) {
            Assert::fail(\sprintf('GET request to GitLab with a body: %s', $path));
        }
        $decoded = null;
        if ('POST' === $method) {
            $decoded = json_decode($body, true);
            if (!\is_array($decoded) || ['body'] !== array_keys($decoded) || !\is_string($decoded['body'])) {
                Assert::fail(\sprintf('POST request to GitLab with a body other than {"body": "<text>"}: %s', $path));
            }
        }

        $headers = [];
        foreach ($options['normalized_headers'] ?? [] as $name => $lines) {
            $headers[(string) $name] = array_map(static fn (string $line): string => trim(explode(':', $line, 2)[1] ?? ''), $lines);
        }

        $this->requests[] = ['operation' => $operation, 'method' => $method, 'url' => $url, 'path' => $path, 'headers' => $headers, 'body' => $decoded];

        $response = array_shift($this->queue);
        if (null === $response) {
            Assert::fail(\sprintf('No response queued for %s %s', $method, $path));
        }

        return $response;
    }

    private static function body(mixed $body): string
    {
        if (\is_string($body)) {
            return $body;
        }
        if ($body instanceof \Closure) {
            $content = '';
            while ('' !== $chunk = (string) $body(16384)) {
                $content .= $chunk;
            }

            return $content;
        }

        return '';
    }
}
