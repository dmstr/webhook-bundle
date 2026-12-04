<!-- file generated with AI assistance: Claude Code - 2026-11-27 21:41:27 UTC -->

# Changelog

All notable changes to this bundle. The format follows [Keep a Changelog](https://keepachangelog.com/en/1.1.0/); versions follow [SemVer](https://semver.org/) and come from the Git tags.

## [0.3.0] - 2026-12-04

No action is needed on upgrade: the new client loads only when its library is installed and the adapter `gitlab` is enabled, and there is no migration.

### Added

- `Reply\Gitlab\GitlabReplyClient`, which posts answers to GitLab with the reply connection of an endpoint and does nothing else: `replyToDiscussion()` (a reply in an existing discussion of a merge request or an issue), `addNote()` (a new note on a merge request or an issue) and `currentUser()` (the user of the token), returning the value objects `GitlabNote` and `GitlabUser`; `GitlabNoteable` selects merge request or issue. The reply connection is an `ApiConfiguration` of the type `gitlab` with the config keys `base_url` (absolute http(s) root URL without a path) and `token` (encrypted, decrypted with `ConfigSecrets::decrypt()`), a contract with the application's GitLab connection schema; the bundle registers no connection type. Failures are exceptions under `Reply\Gitlab\Exception\` (`GitlabReplyException`: `ReplyConnectionException` before any request, `DiscussionNotFoundException` for 404 and `DiscussionNotRepliableException` for 400 on a reply, `GitlabRequestFailedException` otherwise). Redirects are never followed, the token appears in no exception message or log line, and the client checks no permission: the bot's GitLab role and token scope are the boundary. Built on `m4tthumphrey/php-gitlab-api` over `symfony/http-client`; the library client is not exposed.
- Conditional loading of components on suggested libraries: the client is registered (private, autowired, log channel `webhook`) only when `Gitlab\Client` exists and the adapter `gitlab` is enabled; otherwise nothing of it is in the container. The decision lives in `WebhookBundle::loadsOptionalComponent()`, the library check in `DependencyInjection\OptionalLibraries` (the bundle's new optional constructor argument; marker classes passed to it count as not installed).
- The service id `dmstr_webhook.reply_http_client` (`WebhookBundle::REPLY_HTTP_CLIENT`), the HTTP transport of the reply clients: an alias of FrameworkBundle's `http_client` unless the application defines it itself, e.g. as a `MockHttpClient` in its tests. Without a transport the client is removed and the container still builds (`DependencyInjection\Compiler\RemoveReplyClientsWithoutTransportPass`).
- Suggestions `m4tthumphrey/php-gitlab-api` (`^12.1.1`) and `symfony/http-client`; the library and `nyholm/psr7` are development requirements. `config.allow-plugins` denies `php-http/discovery`, so the library's discovery plugin never runs in this repository.
- Kernel variants of the container test: without the GitLab library, with the adapter `gitlab` disabled, with the host's own reply transport, and without `http_client`; tests of the client against a recording HTTP fake with fixtures in the shape of GitLab 15.11 responses.
- README section on the GitLab reply client.

## [0.2.1] - 2026-12-03

No action is needed on upgrade: the new adapter is disabled by default, and there is no migration.

### Added

- The adapter `basecamp4` (`Adapter\Basecamp4Parser`, disabled by default, enable with `dmstr_webhook.adapters.basecamp4: true`) for project webhooks of Basecamp 4, built against the Basecamp API documentation (`sections/webhooks.md` of `basecamp/bc3-api`), not against captured deliveries. Verification by the secret as path segment (`VerificationStrategy::PathSecret`, hook URL `https://<app>/webhook/<slug>/<secret>`), because Basecamp signs nothing and sends no secret header; use a token secret, and mask the segment in the access logs of every proxy in front of the application. Every verified delivery is one event of the type `basecamp4.<kind>` (`basecamp4.unknown` without a valid `kind`), including kinds outside the documented list such as `kanban_card_moved`; the payload is stored unchanged. Event context: the actor `creator.id` (never a name), the project `recording.bucket.id`, the target of the reference kind `recording` (`recording.id`); the fact edit is Yes for kinds ending in `_title_updated` or `_content_updated`, No for kinds ending in `_created` and unknown otherwise; the facts system generated, confidential and mentions the endpoint are always unknown. Filter attributes `kind` (string), `project_id` (integer) and `recording_type` (string). Event time: the top-level `created_at`. Dedupe key `basecamp4:event:<id>` from the top-level event `id`, or `basecamp4:event:sha256:<body hash>` without an `id` or a valid `kind`; it assumes that a retried delivery keeps its `id`, which the documentation does not say. In the mode `process` there is no mention gate: every event of an allowed creator that is not an edit and matches a route is routed, so routes should name an `eventType` or a `kind` filter, or the endpoint should use the mode `handler`.
- Fixtures of Basecamp 4 deliveries in the documented shape with invented values (`tests/Fixtures/basecamp4/`, origin `documented (…)` or derived from such a fixture, none captured), a fixture-driven intake matrix for both modes without and with database (`Basecamp4MatrixUnitTest`, `Basecamp4MatrixDatabaseTest`), and a test that the raw log records of a Basecamp 4 delivery, written without the redaction processor, carry neither the path secret nor payload text (`Basecamp4LogTest`).
- README section on the Basecamp 4 adapter.

### Changed

- `AbstractWebhookParser::verifyPathSecret()` is available to adapters: the check of the strategy `PathSecret` (the secret path segment must equal the endpoint secret, compared in constant time, else `RejectWebhookException` with 401). `PassthroughPathParser` uses it; its behaviour is unchanged.
- Test support: the fixture loader and the building block of a source's matrix rows are source-neutral (`tests/Support/FixtureSet.php`, `FixtureMatrix.php`), the sequence runner is shared by the sources (`FixtureSequenceTests`, `IntakeHarnessSequences`), and the fixture origin may also be `documented (…)` next to `captured` and `derived from …`. The anonymisation guard (`FixtureAnonymisationTest`) has one definition per source; the raw captures of Basecamp 4 are compared when `WEBHOOK_RAW_CAPTURES_DIR_BASECAMP4` is set, those of GitLab still with `WEBHOOK_RAW_CAPTURES_DIR`.

## [0.2.0] - 2026-12-03

Breaking for 0.1.x: endpoints have a mandatory mode, and only endpoints in the mode `handler` hand their events to delivery handlers.

Upgrade note:

- Run the migrations (`php bin/console doctrine:migrations:migrate`). The new migration `Dmstr\Webhook\Migrations\Version20261203182500` adds the column `webhook_endpoint.mode`, sets every existing endpoint to `process` and creates the table `webhook_route`.
- An existing endpoint is in the mode `process` after the migration, with an empty allowlist and no routes: its deliveries are still answered `202`, but every event is stored as `ignored` with a reason (e.g. `actor_not_allowed`) and none reaches a delivery handler. An endpoint that must keep handing its deliveries to the application's delivery handlers has to be switched to `handler`, with `php bin/console webhook:endpoint:update <slug-or-uuid> --mode=handler` or with `PATCH /api/admin/webhook_endpoints/{id}` and the body `{"mode": "handler"}` (`application/merge-patch+json`).
- Scripts, fixtures and tests that create endpoints have to pass the mode (`"mode"` in the API, `--mode` in `webhook:endpoint:create`).
- Adapters that implement `WebhookAdapterInterface` directly have to add `filterAttributes()`; adapters extending `AbstractWebhookParser` inherit an empty declaration.
- Application code that constructs `WebhookIntake`, `EndpointRateLimiter`, `DeliveryHandOff` or `IntakeOutcome` itself (instead of through the container) has to follow the changed constructors below.

### Changed

- Breaking: `WebhookEndpoint` has the mandatory field `mode`, `process` or `handler`, readable and writable in the admin API, shown by `webhook:endpoint:show` and `webhook:endpoint:list`, changeable with `webhook:endpoint:update --mode` and audited like the other endpoint fields. There is no default: creating an endpoint without it, or with `null`, fails with 422 in the admin API and in `webhook:endpoint:create`, which needs `--mode=process` or `--mode=handler`.
- Breaking: the intake decides per event after the verification; the response stays `202` for every verified delivery. In both modes an event of the endpoint's own identity (`actorId`) is stored as `ignored` with `own_actor`. In the mode `process` the filters follow in the order system generated (`system_generated`), edit (`edit`), not mentioned (`not_mentioned`), confidential or internal (`confidential`) and actor not on the allowlist (`actor_not_allowed`; an empty allowlist allows nobody, an event without actor is not on it); the first that applies is the reason, and an unknown fact triggers no filter. A filtered event is inserted directly as `ignored` with its reason (one write). An event that passes is stored as `received`, counted against the rate limit per actor (`actor_rate_limited` over it) and routed: `routed` with the id of the first matching route in `route`, or `ignored` with `no_route`, which still uses the actor's budget. Duplicates and filtered events use no budget. The decision is one conditional update after the insert, so an event is written at most twice. Each `ignored` or `routed` decision writes one `info` line on the channel `webhook` (slug, event id, type, status, reason, route, delivery id; never the payload).
- Breaking: the intake hands new events to the delivery handlers (`DeliveryHandlerInterface`) only for endpoints in the mode `handler`, exactly once and with the payload unchanged; an endpoint in the mode `process` hands nothing over, neither after an HTTP delivery nor through `webhook:deliver`, and `DeliveryHandOff` skips a delivery of such an endpoint even when one is passed in. Duplicates and events of the endpoint's own identity are not handed over either.
- Breaking: a delivery handler that throws leaves its event `failed` with the reason `handler_exception: <exception class>` (no message text), unless the handler set a terminal status first; nothing is retried. The `error` line on the channel `webhook` names the handler and exception class with `get_debug_type()`.
- Breaking: `WebhookAdapterInterface` has the new method `filterAttributes(): FilterAttributes`; `AbstractWebhookParser` returns `FilterAttributes::none()`.
- Breaking: constructors and signatures of the intake: `WebhookIntake` takes `EventFilter`, `ActorRateLimiter` and `EventRouter` after `EventStore`; `EndpointRateLimiter` takes a `SlidingWindowLimiter` instead of the rate limiter storage and the lock factory; `DeliveryHandOff` takes `EventStatusTransition` after the handlers; `IntakeOutcome::accepted(array $deliveries, array $events = [], ?string $mode = null)` lists only the deliveries for the hand-over; `EventStore::insert()` takes an optional status and reason.
- `webhook:deliver` prints one line per event of an accepted delivery (id, type, status with reason or route, or `duplicate`) and says whether the events went to the delivery handlers.
- `webhook:endpoint:delete` mentions in its confirmation question that the endpoint's routes are deleted with it.
- The log redaction (`Log\WebhookSecretRedactionProcessor`) masks `X-Gitlab-Token` in every spelling, also in the line of a rejected delivery (401); covered by tests with the GitLab fixtures.

### Added

- The source-neutral event context of the adapter contract (`Model\EventContext`, passed with `WebhookRemoteEvent`): actor (`Model\Actor`, stable id and display name), references to project, target, note and discussion (`Model\Reference`), the tri-state facts system generated, edit, confidential or internal and mentions the endpoint (`Model\EventFacts`, `Model\Fact`; an unknown fact never triggers its filter), and attribute values for the route matcher. An adapter declares its filter attributes by name and kind (`Model\FilterAttributes`, `Model\AttributeKind`). The endpoint's `actorHandle` reaches the adapter in the request attribute `WebhookIntake::ENDPOINT_HANDLE_ATTRIBUTE` (helper `AbstractWebhookParser::endpointHandle()`).
- `Model\EndpointMode` and `Model\IgnoreReason` with the stored reasons `own_actor`, `system_generated`, `edit`, `not_mentioned`, `confidential`, `actor_not_allowed`, `actor_rate_limited` and `no_route`.
- `Intake\EventFilter` (the filters in their fixed order), `Intake\ActorRateLimiter` (the rate limit per endpoint and actor, `actorRateLimit` events per sliding hour, default 20; the endpoint fields `allowedActorIds` and `actorRateLimit`, stored since 0.1.0, now apply in the mode `process`), and `Intake\SlidingWindowLimiter`, the sliding window shared with `EndpointRateLimiter`.
- The table `webhook_route` with the audited entity `WebhookRoute` (endpoint, name unique per endpoint, event type, attribute filters, process definition key, static variables, agent, priority, active), created by the migration `Dmstr\Webhook\Migrations\Version20261203182500`, and the router `Routing\EventRouter` with `Routing\RouteMatcher`: the first active route by priority, creation time and id whose event type is null or equal and whose filters equal the event's attributes strictly.
- The admin API of routes under `/api/admin/webhook_routes` (list, read, create, update as merge patch, delete; filters `endpoint`, `name`, `eventType`, `active`) behind the existing permission `webhook:route:manage`, and its console twins `webhook:route:list`, `webhook:route:show`, `webhook:route:create`, `webhook:route:update` and `webhook:route:delete`. Route filters are validated against the attributes the adapter of the route's endpoint declares (`Validator\DeclaredRouteFilters`, 422 for an undeclared attribute or a value of another kind).
- The event status `handled`: a delivery handler of the application processed the event (terminal). `WebhookEvent.route` holds the id of the matching route, without a foreign key.
- `Intake\EventStatusTransition`, the public way for application code (a delivery handler, or later a Messenger handler that knows only the event id) to set the terminal status of an event: `handled()`, `ignored()` and `failed()`, each with the event id (`Uuid` or string) and an optional reason. Allowed only from `received`, as one conditional `UPDATE … WHERE id = ? AND status = 'received'` (`EventStore::transition()`), so it is race-free and never leaves a terminal status; it returns whether it changed the event.
- `Model\EventDisposition`, `IntakeOutcome::$events`, `IntakeOutcome::$mode` and `IntakeOutcome::handsOff()`: what the intake did with each event of a delivery.
- The adapter `gitlab` (`Adapter\GitlabParser`, disabled by default, enable with `dmstr_webhook.adapters.gitlab: true`), built and tested against GitLab 15.11 payloads: verification of `X-Gitlab-Token` with `hash_equals()`; the event types `gitlab.note` (Note Hook and Confidential Note Hook on merge requests and issues), `gitlab.merge_request` and `gitlab.tag_push`, every other hook kind and notes on commits or snippets accepted without an event; an event context with the GitLab user id as actor, project, target (`merge_request` or `issue` with its `iid`, `tag`), note and discussion references, the facts system generated, edit (`updated_at` differs from `created_at`), confidential or internal (`event_type` `confidential_note` or a confidential issue) and mentions the endpoint, and the filter attributes `project_id`, `project_path`, `noteable_type`, `target_iid` and `action`. The dedupe key is the semantic key per kind (note: project, note id and `updated_at`; merge request: project, `iid`, action and `updated_at`; tag push: project, ref, `before` and `after`) without the delivery UUID, because GitLab 15.11 sends a resend with the identical body and a new `X-Gitlab-Event-UUID`. Accepted: two updates of one merge request with the same action within one second are one event.
- `Adapter\MarkdownMention`, the mention rule of the GitLab adapter: `@<handle>` as a whole token, case-insensitive, not inside fenced code blocks or inline code, a longer handle with the same beginning does not count.
- Anonymised fixtures of GitLab 15.11 deliveries (`tests/Fixtures/gitlab/`, YAML with `origin`, `headers` and `body`; captured or derived, e.g. edits and system notes, which GitLab 15.11 does not deliver) and a fixture-driven intake matrix for both modes without and with database (`GitlabMatrixUnitTest`, `GitlabMatrixDatabaseTest` on PostgreSQL and MySQL 8), plus a guard that fails when a fixture contains a non-neutral host, a redaction placeholder, an avatar service URL or, with `WEBHOOK_RAW_CAPTURES_DIR` set locally, any value of the raw captures.
- `symfony/type-info` (`^7.4`) as a direct requirement: the endpoint entity uses its classes, which came only through `api-platform/core` before.
- README sections on endpoint modes, filters and reasons, the rate limit per actor, routes, delivery handlers and the status transition, the event context for adapter authors, the GitLab adapter, and the upgrade from 0.1.x.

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

[0.2.0]: https://github.com/dmstr/webhook-bundle/releases/tag/0.2.0
[0.1.2]: https://github.com/dmstr/webhook-bundle/releases/tag/0.1.2
[0.1.1]: https://github.com/dmstr/webhook-bundle/releases/tag/0.1.1
[0.1.0]: https://github.com/dmstr/webhook-bundle/releases/tag/0.1.0

<!-- - revised 2026-11-27 (console twins, full README) -->
<!-- - revised 2026-11-30 (complete first release entry: intake, adapters, hand-off, redaction, delivery twin, clock, symfony/cache, tests) -->
<!-- - revised 2026-11-30 (release heading 0.1.0) -->
<!-- - revised 2026-12-01 (0.1.1: MySQL 8 support) -->
<!-- - revised 2026-12-01 (release heading 0.1.1) -->
<!-- - revised 2026-12-03 (unreleased: endpoint mode, status handled, webhook_route) -->
<!-- - revised 2026-12-03 (intake modes: hand-off only in mode handler, filter reasons, routing result, status transition service) -->
<!-- - revised 2026-12-03 (unreleased entry tidied into one: upgrade note, adapter contract, constructors, routes API) -->
<!-- - revised 2026-12-03 (GitLab adapter, fixtures and guard, type-info requirement, release heading 0.2.0) -->
<!-- - revised 2026-12-03 (0.2.1: Basecamp 4 adapter, verifyPathSecret(), source-neutral test support) -->
<!-- - revised 2026-12-04 (0.3.0: GitLab reply client, conditional loading, reply transport, suggestions and allow-plugins) -->
