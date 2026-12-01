<!-- file generated with AI assistance: Claude Code - 2026-11-30 21:46:11 UTC -->

# CLAUDE.md

This is a public open-source package maintained under github.com/dmstr.

Symfony bundle for incoming webhooks: endpoints per source (slug, encrypted write-only secret, IP allowlist, limits) with an audited admin API for API Platform and console twins, the intake `POST /webhook/{slug}/{secret?}` with source adapters on the `RequestParserInterface` of `symfony/webhook`, an event trail aligned with CloudEvents, a hand-off seam after the response and a Monolog processor that keeps secrets out of the logs. See `README.md` for the concepts.

## Language policy

**Everything in this repository is in English**: commit messages, code, comments, documentation, test names and test data, and all communication about the repository (pull request titles and descriptions, code review, issues, and chat with the coding assistant). These packages are public and English-only; do not reference private projects, internal trackers or company internals.

## Requirements and tests

PHP >= 8.5 (see `composer.json`). The PHPUnit suite (configuration `phpunit.dist.xml`) has two test suites:

- `unit` (`tests/Unit`): no kernel, no database. Run it with `vendor/bin/phpunit --testsuite unit`.
- `integration` (`tests/Integration`): boots the test kernel in `tests/Kernel` (neutral test roles, a stand-in permission voter, a frozen `clock`). Tests in the group `database` need PostgreSQL from `DATABASE_URL` (the database name must end with `_test`); the schema is created by running the migrations, the bundle's own one included. Without a server, run `vendor/bin/phpunit --testsuite integration --exclude-group database`.

Test helpers live only under `tests/`. Replay-window tests build their Standard Webhooks signatures with the time of a frozen clock (`MockClock`), never with `time()`; only the test of the system-time fallback uses `time()`.

## Invariants

- The namespace `Dmstr\Webhook`, the bundle class `WebhookBundle`, the configuration root `dmstr_webhook`, the container parameters `dmstr_webhook.*`, the tags `dmstr_webhook.adapter` and `dmstr_webhook.delivery_handler`, the route `dmstr_webhook_intake`, the console command names (prefix `webhook:`), the log channel `webhook` and the table names `webhook_endpoint` and `webhook_event` are public API.
- The migration class `Dmstr\Webhook\Migrations\Version20261127220000` never changes: applications store the class name. It references `dmstr_api_configuration`; it sorts after `Dmstr\ApiConfiguration\Migrations` by class name and needs no custom comparator (guarded by `tests/Integration/Migration/MigrationOrderTest.php`). A new migration keeps a timestamp later than the existing one.
- The bundle checks only permissions with `is_granted()`: the constants of `Dmstr\Webhook\Security\WebhookPermissions`, tagged `za7_core.permission` in `config/services.yaml`. No `ROLE_*` name is checked in `src/` or `config/`; the host application maps permissions to roles through its own voter. The tag name `za7_core.permission` stays. A new permission gets a constant, a tag, a test and a README update in the same change.
- The bundle never prepends `api_platform.mapping.paths`: API Platform adds the host application's default resource directories only while that list is empty, so a prepended path drops the host's own resources. The bundle's resources are discovered through the registered bundle (`src/Entity`); guarded by `tests/Unit/DependencyInjection/WebhookBundlePrependTest.php` and `tests/Integration/WebhookWiringTest.php`.
- Hard requirements stay minimal: monolog, the lock component, the clock component, the security bundle and the audit-log bundle are optional (`suggest`), and the container must build without them; `clock` and `lock.factory` are optional references.
- Secrets never appear in responses (only the mask `********`), exception messages, console output or logs; the payload of an event is in no serialization group.
