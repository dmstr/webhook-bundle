<!-- file generated with AI assistance: Claude Code - 2026-12-14 22:41:34 UTC -->

# Installation

[Documentation index](README.md) · [Package README](../README.md)

## Requirements

- PHP 8.5, Symfony 7.4, API Platform 4.4, Doctrine ORM 3 with DBAL 3 (3.8 or later)
- PostgreSQL (tested with 16) or MySQL 8 (tested with 8.0, `utf8mb4`); the migrations use the portable Schema API, see [Database platforms](#database-platforms)
- `symfony/webhook` and `symfony/remote-event` 7.4 (only their parser and event contracts; the webhook controller and the consumers of their FrameworkBundle integration are not used, see [FrameworkBundle integration](#frameworkbundle-integration))
- `symfony/rate-limiter` (sliding windows per endpoint and per endpoint and actor) with the cache pool `cache.rate_limiter` of FrameworkBundle (`symfony/cache`, which FrameworkBundle installs); `symfony/lock` (recommended) keeps concurrent deliveries of one endpoint from overshooting the limits
- `psr/clock`; with `symfony/clock` (optional) FrameworkBundle registers the service `clock`, which the Standard Webhooks adapter then uses for its replay window (system time without it)
- `symfony/console` for the console commands
- `symfony/messenger` 7.4 for the asynchronous [process start](process-start.md), with a durable transport `webhook` and a worker of the application (e.g. a Doctrine transport through `symfony/doctrine-messenger`, suggested)
- `dmstr/flowable-bundle` `^0.21.0` for the Flowable implementation of the process engine port; installed with the bundle, but it only takes effect when `Dmstr\Flowable\FlowableBundle` is registered in the kernel (see [Messenger transport and FlowableBundle](#messenger-transport-and-flowablebundle)). It also brings `symfony/http-client` and `symfony/security-bundle`
- `monolog/monolog` 3 with `symfony/monolog-bundle` (recommended) for the log channel `webhook` and the secret redaction processor
- `dmstr/api-platform-utils-bundle` `^0.11.0` for the encryption of the secret (`Dmstr\ApiPlatformUtils\Service\CredentialEncryption`, key `CREDENTIALS_ENCRYPTION_KEY`); its per-caller discovery filter, on by default, needs `api_platform.serializer.hydra_prefix: true` in the application (see its changelog for 0.10.0)
- `dmstr/api-configuration-bundle` `^0.9.0` for the connections an endpoint references (`flowableConnection`, `replyConnection`); it brings `dmstr/openapi-json-schema-bundle` 0.7
- `gedmo/doctrine-extensions` (endpoints and routes are `Loggable`); changes are audited when the application registers a loggable listener, for example through `dmstr/doctrine-audit-log-bundle`
- `symfony/security-bundle` (installed with `dmstr/flowable-bundle`) for the firewall of the intake and the `is_granted()` checks of the admin API
- a permission voter that decides the permission strings of the bundle (see [Permissions](permissions.md))
- optional, for the [GitLab reply client](gitlab-reply-client.md) and the GitLab reply port of the [answer worker](answer-worker.md): `m4tthumphrey/php-gitlab-api` (`^12.1.1`) and a PSR-17 implementation such as `nyholm/psr7`, both suggestions, not requirements, and `symfony/http-client` (installed with `dmstr/flowable-bundle`)
- optional, for the default agents of the [answer worker](answer-worker.md) and the [classifier fallback](classifier.md) only: `dmstr/neuron-ai-bundle` 0.8 or later (the first release whose tool argument guard takes allowed argument names besides additional project arguments and an input rewriter, which confine the [write tools](answer-worker.md#write-tools) of the answer agent to their classified arguments; a `conflict` refuses 0.7 and older at install time), a suggestion, not a requirement, registered in the kernel; an application may provide its own agents instead
- optional, for the [MCP tools](mcp-tools.md) only: `symfony/mcp-bundle` `^0.15` with `mcp/sdk` `^0.9`, suggestions, not requirements, with an MCP server of the application; without them the tool declarations are inert (they use `ApiPlatform\Metadata\McpTool` of `api-platform/core`, a requirement anyway)
- optional, for the answer worker as a long-running process: `ext-pcntl`, so that `flowable:external-worker:run` of `dmstr/flowable-bundle` reacts to SIGTERM (see [Running the worker](answer-worker.md#running-the-worker))

The process engine is reached only through the bundle's engine port `Dmstr\Webhook\Process\ProcessEngineInterface` (see [Engine port](process-start.md#engine-port)); the shipped implementation needs FlowableBundle registered, and an application may supply another implementation. A Flowable engine is addressed through a connection record (`flowableConnection` of an endpoint), and a route names its process by a definition key.

## Composer

The bundle is published on [Packagist](https://packagist.org/packages/dmstr/webhook-bundle). Install it with Composer:

```bash
composer require dmstr/webhook-bundle
```

## Bundle and migrations

Symfony Flex registers the bundle; without Flex, add it yourself:

```php
// config/bundles.php
return [
    // ...
    Dmstr\Webhook\WebhookBundle::class => ['all' => true],
];
```

The bundle prepends its Doctrine mapping and its migrations path (namespace `Dmstr\Webhook\Migrations`). API Platform discovers the bundle's resources through the registered bundle (its `src/Entity` directory); the bundle does not touch `api_platform.mapping.paths`, so the application's own paths, or API Platform's default directories when the application sets none, stay as they are. Run the migrations:

```bash
php bin/console doctrine:migrations:migrate
```

The migrations create foreign keys to `dmstr_api_configuration`, so the migrations of `dmstr/api-configuration-bundle` must run first. The bundle ships no version comparator: Doctrine Migrations sorts by the fully qualified class name, and `Dmstr\ApiConfiguration\Migrations\…` sorts before `Dmstr\Webhook\Migrations\…`. An application with its own comparator has to keep that order.

## Database platforms

The bundle supports PostgreSQL and MySQL 8; the CI runs the full suite against `postgres:16` and `mysql:8.0` (server character set `utf8mb4`, collation `utf8mb4_unicode_ci`). On MySQL, connect with `charset=utf8mb4` in `DATABASE_URL` and run PHP in UTC (`date.timezone`), because MySQL stores the bundle's datetime columns as `DATETIME` without an offset.

Two columns of `webhook_event` differ between the platforms, so both hold the same data:

| Column | PostgreSQL | MySQL |
| --- | --- | --- |
| `payload` | `TEXT` | `LONGTEXT`, enough for the body cap of 1 MiB |
| `dedupe_key` | `VARCHAR(255)`, compared exactly | `VARCHAR(255)` with the binary collation `utf8mb4_0900_bin`, so the unique index compares exactly as on PostgreSQL (letter case, accents and trailing spaces count) |

The migration `Dmstr\Webhook\Migrations\Version20261201180000` sets the collation on MySQL (on MariaDB and MySQL before 8.0, which lack `utf8mb4_0900_bin`, it is `utf8mb4_bin`, which ignores trailing spaces) and changes nothing on other platforms; it is recorded as executed everywhere. The listener `Dmstr\Webhook\Doctrine\DedupeKeyCollationListener` adds the same collation to the schema the ORM generates, so `doctrine:schema:validate` and `doctrine:migrations:diff` report no difference for the bundle's tables.

The migration `Dmstr\Webhook\Migrations\Version20261203182500` adds the column `webhook_endpoint.mode` (every existing endpoint gets `process`, see [0.1.x to 0.2.0](upgrading.md#01x-to-020)) and creates the table `webhook_route`.

The migration `Dmstr\Webhook\Migrations\Version20261205225504` adds nine nullable columns to `webhook_event` without writing a row: `start_claimed_at` (the claim of a start attempt, see [Process start](process-start.md)) and the references of the event context, kind and id per role (`project_kind`, `project_id`, `target_kind`, `target_id`, `note_kind`, `note_id`, `discussion_kind`, `discussion_id`). Existing events keep empty references; mind the events that are `routed` already, see [0.3.x to 0.4.0](upgrading.md#03x-to-040).

The migration `Dmstr\Webhook\Migrations\Version20261207120000` adds `answer_claimed_at` (nullable) and `answer_attempts` (not null, default 0) to `webhook_event` for the [answer worker](answer-worker.md).

The migration `Dmstr\Webhook\Migrations\Version20261208093500` adds three nullable columns to `webhook_event`, `route_origin` (`rule` or `classifier`), `attributes` (JSON, the stored filter attributes) and `classify_claimed_at` (the claim of a classification attempt), and `classifier_rate_limit` (not null, default 20) to `webhook_endpoint`, for the [classifier fallback](classifier.md). It writes no row: existing endpoints get 20 through the default, and existing events keep null in the new columns (no route origin is backfilled).

## Intake route

Import the routes of the bundle, which define the intake `POST /webhook/{slug}/{secret}` (route name `dmstr_webhook_intake`, `secret` optional):

```yaml
# config/routes/dmstr_webhook.yaml
dmstr_webhook:
    resource: '@WebhookBundle/config/routes.yaml'
```

## FrameworkBundle integration

With `symfony/webhook` and `symfony/remote-event` installed, FrameworkBundle enables `framework.webhook` and `framework.remote_event` by default (the component's webhook controller and the messenger handlers of its consumers). The bundle uses neither: it has its own intake controller and no synchronous consumer. Disable both:

```yaml
# config/packages/framework.yaml
framework:
    webhook:
        enabled: false
    remote_event:
        enabled: false
```

The admin resources come with the API Platform routes of the application (`/api/admin/webhook_endpoints`, `/api/admin/webhook_routes` and `/api/admin/webhook_events` when API Platform is mounted at `/api`).

## Messenger transport and FlowableBundle

The [process start](process-start.md) of routed events and the [classifier fallback](classifier.md) run on the Messenger transport `webhook` (`WebhookBundle::TRANSPORT`), never in the webhook request. The bundle prepends `framework.messenger` with the routing of its messages `Dmstr\Webhook\Process\Start\StartProcess` and `Dmstr\Webhook\Classifier\ClassifyEvent` to `webhook`, and defines the transport itself only when the application does not, with the DSN `in-memory://` (`WebhookBundle::DEFAULT_TRANSPORT_DSN`). That default keeps the messages in the memory of the process that dispatched them, so the container builds without a transport package, but nothing is started by a worker: every routed event then waits for the [catch-up](process-start.md#catch-up). The application therefore has three things to do:

1. Define the transport `webhook` with a durable DSN and a retry strategy. Never use `sync://`: the start would then run inside the webhook request. A Doctrine transport needs `symfony/doctrine-messenger` (suggested, not required):

   ```yaml
   # config/packages/messenger.yaml
   framework:
       messenger:
           transports:
               webhook:
                   dsn: 'doctrine://default?queue_name=webhook'
                   retry_strategy:
                       max_retries: 5
                       delay: 60000
                       multiplier: 2
   ```

   The application's configuration wins over the prepended one: it may also route `StartProcess` and `ClassifyEvent` to another transport, and its routing of other messages keeps the bundle's routing of both. An application that routes one of the bundle's messages itself routes the other as well.
2. Consume the transport with a worker, e.g. `php bin/console messenger:consume webhook` next to the application's other transports. The classification shares the transport, its retry strategy and its workers with the process start: a slow model provider delays the process starts consumed by the same worker.
3. Register FlowableBundle, which is installed with the bundle but not registered by it:

   ```php
   // config/bundles.php
   return [
       // ...
       Dmstr\Flowable\FlowableBundle::class => ['all' => true],
   ];
   ```

   FlowableBundle binds the log channel `flowable` and therefore needs MonologBundle; see the documentation of [dmstr/flowable-bundle](https://github.com/dmstr/flowable-bundle) for its other requirements, its own API resources and its permissions. Only when it is registered (the parameter `kernel.bundles` names it) is the engine port the Flowable implementation; without it every start fails with `engine_port_missing` and every event that reaches the start ends `failed`.

## Firewall and access control

The intake authenticates the sender with the endpoint's secret, not with a user token. Give `/webhook/` its own stateless firewall without an authenticator, before the main firewall, and a public access rule bound to `POST` before any catch-all rule:

```yaml
# config/packages/security.yaml
security:
    firewalls:
        webhook:
            pattern: ^/webhook/
            stateless: true
        # ... the API firewall and main follow

    access_control:
        # Public for POST only; other methods get the router's 405 before the firewall runs.
        - { path: ^/webhook/, methods: [POST], roles: PUBLIC_ACCESS }
        # ... the catch-all of the API follows
        - { path: ^/api, roles: IS_AUTHENTICATED_FULLY }
```

## Encryption key

The secret is encrypted at rest with `CREDENTIALS_ENCRYPTION_KEY`, the key of `dmstr/api-platform-utils-bundle` (32 bytes, base64). Generate it once per deployment and keep it: changing it makes every stored secret unreadable, and every endpoint then needs a new secret.

## Quick start for a standalone application

The bundle needs no platform package around it: any Symfony 7.4 application with API Platform on MySQL 8 or PostgreSQL can run it. These are the minimal steps for endpoints in the mode `handler`; the mode `process` adds the [Messenger transport and FlowableBundle](#messenger-transport-and-flowablebundle). The test kernel `./tests/Kernel/TestKernel.php` is a complete host of this kind.

1. **Install** the bundle (`composer require dmstr/webhook-bundle`) and the PDO driver of the database (`pdo_mysql` or `pdo_pgsql`).
2. **Register the bundles** in `config/bundles.php` (Flex adds those with a recipe): `FrameworkBundle`, `SecurityBundle`, `DoctrineBundle`, `DoctrineMigrationsBundle`, `ApiPlatform\Symfony\Bundle\ApiPlatformBundle`, `Dmstr\OpenApiJsonSchema\OpenApiJsonSchemaBundle`, `Dmstr\ApiPlatformUtils\ApiPlatformUtilsBundle`, `Dmstr\ApiConfiguration\ApiConfigurationBundle` and `Dmstr\Webhook\WebhookBundle`; `MonologBundle` is recommended (log channel `webhook`, secret redaction).
3. **Connect the database.** MySQL 8 with `charset=utf8mb4` and PHP in UTC (see [Database platforms](#database-platforms)), or PostgreSQL:

   ```bash
   DATABASE_URL='mysql://app:app@127.0.0.1:3306/app?serverVersion=8.0.40&charset=utf8mb4'
   DATABASE_URL='postgresql://app:app@127.0.0.1:5432/app?serverVersion=16&charset=utf8'
   ```

4. **Configure the minimum**: the [intake route](#intake-route), FrameworkBundle's webhook integration off ([FrameworkBundle integration](#frameworkbundle-integration)), the [firewall and access control](#firewall-and-access-control), the [encryption key](#encryption-key) (`dmstr_api_platform_utils.credential_encryption.key`, e.g. `'%env(base64:CREDENTIALS_ENCRYPTION_KEY)%'`) and the Doctrine mapping of the connection entity, which `dmstr/api-configuration-bundle` does not add itself and the bundle's endpoints reference:

   ```yaml
   # config/packages/doctrine.yaml
   doctrine:
       orm:
           mappings:
               DmstrApiConfiguration:
                   type: attribute
                   is_bundle: false
                   dir: '%kernel.project_dir%/vendor/dmstr/api-configuration-bundle/src/Entity'
                   prefix: 'Dmstr\ApiConfiguration\Entity'
   ```

   `dmstr_webhook` itself needs no configuration: the defaults of the [Configuration reference](configuration.md) enable the adapter `passthrough`.
5. **Run the migrations** (`php bin/console doctrine:migrations:migrate`); those of `dmstr/api-configuration-bundle` sort first, see [Bundle and migrations](#bundle-and-migrations). Both platforms take the same migrations.
6. **Decide the permissions.** The bundle checks only its six permission strings with `is_granted()`, and nothing grants them by default, so every admin operation answers 403 until a voter decides them. [permissions.md](permissions.md) describes the voter contract and shows a minimal voter. The connections of `dmstr/api-configuration-bundle` (`flowableConnection`, `replyConnection`) have permissions of their own (`apiconfig:*`, see [dmstr/api-configuration-bundle](https://github.com/dmstr/api-configuration-bundle)).
7. **Create an endpoint** (`webhook:endpoint:create <slug> --mode=handler --ask-secret`, see [Endpoint commands](console-commands.md#endpoint-commands)), add a [delivery handler](delivery-handlers.md), and schedule the [retention](retention.md).

See also: [configuration.md](configuration.md), [permissions.md](permissions.md), [intake.md](intake.md), [upgrading.md](upgrading.md)
