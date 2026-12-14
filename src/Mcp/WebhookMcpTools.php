<?php

// file generated with AI assistance: Claude Code - 2026-12-14 11:38:39 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\Mcp;

/**
 * The public names of the bundle's four read-only MCP tools, their result
 * caps and serialization groups.
 *
 * The tools are declared as `ApiPlatform\Metadata\McpTool` in the `mcp`
 * list of the resources {@see \Dmstr\Webhook\Entity\WebhookEndpoint} and
 * {@see \Dmstr\Webhook\Entity\WebhookEvent}, never as HTTP operations: they
 * are served only by an MCP server of the application (symfony/mcp-bundle)
 * and are inert without one. Every tool reads through its own provider
 * ({@see WebhookEndpointToolProvider}, {@see WebhookEventToolProvider}),
 * writes nothing ({@see ReadOnlyToolProcessor}), carries
 * `readOnlyHint: true` and needs `webhook:mcp:read` only.
 *
 * Never in a tool result: the secret of an endpoint (not even the mask),
 * its IP allowlist and allowed actor ids, an embedded connection, the raw
 * payload of an event or any text of the source object (e.g. the note text).
 */
final class WebhookMcpTools
{
    public const string ENDPOINT_LIST = 'webhook_endpoint_list';
    public const string ENDPOINT_GET = 'webhook_endpoint_get';
    public const string EVENT_LIST = 'webhook_event_list';
    public const string EVENT_GET = 'webhook_event_get';

    /** @var list<string> */
    public const array ALL = [
        self::ENDPOINT_LIST,
        self::ENDPOINT_GET,
        self::EVENT_LIST,
        self::EVENT_GET,
    ];

    /** Rows of one page of `webhook_endpoint_list`. */
    public const int ENDPOINT_LIST_CAP = 15;

    /** Rows of one page of `webhook_event_list`. */
    public const int EVENT_LIST_CAP = 15;

    /** The annotations of every tool: read-only, nothing destroyed, repeatable. */
    public const array ANNOTATIONS = ['readOnlyHint' => true, 'destructiveHint' => false, 'idempotentHint' => true, 'openWorldHint' => false];

    /** The only format of tool input and output: plain JSON, whatever the application's MCP format. */
    public const array FORMATS = ['json' => ['application/json']];

    /** Serialization group of the tool arguments (input schema). */
    public const string GROUP_INPUT = 'webhook_mcp:input';

    /** Serialization group of the tool results (output schema). */
    public const string GROUP_OUTPUT = 'webhook_mcp:output';

    /** Only in the result of `webhook_event_get`: the filter attributes of the event. */
    public const string GROUP_EVENT_DETAIL = 'webhook_mcp:event_detail';

    private function __construct()
    {
    }
}
