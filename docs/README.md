<!-- file generated with AI assistance: Claude Code - 2026-12-14 22:43:42 UTC -->

# Documentation

[Package README](../README.md)

| File | Content |
|---|---|
| [installation.md](installation.md) | Requirements, bundles, migrations, database platforms, routes, transport, firewall, encryption key, quick start for a standalone application |
| [configuration.md](configuration.md) | The `dmstr_webhook` tree with defaults, container parameters, environment variables, prepended configuration |
| [permissions.md](permissions.md) | Permission attributes, the container tag, writing a voter |
| [architecture.md](architecture.md) | Request flow, asynchronous parts, compile-time decisions, event statuses and life cycle |
| [resources.md](resources.md) | Endpoints, secrets, routes and events: fields, operations, filters, the payload operation |
| [intake.md](intake.md) | The intake request and its checks, endpoint modes, filters and reasons, rate limit per actor |
| [adapters.md](adapters.md) | Shipped adapters (pass-through, Standard Webhooks, GitLab, Basecamp 4) and writing an own adapter |
| [process-start.md](process-start.md) | Asynchronous process start, process variables, reason categories, engine port, answer process, catch-up |
| [classifier.md](classifier.md) | Classifier fallback for events no route rule matches |
| [answer-worker.md](answer-worker.md) | Answer worker: agent run, target context, tool calls, write tools, sanitizing, reply |
| [delivery-handlers.md](delivery-handlers.md) | Hand-off to the application's delivery handlers in the mode `handler` |
| [gitlab-reply-client.md](gitlab-reply-client.md) | GitLab reply client: methods, packages, transport, connection contract, errors |
| [retention.md](retention.md) | Deleting old events: REST, CLI, message, batches, consequences |
| [mcp-tools.md](mcp-tools.md) | The four read-only MCP tools |
| [logging-and-proxies.md](logging-and-proxies.md) | Audit, log channel, secret redaction, reverse proxy, trusted proxies |
| [console-commands.md](console-commands.md) | Every console command with options and examples |
| [upgrading.md](upgrading.md) | Upgrade steps for breaking releases |
| [development.md](development.md) | Running the tests, kernel variants, fixtures, CI |
| [roadmap.md](roadmap.md) | What is not built yet |

Where to start: [installation.md](installation.md), then [permissions.md](permissions.md), because without a voter every admin request is denied.
