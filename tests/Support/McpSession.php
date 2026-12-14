<?php

// file generated with AI assistance: Claude Code - 2026-12-14 11:38:39 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\Tests\Support;

use Dmstr\Webhook\Tests\Kernel\TestHeaderAuthenticator;
use Dmstr\Webhook\Tests\Kernel\TestKernel;
use PHPUnit\Framework\Assert;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;

/**
 * One MCP session against the MCP server of the test kernel
 * ({@see TestKernel::ENV_MCP}, {@see TestKernel::MCP_PATH}) as a user with
 * the given roles: `initialize` and `notifications/initialized` on open,
 * then JSON-RPC requests over the Streamable HTTP transport.
 *
 * Every request returns the raw response body next to the decoded JSON-RPC
 * message ({@see self::$lastBody}), so a test can scan the complete answer,
 * `result` or `error` alike, for text that must never appear.
 */
final class McpSession
{
    /** The raw body of the last response, as the server sent it. */
    public string $lastBody = '';

    private int $nextId = 1;

    /**
     * @param list<string> $roles the roles of the user ({@see TestHeaderAuthenticator::HEADER_ROLES})
     */
    private function __construct(
        private readonly KernelBrowser $client,
        private readonly array $roles,
        private string $sessionId = '',
    ) {
    }

    /**
     * @param list<string> $roles
     */
    public static function open(KernelBrowser $client, array $roles): self
    {
        $session = new self($client, $roles);
        $initialize = $session->post([
            'jsonrpc' => '2.0',
            'id' => $session->nextId++,
            'method' => 'initialize',
            'params' => [
                'protocolVersion' => '2025-06-18',
                'capabilities' => new \stdClass(),
                'clientInfo' => ['name' => 'webhook-bundle-tests', 'version' => '1.0'],
            ],
        ]);
        Assert::assertSame(200, $client->getResponse()->getStatusCode(), $session->lastBody);
        Assert::assertArrayHasKey('result', $initialize, $session->lastBody);
        $session->sessionId = (string) $client->getResponse()->headers->get('Mcp-Session-Id', '');
        Assert::assertNotSame('', $session->sessionId, 'initialize returned no Mcp-Session-Id');
        $session->post(['jsonrpc' => '2.0', 'method' => 'notifications/initialized']);

        return $session;
    }

    /**
     * The decoded JSON-RPC response of `tools/list`.
     *
     * @return array<string, mixed>
     */
    public function listTools(): array
    {
        return $this->request('tools/list', []);
    }

    /**
     * The decoded JSON-RPC response of `tools/call` (`result`, with
     * `isError` when the tool failed, or `error`).
     *
     * @param array<string, mixed> $arguments
     *
     * @return array<string, mixed>
     */
    public function callTool(string $name, array $arguments): array
    {
        return $this->request('tools/call', [
            'name' => $name,
            'arguments' => [] === $arguments ? new \stdClass() : $arguments,
        ]);
    }

    /**
     * @param array<string, mixed> $params
     *
     * @return array<string, mixed>
     */
    public function request(string $method, array $params): array
    {
        return $this->post([
            'jsonrpc' => '2.0',
            'id' => $this->nextId++,
            'method' => $method,
            'params' => [] === $params ? new \stdClass() : $params,
        ]);
    }

    /**
     * The structured content of a successful `tools/call` response; fails
     * the test when the call failed.
     *
     * @param array<string, mixed> $response
     *
     * @return array<string, mixed>
     */
    public static function structured(array $response): array
    {
        Assert::assertArrayHasKey('result', $response, json_encode($response, \JSON_THROW_ON_ERROR));
        Assert::assertFalse($response['result']['isError'] ?? false, json_encode($response, \JSON_THROW_ON_ERROR));
        $content = $response['result']['structuredContent'] ?? null;
        Assert::assertIsArray($content, json_encode($response, \JSON_THROW_ON_ERROR));
        // The text content carries the same JSON.
        Assert::assertSame($content, json_decode((string) ($response['result']['content'][0]['text'] ?? ''), true, flags: \JSON_THROW_ON_ERROR));

        return $content;
    }

    /**
     * Whether the response reports a failure, as a JSON-RPC error or as a
     * tool result with `isError`.
     *
     * @param array<string, mixed> $response
     */
    public static function failed(array $response): bool
    {
        return isset($response['error']) || true === ($response['result']['isError'] ?? false);
    }

    /**
     * @param array<string, mixed> $message
     *
     * @return array<string, mixed>
     */
    private function post(array $message): array
    {
        $server = [
            'HTTP_ACCEPT' => 'application/json, text/event-stream',
            'CONTENT_TYPE' => 'application/json',
            'HTTP_'.strtoupper(str_replace('-', '_', TestHeaderAuthenticator::HEADER_ROLES)) => implode(',', $this->roles),
        ];
        if ('' !== $this->sessionId) {
            $server['HTTP_MCP_SESSION_ID'] = $this->sessionId;
        }
        $this->client->request('POST', TestKernel::MCP_PATH, server: $server, content: json_encode($message, \JSON_THROW_ON_ERROR));
        $response = $this->client->getResponse();
        $this->lastBody = (string) $response->getContent();

        if (!isset($message['id'])) {
            return [];
        }

        $body = $this->lastBody;
        // The transport may answer with a server-sent event instead of plain JSON.
        if (str_contains((string) $response->headers->get('Content-Type'), 'text/event-stream')) {
            foreach (explode("\n", $body) as $line) {
                if (str_starts_with($line, 'data:')) {
                    $body = trim(substr($line, 5));
                    break;
                }
            }
        }
        $decoded = json_decode($body, true, flags: \JSON_THROW_ON_ERROR);
        Assert::assertIsArray($decoded);

        return $decoded;
    }
}
