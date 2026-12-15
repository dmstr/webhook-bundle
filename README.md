<!-- file generated with AI assistance: Claude Code - 2026-11-27 21:41:27 UTC -->

# dmstr/webhook-bundle

[![Packagist](https://img.shields.io/packagist/v/dmstr/webhook-bundle)](https://packagist.org/packages/dmstr/webhook-bundle) [![Tests](https://github.com/dmstr/webhook-bundle/actions/workflows/tests.yml/badge.svg)](https://github.com/dmstr/webhook-bundle/actions/workflows/tests.yml) [![License](https://img.shields.io/packagist/l/dmstr/webhook-bundle)](LICENSE)

Incoming webhooks for Symfony and API Platform. Each source gets an endpoint `/webhook/{slug}` with an encrypted, write-only secret, an optional IP allowlist and its own limits; the intake verifies a delivery through a source adapter (pass-through, Standard Webhooks, GitLab, Basecamp 4 or your own), stores each event once with CloudEvents-aligned fields and answers at once. In the mode `process` the bundle filters and routes the event and starts a process asynchronously in a process engine (Flowable), optionally with an AI classifier for unmatched events and an AI answer worker that replies to the source; in the mode `handler` it hands the event to the application's delivery handlers. Endpoints, routes and events are managed through an audited admin API with console twins and read through read-only MCP tools.

## Installation

Requirements: PHP >= 8.5, Symfony 7.4 with SecurityBundle and Messenger, API Platform 4.4, Doctrine ORM 3 with DBAL 3 (3.8 or later) on PostgreSQL or MySQL 8, [dmstr/api-platform-utils-bundle](https://github.com/dmstr/api-platform-utils-bundle) ^0.11, [dmstr/api-configuration-bundle](https://github.com/dmstr/api-configuration-bundle) ^0.9 (with [dmstr/openapi-json-schema-bundle](https://github.com/dmstr/openapi-json-schema-bundle)) and [dmstr/flowable-bundle](https://github.com/dmstr/flowable-bundle) ^0.21. Optional packages (MonologBundle, the GitLab API client, [dmstr/neuron-ai-bundle](https://github.com/dmstr/neuron-ai-bundle), symfony/mcp-bundle) are listed in [docs/installation.md](docs/installation.md#requirements).

```bash
composer require dmstr/webhook-bundle
```

Symfony Flex registers the bundle. Without Flex, add it and the bundles it needs to `config/bundles.php`; `FlowableBundle` is installed with it but only needed for the mode `process`, and it needs `MonologBundle` for its log channel `flowable`:

```php
Dmstr\OpenApiJsonSchema\OpenApiJsonSchemaBundle::class => ['all' => true],
Dmstr\ApiPlatformUtils\ApiPlatformUtilsBundle::class => ['all' => true],
Dmstr\ApiConfiguration\ApiConfigurationBundle::class => ['all' => true],
Symfony\Bundle\MonologBundle\MonologBundle::class => ['all' => true],
Dmstr\Flowable\FlowableBundle::class => ['all' => true],
Dmstr\Webhook\WebhookBundle::class => ['all' => true],
```

Import the intake route, switch off FrameworkBundle's own webhook integration, give `/webhook/` a stateless public firewall, and run the migrations (those of dmstr/api-configuration-bundle sort first):

```yaml
# config/routes/dmstr_webhook.yaml
dmstr_webhook:
    resource: '@WebhookBundle/config/routes.yaml'

# config/packages/framework.yaml
framework:
    webhook: { enabled: false }
    remote_event: { enabled: false }

# config/packages/security.yaml
security:
    firewalls:
        webhook: { pattern: ^/webhook/, stateless: true }   # before the main firewall
    access_control:
        - { path: ^/webhook/, methods: [POST], roles: PUBLIC_ACCESS }
```

```bash
php bin/console doctrine:migrations:migrate
```

[docs/installation.md](docs/installation.md) has every step in detail, the database platforms and a quick start for a standalone application.

## Configuration

`dmstr_webhook` needs no configuration: by default only the adapter `passthrough` is enabled. Enable further sources and, for the mode `process`, give the Messenger transport `webhook` a durable DSN and consume it with a worker (`messenger:consume webhook`):

```yaml
# config/packages/dmstr_webhook.yaml
dmstr_webhook:
    adapters:
        gitlab: true

# config/packages/messenger.yaml
framework:
    messenger:
        transports:
            webhook: 'doctrine://default?queue_name=webhook'   # never sync://; add a retry_strategy
```

| Environment variable | Purpose |
| --- | --- |
| `CREDENTIALS_ENCRYPTION_KEY` | key of dmstr/api-platform-utils-bundle that encrypts the endpoint secrets (32 bytes, base64); changing it makes every stored secret unreadable |
| `DATABASE_URL` | PostgreSQL, or MySQL 8 with `charset=utf8mb4` and PHP in UTC |

The full tree with defaults (body cap, rate limit, catch-up window, retention, classifier and answer worker settings) is in [docs/configuration.md](docs/configuration.md).

| Permission | Grants |
| --- | --- |
| `webhook:endpoint:manage` | `/api/admin/webhook_endpoints`: list, read, create, update, delete |
| `webhook:route:manage` | `/api/admin/webhook_routes`: list, read, create, update, delete |
| `webhook:event:read` | `/api/admin/webhook_events`: list and read, never the payload |
| `webhook:event:read_payload` | the raw payload of one event |
| `webhook:event:prune` | deleting the events beyond the retention |
| `webhook:mcp:read` | the four read-only MCP tools |

The application needs a security voter that decides these attributes. Without one, every authenticated request gets 403, administrators included. [docs/permissions.md](docs/permissions.md) describes the voter contract and shows a minimal voter.

## Usage

```bash
# An endpoint whose deliveries go to the application's delivery handlers
php bin/console webhook:endpoint:create ci-builds --mode=handler --ask-secret

# A delivery with the endpoint secret as token
curl --request POST "https://app.example.com/webhook/ci-builds" \
    --header "X-Webhook-Token: ${WEBHOOK_SECRET}" \
    --header "Content-Type: application/json" \
    --data '{"build": 42, "status": "passed"}'

# What happened to it
php bin/console webhook:event:list --endpoint=ci-builds
```

A delivery handler implements `Dmstr\Webhook\Intake\DeliveryHandlerInterface` and sets the terminal status with `EventStatusTransition`, see [docs/delivery-handlers.md](docs/delivery-handlers.md).

| Entry point | Purpose |
| --- | --- |
| `POST /webhook/{slug}/{secret?}` | the intake (route `dmstr_webhook_intake`) |
| `/api/admin/webhook_endpoints`, `/api/admin/webhook_routes` | admin CRUD of endpoints and routes |
| `GET /api/admin/webhook_events`, `GET /api/admin/webhook_events/{id}/payload` | events, and the raw payload of one |
| `POST /api/admin/webhook_events/prune` | delete the events beyond the retention |
| `webhook:endpoint:*`, `webhook:route:*`, `webhook:event:*` | console twins of the admin API |
| `webhook:deliver` | run a delivery from a file through the intake |
| `webhook:process:deploy`, `webhook:process:catch-up` | deploy the answer process, catch up lost process starts |
| `DeliveryHandlerInterface`, `ProcessEngineInterface`, `WebhookAdapterInterface` | extension points: handlers, engine port, own adapters |
| `PruneWebhookEvents` message | run the retention from the application's scheduler |

## Features

- Endpoints with an encrypted write-only secret, IP allowlist, body cap and rate limit ([docs/resources.md](docs/resources.md))
- Verifying intake with a fixed check order and uniform rejection answers ([docs/intake.md](docs/intake.md))
- Adapters for pass-through tokens, Standard Webhooks, GitLab and Basecamp 4, and a contract for own adapters ([docs/adapters.md](docs/adapters.md))
- Mode `process`: filters, rate limit per actor and routes to a process definition ([docs/intake.md](docs/intake.md#endpoint-modes))
- Asynchronous, at-most-once process start in Flowable or another engine, with a catch-up ([docs/process-start.md](docs/process-start.md))
- Optional classifier fallback: an AI agent picks one of the endpoint's routes for unmatched events ([docs/classifier.md](docs/classifier.md))
- Optional answer worker: an agent answers the triggering GitLab note, tool calls confined to its project and write tools to their classified arguments ([docs/answer-worker.md](docs/answer-worker.md))
- Mode `handler`: hand-off to the application's delivery handlers after the response ([docs/delivery-handlers.md](docs/delivery-handlers.md))
- GitLab reply client for the application's own process steps ([docs/gitlab-reply-client.md](docs/gitlab-reply-client.md))
- CloudEvents-aligned event trail, the payload only behind its own permission ([docs/resources.md](docs/resources.md#events))
- Retention by REST, CLI or scheduled message, in batches, with dry run ([docs/retention.md](docs/retention.md))
- Four read-only MCP tools over endpoints and events ([docs/mcp-tools.md](docs/mcp-tools.md))
- Audited configuration changes, a log channel of its own and secret redaction in every log record ([docs/logging-and-proxies.md](docs/logging-and-proxies.md))
- Console twins of every admin operation ([docs/console-commands.md](docs/console-commands.md))

## Documentation

Detailed documentation: [docs/README.md](docs/README.md). Changes per release: [CHANGELOG.md](CHANGELOG.md).

## License

MIT, see [LICENSE](LICENSE).
