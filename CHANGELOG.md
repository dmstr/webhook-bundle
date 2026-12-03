<!-- file generated with AI assistance: Claude Code - 2026-11-27 21:41:27 UTC -->

# Changelog

All notable changes to this bundle. The format follows [Keep a Changelog](https://keepachangelog.com/en/1.1.0/); versions follow [SemVer](https://semver.org/) and come from the Git tags.

## Unreleased

Breaking for 0.1.x. Upgrade note: run the migrations (`php bin/console doctrine:migrations:migrate`). The new migration `Dmstr\Webhook\Migrations\Version20261203182500` adds the column `webhook_endpoint.mode` and sets every existing endpoint to `process`. An endpoint that must keep handing its deliveries to the application's delivery handlers has to be switched to `handler` after the migration, with `php bin/console webhook:endpoint:update <slug-or-uuid> --mode=handler` or with `PATCH /api/admin/webhook_endpoints/{id}` and the body `{"mode": "handler"}` (`application/merge-patch+json`). Until then, an existing endpoint (empty allowlist, no routes) stores its deliveries as `ignored` with a reason (e.g. `actor_not_allowed`), and they reach no delivery handler. Application code that constructs `WebhookIntake`, `DeliveryHandOff` or `IntakeOutcome` itself (instead of through the container) has to follow the changed constructors below.

### Changed

- Breaking: `WebhookEndpoint` has the mandatory field `mode` (`process` or `handler`), readable and writable in the admin API, shown by `webhook:endpoint:show` and `webhook:endpoint:list`, changeable with `webhook:endpoint:update --mode` and audited like the other endpoint fields. There is no default: creating an endpoint without it fails in the admin API (422) and in `webhook:endpoint:create`, which now needs `--mode=process` or `--mode=handler`.
- Breaking: the intake hands new events to the delivery handlers (`DeliveryHandlerInterface`) only for endpoints in the mode `handler`, exactly once and with the payload unchanged; an endpoint in the mode `process` hands nothing over, neither after an HTTP delivery nor through `webhook:deliver`, and `DeliveryHandOff` skips a delivery of such an endpoint even when one is passed in. Duplicates and events of the endpoint's own identity (`actorId`) are not handed over either.
- Breaking: a delivery handler that throws leaves its event `failed` with the reason `handler_exception: <exception class>` (no message text), unless the handler set a terminal status first; nothing is retried. The `error` line on the channel `webhook` names the handler and exception class with `get_debug_type()`.
- Breaking: the intake decides per event after the verification, and the response stays `202` for every verified delivery. In both modes an event of the endpoint's own identity is stored as `ignored` (`own_actor`). In the mode `process` the filters follow in the order system generated (`system_generated`), edit (`edit`), not mentioned (`not_mentioned`), confidential or internal (`confidential`) and actor not on the allowlist (`actor_not_allowed`; an empty allowlist allows nobody, an event without actor is not on it); the first that applies is the reason. A filtered event is inserted directly as `ignored` with its reason (one write). An event that passes is stored as `received`, then counted against the rate limit per actor (`actor_rate_limited` over it) and routed: `routed` with the id of the first matching route in `route`, or `ignored` with `no_route`, which still uses the actor's budget. Duplicates and filtered events use no budget. The decision is one conditional update after the insert, so an event is written at most twice. Each `ignored` or `routed` decision writes one `info` line on the channel `webhook` (slug, event id, type, status, reason, route, delivery id; never the payload).
- Breaking: constructors and signatures of the intake: `WebhookIntake` takes `EventFilter`, `ActorRateLimiter` and `EventRouter` after `EventStore`; `DeliveryHandOff` takes `EventStatusTransition` after the handlers; `IntakeOutcome::accepted(array $deliveries, array $events = [], ?string $mode = null)` lists only the deliveries for the hand-off; `EventStore::insert()` takes an optional status and reason.
- `webhook:deliver` prints one line per event of an accepted delivery (id, type, status with reason or route, or `duplicate`) and says whether the events went to the delivery handlers.

### Added

- The event status `handled`: a delivery handler of the application processed the event (terminal). `WebhookEvent.route` holds the id of the matching route, without a foreign key.
- `Intake\EventStatusTransition`, the public way for application code (a delivery handler, or later a Messenger handler that knows only the event id) to set the terminal status of an event: `handled()`, `ignored()` and `failed()`, each with the event id (`Uuid` or string) and an optional reason. Allowed only from `received`, as one conditional `UPDATE … WHERE id = ? AND status = 'received'`, so it is race-free and never leaves a terminal status; it returns whether it changed the event.
- `EventStore::transition()`, the conditional status update behind it and behind the routing result.
- `Model\EventDisposition` and `IntakeOutcome::$events`, `IntakeOutcome::$mode` and `IntakeOutcome::handsOff()`: what the intake did with each event of a delivery.
- The table `webhook_route` with the audited entity `WebhookRoute` (endpoint, name unique per endpoint, event type, attribute filters, process definition key, variables, agent, priority, active), created by the migration `Dmstr\Webhook\Migrations\Version20261203182500`. Its admin API and console commands follow in this release.

## [0.1.2] - 2026-12-01

No action is needed on upgrade.

### Fixed

- Host application resources: the bundle prepended its entity directory to `api_platform.mapping.paths`. API Platform adds the application's default resource directories (`src/Entity`, `src/ApiResource`, `config/api_platform`) only while that list is empty, so an application that relied on these defaults lost all of its own API Platform resources, and their routes answered 404. The bundle no longer touches `api_platform.mapping.paths`; API Platform discovers the bundle's resources through the registered bundle (`src/Entity`), as before. An application that added its own `api_platform.mapping.paths` as a workaround can keep or drop it.

## [0.1.1] - 2026-12-01

MySQL 8 is supported next to PostgreSQL. Upgrade note: run the migrations (`php bin/console doctrine:migrations:migrate`). On MySQL the new migration `Dmstr\Webhook\Migrations\Version20261201180000` changes the table `webhook_event` (`ALTER TABLE`); on PostgreSQL and other platforms it changes nothing and is only recorded as executed.

### Added

- MySQL 8 as a supported database, tested in CI next to PostgreSQL 16: the GitHub Action runs the unit and integration suites (group `database` included) as a matrix against `postgres:16` and `mysql:8.0` (server character set `utf8mb4`, collation `utf8mb4_unicode_ci`).
- The migration `Dmstr\Webhook\Migrations\Version20261201180000` (MySQL and MariaDB only): the binary collation for `webhook_event.dedupe_key` and a LONGTEXT `webhook_event.payload`.
- The Doctrine listener `Doctrine\DedupeKeyCollationListener` (`postGenerateSchema`), which adds the same collation to the schema the ORM generates on MySQL and MariaDB only, so `doctrine:schema:validate` and `doctrine:migrations:diff` report no difference for the bundle's tables on either platform.
- README section "Database platforms" and instructions to run the suite against either database.

### Fixed

- Case-sensitive dedupe key on MySQL: with the usual collation `utf8mb4_unicode_ci`, the unique index on (`endpoint_id`, `dedupe_key`) treated keys that differ only in letter case, accents or trailing spaces as one, so a second, different delivery was answered 202 and dropped as a duplicate. The column now has the binary collation `utf8mb4_0900_bin` on MySQL 8 (`utf8mb4_bin` on MariaDB and older MySQL, where trailing spaces still do not count) and compares exactly, as on PostgreSQL.
- Payload column size on MySQL: `webhook_event.payload` holds the full body cap of 1 MiB. The 0.1.0 migration already creates it as LONGTEXT (a TEXT column without length); the new migration corrects a table that was created with a shorter TEXT type in another way, and the integration tests store and read back a 1 MiB body on both databases.

### Changed

- The test infrastructure is database-neutral: the test kernel takes PostgreSQL or MySQL from `DATABASE_URL`, `tests/Kernel/TestDatabase.php` resets the database, empties tables and cleans up endpoints through DBAL's schema manager and query builder (PostgreSQL keeps `DROP SCHEMA public CASCADE`), ids are bound with the `uuid` type instead of being cast to text, and the schema assertions read the schema manager instead of `information_schema`. PHP runs the tests in UTC.
- `ext-pdo_mysql` is a development requirement next to `ext-pdo_pgsql`.

## [0.1.0] - 2026-11-30

Initial public release.

### Added

- The entity `WebhookEndpoint` (slug, source type, encrypted write-only secret with the audited rotation time `secretChangedAt`, active flag, own actor id and handle, allowlist of triggering actors and their rate limit, sender IP allowlist, Flowable and reply connection, classifier agent, body cap, rate limit) with its audited admin API under `/api/admin/webhook_endpoints`.
- The entity `WebhookEvent` with CloudEvents-aligned fields (`id`, `source`, `type`, `time`), status, reason, dedupe key (unique per endpoint), route, process instance id, reply reference, error and raw payload, and its read-only admin list under `/api/admin/webhook_events` without the payload.
- The bundle configuration `dmstr_webhook` (`adapters`, `body_cap`, `rate_limit`), the attribute `AsWebhookAdapter` and the removal of disabled adapters from the container (`RemoveDisabledAdaptersPass`).
- The permissions `webhook:endpoint:manage`, `webhook:route:manage` and `webhook:event:read`, announced at the container tag `za7_core.permission`.
- The intake `POST /webhook/{slug}/{secret?}` (route `dmstr_webhook_intake`, `config/routes.yaml`, `Intake\WebhookIntake`) with its fixed order of checks: known and active endpoint with an enabled adapter (404), sender IP allowlist behind trusted proxies (403), body cap (413), sliding-window rate limit per endpoint (429 with `Retry-After`) and verification by the adapter (401); one event row per endpoint and dedupe key, duplicates (also concurrent ones) answered with the same 202, and exactly one `warning` line per rejected delivery on the log channel `webhook`, without secret or payload.
- The adapter contract `Adapter\WebhookAdapterInterface` (a `RequestParserInterface` of `symfony/webhook` with a `VerificationStrategy`), the base class `Adapter\AbstractWebhookParser`, `Adapter\WebhookRemoteEvent` with an event time, the registry `Adapter\WebhookAdapterRegistry`, and the adapters `passthrough` (header token, enabled by default), `passthrough_path` (secret path segment) and `standard_webhooks` (Standard Webhooks signatures with a replay window of 300 s).
- The hand-off seam `Intake\DeliveryHandlerInterface` (autoconfigured tag `dmstr_webhook.delivery_handler`, no implementation shipped) with `Intake\AcceptedDelivery`: newly stored events are handed off after the response (`kernel.terminate`), a failing handler is logged on the channel `webhook` and does not stop the others.
- The Monolog processor `Log\WebhookSecretRedactionProcessor`, which masks the secret path segment, `route_parameters.secret`, the values of the secret headers and the messages of exceptions in every log record of every channel.
- Console twins of the admin API with the same validation and secret semantics: `webhook:endpoint:list`, `webhook:endpoint:show`, `webhook:endpoint:create`, `webhook:endpoint:update` (secret through `--secret` or the hidden prompt of `--ask-secret`, never printed; a rotation reports `secretChangedAt`), `webhook:endpoint:delete` (with confirmation or `--force`), `webhook:event:list` and `webhook:event:show` (both without the payload).
- The console twin of the intake, `webhook:deliver <slug> <file>` (`--header`, `--secret`, `--ip`), with the same checks, log line, storage and hand-off as the HTTP route.
- The log channel `webhook` (registered when MonologBundle is installed).
- The migration `Dmstr\Webhook\Migrations\Version20261127220000` (Schema API, portable), which sorts after the migrations of dmstr/api-configuration-bundle by class name.
- The full README: installation and wiring (routes, firewall, permissions, encryption key), configuration reference, endpoint fields, secret handling, the intake and its order of checks, the hand-off, the adapters, events, audit and logging, log redaction for the application and Caddy, trusted proxies, console commands, writing an own adapter, and the tests.
- PHPUnit suites `unit` and `integration` (test kernel with neutral test roles, a stand-in permission voter, a frozen clock and kernel variants without clock, lock factory and MonologBundle; PostgreSQL for the group `database`) and a GitHub Action.

### Changed

- `Adapter\StandardWebhooksParser` takes an optional PSR-20 clock (`?Psr\Clock\ClockInterface`) for the server time of its replay window and falls back to the system time without one; the bundle wires the host's service `clock` when it exists (optional reference, so the container builds without `symfony/clock`). `psr/clock` is a new requirement.
- `symfony/cache` moved from `require` to `suggest`: the rate limiter uses the pool `cache.rate_limiter` of FrameworkBundle, which installs `symfony/cache` itself.

[0.1.1]: https://github.com/dmstr/webhook-bundle/releases/tag/0.1.1
[0.1.0]: https://github.com/dmstr/webhook-bundle/releases/tag/0.1.0

<!-- - revised 2026-11-27 (console twins, full README) -->
<!-- - revised 2026-11-30 (complete first release entry: intake, adapters, hand-off, redaction, delivery twin, clock, symfony/cache, tests) -->
<!-- - revised 2026-11-30 (release heading 0.1.0) -->
<!-- - revised 2026-12-01 (0.1.1: MySQL 8 support) -->
<!-- - revised 2026-12-01 (release heading 0.1.1) -->
<!-- - revised 2026-12-03 (unreleased: endpoint mode, status handled, webhook_route) -->
<!-- - revised 2026-12-03 (intake modes: hand-off only in mode handler, filter reasons, routing result, status transition service) -->
