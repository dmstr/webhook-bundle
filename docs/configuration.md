<!-- file generated with AI assistance: Claude Code - 2026-12-14 22:41:34 UTC -->

# Configuration

[Documentation index](README.md) · [Package README](../README.md)

## The `dmstr_webhook` tree

```yaml
# config/packages/dmstr_webhook.yaml
dmstr_webhook:
    adapters:
        basecamp4: false         # off by default
        gitlab: false            # off by default
        passthrough: true        # on by default
        passthrough_path: false  # off by default
        standard_webhooks: false # off by default
    body_cap: 1048576            # default request body cap in bytes
    rate_limit: 60               # default deliveries per minute and endpoint
    catch_up:
        min_age: 300             # seconds; younger routed events are left to their first dispatch
        max_age: 86400           # seconds; older routed events are never started by the catch-up
    classifier:
        claim_lease: 300         # seconds a classification attempt's claim blocks other attempts
    retention:
        days: 90                 # a prune run deletes the events received before now minus this many days
    answer:
        claim_lease: 600         # seconds an attempt's answer claim blocks other attempts
        max_attempts: 3          # answer attempts per event; the last one gives up (error answer)
        retry_delay: 30          # seconds before the engine retries a failed attempt
        tool_project_arguments: {} # tool name => argument that carries the project; empty refuses every tool call
        write_tools: {}          # tool name => {additional_project_arguments, free_text_arguments, allowed_arguments}; empty: every tool is a read tool
```

| Key | Type | Default | Meaning |
| --- | --- | --- | --- |
| `adapters` | map of source name to bool | `{passthrough: true}` | Enabled flag per source adapter. `passthrough` is enabled unless set to `false`; every other source is disabled unless set to `true`. A disabled adapter registers no service, and an endpoint's `sourceType` must name an enabled source (422 otherwise). |
| `body_cap` | int, 1 to 1048576 | `1048576` (1 MiB) | Request body cap for endpoints without their own `bodyCap`. 1 MiB (`WebhookBundle::MAX_BODY_CAP`) is also the hard upper bound; cap the body in the reverse proxy at the same size (see [Log redaction](logging-and-proxies.md#log-redaction)). |
| `rate_limit` | int, at least 1 | `60` | Deliveries per minute (sliding window) for endpoints without their own `rateLimit`. |
| `catch_up.min_age` | int, at least 1 | `300` (5 minutes) | Minimum age, since it was received, of an event the [catch-up](process-start.md#catch-up) starts; a younger event is left to its first dispatch. |
| `catch_up.max_age` | int, greater than `min_age` and than 600 | `86400` (24 hours) | Age limit of an event the catch-up starts; an older event is never started by it. It must exceed the claim lease of 600 seconds (`ProcessStarter::LEASE_SECONDS`), or an event whose start attempt died would leave the window before its claim expires; the container build fails otherwise. The same window applies to `classifying` events: the catch-up dispatches them again within it and ends older ones `ignored` with `classifier_expired`. |
| `classifier.claim_lease` | int, at least 1, below `catch_up.max_age` | `300` (5 minutes) | Seconds the claim of a classification attempt of the [classifier fallback](classifier.md) blocks other attempts; the claim of an attempt that died expires after it. Keep it above the slowest model call, or a re-dispatched message of the catch-up asks the model a second time. A value of `catch_up.max_age` or more fails the container build, because an event whose attempt died would leave the window before its claim expires. |
| `retention.days` | int, 1 to 36500 | `90` | Default retention of a [prune](retention.md) run that names none: it deletes every event received before now minus this many days, whatever its status and endpoint. Nothing is deleted until the application runs a prune. |
| `answer.claim_lease` | int, at least 1 | `600` (10 minutes) | Seconds the answer claim of an event blocks other attempts of the [answer worker](answer-worker.md); the claim of an attempt that died expires after it. |
| `answer.max_attempts` | int, at least 1 | `3` | Answer attempts per event, counted on the event (`answerAttempts`); the attempt at the limit gives up with the BPMN error instead of a retry. |
| `answer.retry_delay` | int, at least 0 | `30` | Seconds before the engine retries a failed answer attempt. |
| `answer.tool_project_arguments` | map of tool name to argument name | `{}` | The tools the agent may call, each with the name of the argument that carries the project; see [Tool calls](answer-worker.md#tool-calls). Names and arguments are non-empty strings, tool names are kept verbatim. The bundle ships no tool names: with the empty default every tool call is refused. |
| `answer.write_tools` | map of tool name to `{additional_project_arguments: list, free_text_arguments: list, allowed_arguments: list}` | `{}` | Marks tools of `tool_project_arguments` as write tools; see [Write tools](answer-worker.md#write-tools). `free_text_arguments` and (since 0.12.0) `allowed_arguments` are required for every entry (`[]` declares that the tool has none), `additional_project_arguments` is optional (default `[]`). Every tool named here must be in `tool_project_arguments`; names are non-empty strings, kept verbatim; no argument may be the tool's project argument or be listed in two lists. A call of a write tool with an argument in none of these classes is refused. Any violation fails the container build, with or without `dmstr/neuron-ai-bundle`. With the empty default every tool is a read tool, as before 0.11.0. |

The values are also published as container parameters: `dmstr_webhook.adapters` (the full map), `dmstr_webhook.enabled_adapters` (list of enabled source names), `dmstr_webhook.body_cap`, `dmstr_webhook.rate_limit`, `dmstr_webhook.catch_up.min_age`, `dmstr_webhook.catch_up.max_age` and `dmstr_webhook.retention.days`. The `classifier` and `answer` settings are not published as parameters; they are bound to the arguments of the classifier and its catch-up, and of the answer handlers. The rate limit per actor and the classifier rate limit have no bundle default to configure; they are the endpoint fields `actorRateLimit` and `classifierRateLimit` (default 20 each).

## Environment variables

The bundle reads no environment variable itself. A host needs these for the bundles around it:

| Variable | Purpose |
| --- | --- |
| `CREDENTIALS_ENCRYPTION_KEY` | key of `dmstr/api-platform-utils-bundle` that encrypts the endpoint secrets (32 bytes, base64), e.g. `dmstr_api_platform_utils.credential_encryption.key: '%env(base64:CREDENTIALS_ENCRYPTION_KEY)%'`; see [Encryption key](installation.md#encryption-key) |
| `DATABASE_URL` | PostgreSQL or MySQL 8, see [Database platforms](installation.md#database-platforms) |
| `SYMFONY_TRUSTED_PROXIES`, `SYMFONY_TRUSTED_HEADERS` | the proxy chain the IP allowlist relies on, see [Trusted proxies](logging-and-proxies.md#trusted-proxies) |

## Prepended configuration

The bundle prepends, and the application's own configuration wins over it:

- `doctrine.orm.mappings.DmstrWebhook`: the attribute mapping of `src/Entity` (prefix `Dmstr\Webhook\Entity`).
- `doctrine_migrations.migrations_paths`: `Dmstr\Webhook\Migrations` => `migrations/`.
- `framework.messenger.routing`: `Dmstr\Webhook\Process\Start\StartProcess` and `Dmstr\Webhook\Classifier\ClassifyEvent` to the transport `webhook`; `framework.messenger.transports.webhook: 'in-memory://'` only when the application defines no transport `webhook` (see [Messenger transport and FlowableBundle](installation.md#messenger-transport-and-flowablebundle)).
- `monolog.channels`: `webhook`, when MonologBundle is registered.

The bundle does not touch `api_platform.mapping.paths`: API Platform finds its resources in the bundle's `src/Entity`.

See also: [installation.md](installation.md), [answer-worker.md](answer-worker.md), [process-start.md](process-start.md), [retention.md](retention.md)
