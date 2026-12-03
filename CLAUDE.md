<!-- file generated with AI assistance: Claude Code - 2026-11-30 21:46:11 UTC -->

# CLAUDE.md

This is a public open-source package maintained under github.com/dmstr.

Symfony bundle for incoming webhooks: endpoints per source (slug, encrypted write-only secret, IP allowlist, limits) with an audited admin API for API Platform and console twins, the intake `POST /webhook/{slug}/{secret?}` with source adapters on the `RequestParserInterface` of `symfony/webhook`, an event trail aligned with CloudEvents, endpoint modes (`process`: filters, rate limit per actor and routes; `handler`: hand-off to the application's delivery handlers after the response) and a Monolog processor that keeps secrets out of the logs. See `README.md` for the concepts.

## Language policy

**Everything in this repository is in English**: commit messages, code, comments, documentation, test names and test data, and all communication about the repository (pull request titles and descriptions, code review, issues, and chat with the coding assistant). These packages are public and English-only; do not reference private projects, internal trackers or company internals.

## Requirements and tests

PHP >= 8.5 (see `composer.json`). The PHPUnit suite (configuration `phpunit.dist.xml`) has two test suites:

- `unit` (`tests/Unit`): no kernel, no database. Run it with `vendor/bin/phpunit --testsuite unit`.
- `integration` (`tests/Integration`): boots the test kernel in `tests/Kernel` (neutral test roles, a stand-in permission voter, a frozen `clock`). Tests in the group `database` need PostgreSQL or MySQL 8 from `DATABASE_URL` (PostgreSQL by default in `phpunit.dist.xml`; the database name must end with `_test`); the schema is created by running the migrations, the bundle's own ones included. The workflow `Tests` (`.github/workflows/tests.yml`) runs both suites, group `database` included, as a matrix on PostgreSQL 16 and MySQL 8.0. Without a server, run `vendor/bin/phpunit --testsuite integration --exclude-group database`.

Test helpers live only under `tests/`. The intake is tested through a data-driven matrix: `tests/Support/IntakeCase.php` (one row: endpoint configuration, request, expected result per mode), `IntakeExpectation.php`, `IntakeHarness.php` (the real intake over an in-memory store, no kernel) and `IntakeMatrix.php` (the source-neutral rows); the same rows run against the database in `tests/Integration/Intake/IntakeMatrixDatabaseTest.php`. Test adapters live in `tests/Kernel/` (`ContextTestAdapter`, `ActorlessTestAdapter`, `FilterAttributesTestAdapter`); a source adapter with fixtures adds its rows in its own provider with the same row shape. The GitLab adapter does so: `tests/Fixtures/gitlab/` holds one anonymised GitLab 15.11 delivery per YAML file (`origin` captured or derived, `headers`, `body`), loaded by `tests/Support/GitlabFixtures.php` and turned into rows by `tests/Support/GitlabMatrix.php`.

Fixtures are public: never copy a raw capture or any of its values into `tests/Fixtures/`; use neutral values (`example.com` hosts, invented ids, names, UUIDs, SHAs and texts). `tests/Unit/Fixtures/FixtureAnonymisationTest.php` enforces structural rules always and, with `WEBHOOK_RAW_CAPTURES_DIR` pointing to a local directory of raw captures (kept outside the repository), fails on any captured value found in a fixture; run it locally whenever fixtures change.

Replay-window tests build their Standard Webhooks signatures with the time of a frozen clock (`MockClock`), never with `time()`; only the test of the system-time fallback uses `time()`.

## Layout

- `src/Model/`: the source-neutral value objects and enums of the adapter contract and the intake (`EventContext`, `Actor`, `Reference`, `EventFacts`, `Fact`, `FilterAttributes`, `AttributeKind`, `EndpointMode`, `IgnoreReason`, `EventDisposition`); excluded from service discovery.
- `src/Intake/`: the intake, its filters (`EventFilter`), limiters (`EndpointRateLimiter`, `ActorRateLimiter` over `SlidingWindowLimiter`), storage (`EventStore`), hand-off (`DeliveryHandOff`) and `EventStatusTransition`.
- `src/Routing/`: `EventRouter` and `RouteMatcher`, the route of an event in the mode `process`.

## Invariants

- The namespace `Dmstr\Webhook`, the bundle class `WebhookBundle`, the configuration root `dmstr_webhook`, the container parameters `dmstr_webhook.*`, the tags `dmstr_webhook.adapter` and `dmstr_webhook.delivery_handler`, the route `dmstr_webhook_intake`, the console command names (prefix `webhook:`), the log channel `webhook`, the table names `webhook_endpoint`, `webhook_event` and `webhook_route`, the endpoint modes `process` and `handler`, the event statuses and the ignore reasons (`IgnoreReason`) are public API.
- Migration classes never change once released (`Version20261127220000`, `Version20261201180000`, `Version20261203182500`): applications store the class name; a schema change gets a new migration. The first one references `dmstr_api_configuration`; they sort after `Dmstr\ApiConfiguration\Migrations` by class name and need no custom comparator (guarded by `tests/Integration/Migration/MigrationOrderTest.php`). A new migration keeps a timestamp later than the existing ones.
- The bundle checks only permissions with `is_granted()`: the constants of `Dmstr\Webhook\Security\WebhookPermissions`, tagged `za7_core.permission` in `config/services.yaml`. No `ROLE_*` name is checked in `src/` or `config/`; the host application maps permissions to roles through its own voter. The tag name `za7_core.permission` stays. A new permission gets a constant, a tag, a test and a README update in the same change.
- The bundle never prepends `api_platform.mapping.paths`: API Platform adds the host application's default resource directories only while that list is empty, so a prepended path drops the host's own resources. The bundle's resources are discovered through the registered bundle (`src/Entity`); guarded by `tests/Unit/DependencyInjection/WebhookBundlePrependTest.php` and `tests/Integration/WebhookWiringTest.php`.
- Hard requirements stay minimal: monolog, the lock component, the clock component, the security bundle and the audit-log bundle are optional (`suggest`), and the container must build without them; `clock` and `lock.factory` are optional references.
- Secrets never appear in responses (only the mask `********`), exception messages, console output or logs; the payload of an event is in no serialization group. No text of a source object (e.g. a note body) enters the event context, route variables or log lines; it stays in the stored payload.

<!-- - revised 2026-12-03 (database tests on PostgreSQL and MySQL 8 in CI, layout of src/Model and src/Routing, intake test matrix, public names of 0.2.0) -->
<!-- - revised 2026-12-03 (GitLab fixtures and the anonymisation guard) -->
