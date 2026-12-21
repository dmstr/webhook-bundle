<!-- file generated with AI assistance: Claude Code - 2026-12-14 22:41:34 UTC -->

# Upgrading

[Documentation index](README.md) · [Package README](../README.md)

Steps for the releases that need action. All other changes are listed in the [CHANGELOG](../CHANGELOG.md).

## 0.12.x to 0.13.0

0.13.0 requires `dmstr/api-platform-utils-bundle` `^0.12.0` and `dmstr/flowable-bundle` `^0.24.0`; the 0.11 line of api-platform-utils-bundle and flowable-bundle 0.21 to 0.23 are no longer allowed, because flowable-bundle 0.24.0 is the first release that installs next to api-platform-utils-bundle 0.12. Where `dmstr/neuron-ai-bundle` is installed, raise it to `^0.9` for the same reason. Raise the constraints where the application requires these packages itself; flowable-bundle 0.22.0 and 0.23.0 come along, see their upgrade notes.

## 0.11.x to 0.12.0

0.12.0 refuses every argument of a [write tool](answer-worker.md#write-tools) that the configuration does not classify. Read the upgrade notes of 0.12.0 in [CHANGELOG.md](../CHANGELOG.md). In short:

1. **Add `allowed_arguments` to every entry of `write_tools`** (breaking): the key is mandatory, and a configuration without it fails the container build. List the arguments of the tool that are neither project nor free-text arguments and that the agent may pass; `[]` when there are none. Any other argument now refuses the call. Without `write_tools` nothing changes.
2. **Raise `dmstr/neuron-ai-bundle` to `^0.8`** where it is installed: the bundle declares a `conflict` with `<0.8`, because the Neuron agent passes the allowed argument names to its tool argument guard; `^0.7` is no longer allowed. Without the package nothing changes; it stays a suggestion.
3. **No migration, no redeploy** of the process definition.

## 0.11.0 to 0.11.1

0.11.1 requires `dmstr/flowable-bundle` `^0.21.0`; `^0.18.0` and `^0.19.0` are no longer allowed, because 0.21.0 is the first release that installs next to `dmstr/openapi-json-schema-bundle` 0.7. Raise the constraint where the application names it. The bundle's code is unchanged; no migration, no configuration change.

## 0.10.x to 0.11.0

0.11.0 lets the answer agent call [write tools](answer-worker.md#write-tools) under confinement. Read the upgrade notes of 0.11.0 in [CHANGELOG.md](../CHANGELOG.md). In short:

1. **Raise `dmstr/neuron-ai-bundle` to `^0.7`** where it is installed: the bundle declares a `conflict` with `<0.7`, because the Neuron agent passes additional project arguments and an input rewriter to its tool argument guard. Without the package nothing changes; it stays a suggestion.
2. **Nothing changes without `write_tools`**: the new key defaults to `{}`, and every tool of `tool_project_arguments` stays a read tool, called as in 0.10.0. To give the agent a write tool, map it in `tool_project_arguments` and add its entry with the complete list of its free-text arguments.
3. **No migration, no redeploy** of the process definition.

## 0.9.x to 0.10.0

0.10.0 adds the four read-only [MCP tools](mcp-tools.md) and the permission `webhook:mcp:read`. Read the upgrade notes of 0.10.0 in [CHANGELOG.md](../CHANGELOG.md). In short:

1. **Map `webhook:mcp:read`** where the application's permission map must name every announced permission: such a container does not build until the new permission is mapped, so map it in the same change that raises the bundle. Grant it to the roles that may follow endpoints and events through MCP; it implies no other permission and no other permission implies it.
2. **Nothing is served without an MCP server.** Without `symfony/mcp-bundle` registered, the tool declarations are inert and the REST API, the OpenAPI document and the Hydra documentation are unchanged.
3. **No migration, no configuration change, no redeploy** of the process definition.

## 0.8.x to 0.9.0

0.9.0 gives the agent of the answer worker the [target context](answer-worker.md#target-context) of the question. Read the upgrade notes of 0.9.0 in [CHANGELOG.md](../CHANGELOG.md). In short:

1. **Raise `dmstr/neuron-ai-bundle` to `^0.6`** where it is installed: the bundle declares a `conflict` with `<0.6`, so Composer refuses an installed 0.5.x at install time instead of every answer failing at run time. Without the package nothing changes; it stays a suggestion.
2. **An own `AnswerAgentInterface`** keeps working unchanged; to use the context, read `AnswerAgentRequest::$targetContext`.
3. **No migration, no configuration change, no redeploy** of the process definition.

## 0.7.x to 0.8.0

0.8.0 follows the dmstr bundles it depends on to their current releases and marks the custom operations for them; no public name, configuration key, permission or table changes. Read the upgrade notes of 0.8.0 in [CHANGELOG.md](../CHANGELOG.md). From 0.6.x or 0.5.x, follow [0.6.x to 0.7.0](#06x-to-070) and the sections below it first. In short:

1. **Raise the dependencies with the bundle**: `dmstr/api-configuration-bundle` `^0.9.0`, `dmstr/api-platform-utils-bundle` `^0.11.0`, `dmstr/flowable-bundle` `^0.18.0 || ^0.19.0` and, through api-configuration-bundle, `dmstr/openapi-json-schema-bundle` `^0.6.0`; for the Neuron agents `dmstr/neuron-ai-bundle` 0.5, the first release that installs next to these (0.6 since webhook-bundle 0.9.0, see [0.8.x to 0.9.0](#08x-to-090)). Applications that stay on flowable-bundle 0.17 or older, or on the older utils or api-configuration bundles, stay on 0.7.x, which keeps the old dependency lines.
2. **Apply the consumer actions of those releases**; the bundle adds none of its own. Above all: set `api_platform.serializer.hydra_prefix: true` (or switch the discovery filter of utils off), expect the discovery documents (`/api/docs.*`, `/api`, `/api/contexts/Entrypoint`) to be filtered per caller, which hides each webhook operation from callers without its permission (the payload and prune operations from a holder of `webhook:event:read` only), and clear `cache.app` after the upgrade.
3. **No migration, no redeploy** of the process definition.

## 0.6.x to 0.7.0

0.7.0 adds the optional [classifier fallback](classifier.md); read the upgrade notes of 0.7.0 in [CHANGELOG.md](../CHANGELOG.md) before deploying it. From 0.5.x, follow [0.5.x to 0.6.0](#05x-to-060) first. In short:

1. **Run the migrations.** `Dmstr\Webhook\Migrations\Version20261208093500` adds `route_origin`, `attributes` and `classify_claimed_at` (nullable) to `webhook_event` and `classifier_rate_limit` (not null, default 20) to `webhook_endpoint`; it writes no row.
2. **Without a classifier nothing changes**, and neither does it on endpoints without `classifierAgent`: events no route rule matches are `ignored` with `no_route` as before.
3. **Check the endpoints whose `classifierAgent` is already set.** The field existed since 0.1.0 without effect. As soon as a classifier is available in the container, such an endpoint in the mode `process` starts classifying. List them, and clear the field where that is not wanted (`webhook:endpoint:update <endpoint> --classifier-agent=`):

   ```sql
   SELECT slug, mode, active, classifier_agent
   FROM webhook_endpoint
   WHERE classifier_agent IS NOT NULL AND TRIM(classifier_agent) <> ''
   ORDER BY slug;
   ```

4. **To classify**, provide a classifier (install `dmstr/neuron-ai-bundle` 0.6 and register its bundle, or define `ClassifierAgentInterface` yourself; see [Answer schema](classifier.md#answer-schema) for the agent's `responseSchema`) and set `classifierAgent` on the endpoints. An application that routes the bundle's Messenger messages itself also routes `Dmstr\Webhook\Classifier\ClassifyEvent`.
5. **Clients** that switch over the event status or the ignore reason meet the status `classifying` and the seven `classifier_*` reasons; the event has the new fields `routeOrigin` and `classifyClaimedAt`, and its item response `attributes`.
6. **Retention.** The [retention](retention.md) of 0.6.0 deletes `classifying` events like any other, together with their `attributes`; a classification of a deleted event does nothing (see [Consequences of deleting events](retention.md#consequences-of-deleting-events)).

## 0.5.x to 0.6.0

0.6.0 adds the [retention](retention.md) of events and the [payload operation](resources.md#payload-of-one-event); read the upgrade notes of 0.6.0 in [CHANGELOG.md](../CHANGELOG.md). In short:

1. **No migration.** The schema is unchanged, and there is no new Composer dependency.
2. **Map the two new permissions** `webhook:event:read_payload` and `webhook:event:prune` (see [Permissions](permissions.md)) in the same change as the upgrade. An application whose permission map must name every announced permission does not build its container until both are mapped; with a voter over `WebhookPermissions::ALL` they are covered already, so check that they reach only the intended roles. `webhook:event:read` grants neither.
3. **Optionally set the retention** with `dmstr_webhook.retention.days` (default 90).
4. **Route and schedule `PruneWebhookEvents`** (see [Scheduling and routing the message](retention.md#scheduling-and-routing-the-message)), or run `webhook:event:prune` from a cron.
5. **Nothing is deleted until the application runs a prune.** Before the first run, read [First run on a large table](retention.md#first-run-on-a-large-table) and the [consequences](retention.md#consequences-of-deleting-events) for re-deliveries and for process instances that still wait at the answer task.

## 0.4.x to 0.5.0

0.5.0 adds the optional [answer worker](answer-worker.md); read the upgrade notes of 0.5.0 in [CHANGELOG.md](../CHANGELOG.md) before deploying it. In short:

1. **Run the migrations.** `Dmstr\Webhook\Migrations\Version20261207120000` adds `answer_claimed_at` (nullable) and `answer_attempts` (not null, default 0) to `webhook_event`; existing events get 0 attempts and no claim.
2. **Without an agent and a reply port nothing changes**: no handler of the bundle is registered, and started instances wait at the answer task as in 0.4.x.
3. **To answer**, provide an agent (install `dmstr/neuron-ai-bundle` 0.6 and register its bundle, or define `AnswerAgentInterface` yourself), make the GitLab reply client available (library, adapter `gitlab`, a `replyConnection` on the endpoints), set `dmstr_webhook.answer.tool_project_arguments` for the tools the agent may call (empty, every tool call is refused), and run `flowable:external-worker:run` for the topics `webhook-answer` and `webhook-error-answer` (see [Running the worker](answer-worker.md#running-the-worker)). An application that served these topics with a handler of its own removes it, because a topic takes one handler.
4. **No redeploy.** The process definition is unchanged; `webhook:process:deploy` reports `unchanged`.
5. **Check the instances that wait at the answer task.** When the worker first runs, it takes every waiting job, however old: the event is `started` without `replyReference` and with 0 attempts, so it is claimed as the first attempt and answered, or ends `failed` with an error answer. List those events before the first run:

   ```sql
   SELECT dedupe_key, type, route, process_instance_id, received_at
   FROM webhook_event
   WHERE status = 'started' AND reply_reference IS NULL
   ORDER BY received_at;
   ```

   The list also holds events whose instance no longer waits (e.g. finished by a worker of the application); those stay `started`, because the bundle only acts on a job of the engine. To avoid late answers to old questions, delete their process instances in the engine before the first run; their events then stay `started`. The bundle offers no operation that moves a `started` event to another status.

## 0.3.x to 0.4.0

0.4.0 starts the process of routed events; read the upgrade notes of 0.4.0 in [CHANGELOG.md](../CHANGELOG.md) before deploying it. In short:

1. **Run the migrations.** `Dmstr\Webhook\Migrations\Version20261205225504` adds the claim and reference columns to `webhook_event`.
2. **Define the transport `webhook`** with a durable DSN and consume it with a worker, and **register FlowableBundle** (see [Messenger transport and FlowableBundle](installation.md#messenger-transport-and-flowablebundle)).
3. **Deploy the process definition** with `webhook:process:deploy`, give every endpoint in the mode `process` a Flowable connection, and make the routes name a deployed key in `processDefinitionKey`.
4. **Schedule the catch-up** (see [Catch-up](process-start.md#catch-up)).
5. **Check the events that are `routed` already.** 0.3.x stopped at `routed`. The catch-up starts such events received within `catch_up.max_age` (24 hours by default) before its run, or sets them `failed` where a start cannot work (e.g. `route_missing`, `connection_missing`, `definition_not_deployed`); older ones stay `routed` untouched. List both groups before upgrading, with the cutoff set to the time of the first catch-up run minus `catch_up.max_age`, in UTC:

   ```sql
   SELECT dedupe_key, type, route, received_at,
          CASE WHEN received_at >= '2026-12-06 08:00:00'
               THEN 'started by the catch-up'
               ELSE 'left untouched' END AS on_upgrade
   FROM webhook_event
   WHERE status = 'routed' AND process_instance_id IS NULL
   ORDER BY received_at;
   ```

   After the upgrade, `webhook:process:catch-up --dry-run` lists what the next run would start. To avoid the retroactive start, schedule the catch-up only once those events are older than `catch_up.max_age`, or keep `catch_up.max_age` low (at least 601 seconds, above the claim lease) until they are.
6. **Changed constructors.** Application code that builds `WebhookIntake` itself has to pass a `MessageBusInterface` after `EventRouter`.

## 0.1.x to 0.2.0

0.2.0 breaks 0.1.x installations; read this before deploying it.

1. **Run the migrations** (`php bin/console doctrine:migrations:migrate`). `Dmstr\Webhook\Migrations\Version20261203182500` adds the column `webhook_endpoint.mode`, sets every existing endpoint to `process` and creates the table `webhook_route`.
2. **Switch endpoints that feed delivery handlers to `handler`.** After the migration an existing endpoint is in the mode `process` with an empty allowlist and no routes: its deliveries are still answered `202`, but every event is stored `ignored` with a reason (`actor_not_allowed` for the shipped adapters) and none reaches a delivery handler until the endpoint is switched:

   ```bash
   php bin/console webhook:endpoint:update <slug-or-uuid> --mode=handler
   ```

   or `PATCH /api/admin/webhook_endpoints/{id}` with `{"mode": "handler"}` (`application/merge-patch+json`). Events stored as `ignored` before the switch are not handed over afterwards.
3. **Pass the mode wherever endpoints are created.** `mode` has no default: a POST without it answers 422, and `webhook:endpoint:create` needs `--mode=process` or `--mode=handler`. Update scripts, fixtures and tests that create endpoints.
4. **Adapters that implement `WebhookAdapterInterface` directly** must add `filterAttributes()`; adapters extending `AbstractWebhookParser` inherit `FilterAttributes::none()`.
5. **Delivery handlers** now set the terminal status of their events with `EventStatusTransition`; without it the events stay `received`. A handler that throws leaves its event `failed`.
6. **Changed constructors.** Application code that builds these classes itself instead of through the container has to follow the new signatures: `WebhookIntake` takes `EventFilter`, `ActorRateLimiter` and `EventRouter` after `EventStore`; `EndpointRateLimiter` takes a `SlidingWindowLimiter` instead of the storage and lock factory; `DeliveryHandOff` takes `EventStatusTransition` after the handlers; `IntakeOutcome::accepted()` takes the deliveries for the hand-over, the event dispositions and the endpoint's mode; `EventStore::insert()` takes an optional status and reason.

See also: [installation.md](installation.md), [permissions.md](permissions.md), [configuration.md](configuration.md)
