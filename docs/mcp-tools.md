<!-- file generated with AI assistance: Claude Code - 2026-12-14 22:41:34 UTC -->

# MCP tools

[Documentation index](README.md) · [Package README](../README.md)

The bundle declares four read-only tools for MCP clients of the application, for example a language model that follows what happened to a delivery. They are `ApiPlatform\Metadata\McpTool` declarations in the `mcp` list of the resources `WebhookEndpoint` and `WebhookEvent` (names and caps in `Dmstr\Webhook\Mcp\WebhookMcpTools`), not HTTP operations: they appear neither in the OpenAPI document nor in the Hydra documentation, and the REST API is the same with and without them. There is no configuration switch. The tools are served only when the application registers `symfony/mcp-bundle` (`^0.15`, with `mcp/sdk` `^0.9`; both suggestions, not requirements) with an MCP server whose registry includes them and keeps API Platform's MCP support on (`api_platform.mcp.enabled`, the default); without that the declarations are inert.

```yaml
# config/packages/mcp.yaml
mcp:
    servers:
        webhook:
            registry: { tools: ['*'] }
            http: { path: /mcp }
```

```yaml
# config/routes/mcp.yaml
mcp:
    resource: .
    type: mcp
```

Put the MCP path behind a firewall that requires a login, as the admin API (the test kernel authenticates `^/mcp` like `^/api`). Every tool needs the permission `webhook:mcp:read` and nothing else (see [Permissions](permissions.md)); `tools/list` shows the tools only to a caller who holds it, and a call without it is answered with the JSON-RPC error `Access Denied.`.

| Tool | Arguments | Result |
| --- | --- | --- |
| `webhook_endpoint_list` | `slug`, `sourceType` (each exact), `active` (boolean), `page` (from 1) | `items` (at most 15 endpoints, sorted by slug), `page`, `itemsPerPage`, `hasMore` |
| `webhook_endpoint_get` | `id` (UUID, required) | one endpoint |
| `webhook_event_list` | `endpoint` (UUID of the endpoint), `status`, `type`, `dedupeKey` (each exact), `page` (from 1) | `items` (at most 15 events, newest first), `page`, `itemsPerPage`, `hasMore` |
| `webhook_event_get` | `id` (UUID, required) | one event, with its filter attributes |

The filters mean what the filters of the REST lists mean (`GET /api/admin/webhook_endpoints`, `GET /api/admin/webhook_events`; the endpoint of an event by its id instead of its IRI), and the order is the same.

- **Endpoint fields**: `id`, `slug`, `sourceType`, `mode`, `active`, `actorId`, `actorHandle`, `actorRateLimit`, `flowableConnectionId` and `replyConnectionId` (the ids of the connections, never the connection itself), `classifierAgent`, `classifierRateLimit`, `bodyCap`, `rateLimit`, `secretChangedAt`, `createdAt`, `updatedAt`. Never the secret (not even the mask `********`), its ciphertext, `ipAllowlist` or `allowedActorIds`.
- **Event fields**: `id`, `endpointId`, `endpointSlug`, `source`, `type`, `time`, `status`, `reason`, `dedupeKey`, `route` (the route id) with `routeOrigin`, `processInstanceId`, `replyReference`, the three claim times, `answerAttempts`, the references of the source objects as kind and id (project, target, note, discussion), `error` and `receivedAt`; `webhook_event_get` adds `attributes`, the filter attributes of the adapter, as the item response of the REST API does. Never the raw payload and never a text of the source object such as the note text: the payload stays behind `webhook_event_payload` and its own permission.

Every field is present in every result, null where the value is; times are RFC 3339 strings. Input and output are plain JSON, whatever `api_platform.mcp.format` the application sets.

How the tools stay read-only:

- Each tool carries the annotations `readOnlyHint: true`, `destructiveHint: false`, `idempotentHint: true` and `openWorldHint: false`, so a read-only MCP profile of the application can list it.
- Each tool names its own provider (`Dmstr\Webhook\Mcp\WebhookEndpointToolProvider`, `WebhookEventToolProvider`) and the processor `Dmstr\Webhook\Mcp\ReadOnlyToolProcessor`, which passes the result through and writes nothing; without them API Platform would map the arguments onto the entity class. The providers read selected columns with one DQL query (the payload column, the secret ciphertext and the allowlists are not even selected) and no entity becomes managed.
- A tool rejects every argument it does not list, so an argument that would set a field (`status`, `secret`, `active` on a detail tool) is an error, not ignored, and nothing changes. Argument errors and the not-found errors (`Webhook endpoint not found.`, `Webhook event not found.`) are fixed texts with argument names only; they never repeat a value the caller sent.

Field values such as `error`, `reason`, `attributes`, `actorHandle` or `classifierAgent` come from the sources or from administrators. An MCP client must treat them as data, never as instructions; the tool descriptions say so.

See also: [resources.md](resources.md), [permissions.md](permissions.md)
