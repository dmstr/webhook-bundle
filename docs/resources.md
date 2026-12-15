<!-- file generated with AI assistance: Claude Code - 2026-12-14 22:41:34 UTC -->

# API resources

[Documentation index](README.md) · [Package README](../README.md)

Three API Platform resources under the route prefix `/admin` (`/api/admin/...` when API Platform is mounted at `/api`): endpoints, routes and events. Each operation checks a permission, see [permissions.md](permissions.md); the console twins are listed in [console-commands.md](console-commands.md).

## Endpoints

`/api/admin/webhook_endpoints` (GET collection, GET, POST, PATCH as merge patch, DELETE), permission `webhook:endpoint:manage`, filters `slug`, `sourceType` and `active`, ordered by slug.

| Field | Type | Default | Meaning |
| --- | --- | --- | --- |
| `id` | UUID | generated | read-only |
| `slug` | string | required | URL segment `/webhook/<slug>`: lowercase letters, digits and single dashes, at most 100 characters, unique |
| `sourceType` | string | `passthrough` | the adapter that verifies and parses deliveries; must be an enabled source |
| `mode` | `process` or `handler` | none, required on create | what happens to a stored event, see [Endpoint modes](intake.md#endpoint-modes); `null` or another value is rejected with 422 |
| `secret` | string | required on create | write-only, always read as `********`, see [Secrets](#secrets) |
| `secretChangedAt` | datetime | set with the secret | read-only; when the secret was last set or rotated |
| `active` | bool | `true` | an inactive endpoint answers 404 like an unknown one |
| `actorId` | string or null | null | the endpoint's own actor id in the source (e.g. the user id of a bot account); events of this actor are ignored in both modes (`own_actor`), so the endpoint does not answer its own events |
| `actorHandle` | string or null | null | the endpoint's own handle in the source (e.g. the username a mention addresses); passed to the adapter, which decides whether an event mentions the endpoint |
| `allowedActorIds` | list of strings | `[]` | actor ids in the source that may trigger processing, applied in the mode `process`; an empty list allows nobody, see [Filters and reasons](intake.md#filters-and-reasons) |
| `actorRateLimit` | int, 1 to 10000 | `20` | events per actor and hour, applied in the mode `process`, see [Rate limit per actor](intake.md#rate-limit-per-actor) |
| `ipAllowlist` | list of strings | `[]` | sender addresses and CIDR ranges, IPv4 or IPv6 (`192.0.2.10`, `192.0.2.0/24`, `2001:db8::/32`); a non-empty list rejects other senders with 403, an empty list filters nothing |
| `flowableConnection` | IRI or null | null | the connection (`dmstr/api-configuration-bundle`, `type` `flowable`, active) the [process start](process-start.md) and `webhook:process:deploy` use; an endpoint in the mode `process` without one cannot start a process (`connection_missing`) |
| `replyConnection` | IRI or null | null | the connection answers are posted with |
| `classifierAgent` | string or null | null | reference of an optional classifier agent (e.g. id or IRI), a plain string, no association, at most 255 characters, not checked when saved; in the mode `process` a non-blank value hands the events no route rule matches to the [classifier fallback](classifier.md), where a classifier is available in the container |
| `classifierRateLimit` | int, 1 to 10000 | `20` | classifier runs per hour, applied in the mode `process`, see [Classifier rate limit](classifier.md#classifier-rate-limit) |
| `bodyCap` | int or null | null | request body cap in bytes, 1 to 1048576; null takes `dmstr_webhook.body_cap` |
| `rateLimit` | int or null | null | deliveries per minute, 1 to 10000; null takes `dmstr_webhook.rate_limit` |
| `createdAt`, `updatedAt` | datetime | set by the bundle | read-only |

Example:

```bash
curl --request POST "https://app.example.com/api/admin/webhook_endpoints" \
    --header "Authorization: Bearer ${TOKEN}" \
    --header "Content-Type: application/ld+json" \
    --data '{"slug": "ci-builds", "sourceType": "passthrough", "mode": "handler", "secret": "'"${WEBHOOK_SECRET}"'", "ipAllowlist": ["192.0.2.0/24"]}'
```

Deleting an endpoint deletes its routes and its events (`ON DELETE CASCADE`).

## Secrets

- **Write-only.** Every response (item, collection, POST, PATCH) shows `********` for a stored secret; the ciphertext is never serialized.
- **Keep.** Omitting `secret` on PATCH or sending the mask `********` keeps the stored secret.
- **Rotate.** A new value replaces the stored secret and sets `secretChangedAt`; the audit log records the rotation with its actor (see [Audit and logging](logging-and-proxies.md#audit-and-logging)).
- **No removal.** `null` is rejected with 422: an endpoint always has a secret. Deactivate it with `active: false` instead.
- **Formats.** Token and path secrets are at least 32 characters from `A-Z a-z 0-9 _ -` (at most 512). Standard Webhooks secrets are `whsec_` followed by the base64 of 24 to 64 random bytes. Which format a source needs is decided by its adapter; the endpoint accepts either.
- **Storage.** The secret is encrypted with `CredentialEncryption` (`CREDENTIALS_ENCRYPTION_KEY`). The plain value exists only between the write and the encryption, and between the decryption and the comparison of the verification strategy. Violation messages never repeat the value.

A random token secret, for example:

```bash
openssl rand -base64 48 | tr '+/' '-_' | tr -d '='
```

## Routes

A route is a routing rule of an endpoint in the mode `process` (`Dmstr\Webhook\Entity\WebhookRoute`, table `webhook_route`): an event that passed the filters and the rate limit per actor and matches the rule is `routed` to the process the route names. Routes of an endpoint in the mode `handler` are accepted but never consulted.

`/api/admin/webhook_routes` (GET collection, GET, POST, PATCH as merge patch, DELETE), permission `webhook:route:manage`, filters `endpoint`, `name`, `eventType` and `active`, ordered by `priority`, `createdAt` and `id` (the order in which routes are tried), 30 items per page.

| Field | Type | Default | Meaning |
| --- | --- | --- | --- |
| `id` | UUID | generated | read-only |
| `endpoint` | IRI | required on create | the endpoint the route belongs to; cannot be changed afterwards (a PATCH ignores it) |
| `name` | string | required | at most 100 characters, unique per endpoint |
| `eventType` | string or null | null | the event type (CloudEvents `type` as the adapter reports it) the route matches exactly; null or empty matches any type |
| `filters` | map of attribute name to string, integer or boolean | `{}` | every entry must equal the event's attribute of that name; an empty map adds no condition; at most 50 entries; only attributes the endpoint's adapter declares, see below |
| `processDefinitionKey` | string | required | key of the process definition to start, at most 255 characters; the definition must be deployed on the endpoint's Flowable connection (the shipped one is `webhookAnswer`, see [Answer process](process-start.md#answer-process)) |
| `variables` | map of name to string, integer or boolean | `{}` | process variables of the instance a matching event starts (a variable named like one the bundle sets itself is dropped, see [Process variables](process-start.md#process-variables)); names of letters, digits and underscores, not starting with a digit, at most 64 characters; at most 50 entries |
| `agent` | string or null | null | optional agent the process uses, as id or IRI; passed as the process variable `webhookAgent`, and the agent the [answer worker](answer-worker.md) runs (not validated on save) |
| `priority` | int, -1000000 to 1000000 | `0` | lower is tried first |
| `active` | bool | `true` | an inactive route never matches |
| `createdAt`, `updatedAt` | datetime | set by the bundle | read-only |

`filters` and `variables` are replaced as a whole on PATCH. String values of both maps are at most 1000 characters.

**Variables are static.** They are values an administrator configures on the route; nothing of an event (payload, note or comment text) is ever written into them.

**Matching.** A route matches an event when it is active, its `eventType` is null or exactly the event's type, and every entry of `filters` is strictly equal (`===`) to the event's attribute of that name: `"1"` does not match `1`, `1` does not match `true`, and an attribute the event does not carry matches no value. The active routes of the endpoint are tried by `priority` ascending, then `createdAt`, then `id`; the first match wins.

**Validation against the adapter.** Each adapter declares the attributes a route may filter on, by name and kind (`string`, `integer` or `boolean`; see [Writing an own adapter](adapters.md#writing-an-own-adapter)). Creating or changing a route checks every filter against the declaration of the endpoint's adapter: a filter on an undeclared attribute, or with a value of another kind, is rejected with 422 at `filters[<name>]`, and the message lists the declared names. Filters on an endpoint whose source type is not an enabled adapter are rejected at `filters`. The GitLab adapter declares `project_id`, `project_path`, `noteable_type`, `target_iid` and `action` (see [GitLab](adapters.md#gitlab)), the Basecamp 4 adapter `kind`, `project_id` and `recording_type` (see [Basecamp 4](adapters.md#basecamp-4)); the other shipped adapters declare no attributes, so their routes can only use `eventType`.

**Result on the event.** A matching route sets the event to `routed`, stores the route's id (a UUID string, no foreign key) in the event's `route` and `rule` in its `routeOrigin`; the id stays when the route is renamed or deleted. Without a match the event is `ignored` with `no_route`, or, on an endpoint with a classifier agent, goes to the [classifier fallback](classifier.md), which may route it to any active route of the endpoint by name (`routeOrigin` `classifier`). A `routed` event then goes to its [process start](process-start.md), which reads the route again by this id: a route deleted in between ends the event `failed` with `route_missing`, and a changed route starts with its current definition key, agent and variables.

Example:

```bash
curl --request POST "https://app.example.com/api/admin/webhook_routes" \
    --header "Authorization: Bearer ${TOKEN}" \
    --header "Content-Type: application/ld+json" \
    --data '{"endpoint": "/api/admin/webhook_endpoints/<endpoint-uuid>", "name": "mention", "eventType": "acme.comment", "filters": {"project_id": 42}, "processDefinitionKey": "answer-mention", "variables": {"language": "en"}, "priority": 10}'
```

The console twins are listed under [Console commands](console-commands.md).

## Events

`/api/admin/webhook_events` (GET collection, GET), permission `webhook:event:read`, read-only, newest first, filters `endpoint`, `status`, `type` and `dedupeKey`. Two more operations with permissions of their own: `GET /api/admin/webhook_events/{id}/payload` ([Payload of one event](#payload-of-one-event)) and `POST /api/admin/webhook_events/prune` ([Retention](retention.md)).

| Field | Meaning |
| --- | --- |
| `id` | CloudEvents `id`, a UUID v7 assigned on receipt |
| `endpoint` | the endpoint: its IRI in the item response; in the list, when the application enables `relation_labels` of `dmstr/api-platform-utils-bundle`, `{"@id": "<IRI>", "slug": "<slug>"}` (the slug is the endpoint's label property) |
| `source` | CloudEvents `source`: `/webhook/<slug>` of the endpoint at receipt |
| `type` | CloudEvents `type`, as the adapter names it (e.g. `webhook.passthrough`, see [Adapters](adapters.md#adapters)) |
| `time` | CloudEvents `time`: when the event happened according to the source (a `WebhookRemoteEvent` of the adapter), null if the source does not say |
| `status` | see [Statuses and life cycle](architecture.md#statuses-and-life-cycle) |
| `reason` | why the event has its status: an [ignore reason](intake.md#filters-and-reasons), a [reason category](process-start.md#reason-categories) of a failed process start, an [answer reason category](answer-worker.md#answer-reason-categories) of a failed answer, `handler_exception: <exception class>`, or the reason a delivery handler gave |
| `dedupeKey` | the idempotency key, unique per endpoint: the id of the adapter's event, or its SHA-256 hex when it is longer than 255 characters |
| `route` | the id of the route that matched or that the classifier chose (`routed`); no foreign key, kept when the route is renamed or deleted |
| `routeOrigin` | who chose `route`: `rule` (a route rule matched) or `classifier` (the [classifier fallback](classifier.md)); null without a route, and for events routed before 0.7.0 (no backfill) |
| `classifyClaimedAt` | when a classification attempt last claimed the `classifying` event; null while none did; kept as a trace after the classification |
| `processInstanceId` | the id of the process instance the [process start](process-start.md) started or found (`started`) |
| `startClaimedAt` | when a start attempt last claimed the routed event; null while none did |
| `answerClaimedAt` | when an attempt of the [answer worker](answer-worker.md) last claimed the started event; null while none holds it |
| `answerAttempts` | how many answer attempts (and the error answer) claimed the started event; 0 while none did |
| `projectKind`, `projectId` | the project reference of the event context, e.g. `project` and its id; null without one |
| `targetKind`, `targetId` | the object the event is about, e.g. `merge_request`, `issue` or `recording` and its id in the source; null without one |
| `noteKind`, `noteId` | the triggering note or comment; null without one |
| `discussionKind`, `discussionId` | the thread the note belongs to; null without one |
| `replyReference` | the reference of the note the [answer worker](answer-worker.md) posted, the answer (`completed`) or the error answer (`failed`); for GitLab the note id; null while none was posted |
| `error` | the [answer reason category](answer-worker.md#answer-reason-categories) of an answer path that gave up: written while the event is still `started` and the error answer is due, kept when it ends `failed`, cleared when an answer is recorded |
| `receivedAt` | when the delivery was accepted |
| `attributes` | item response only, never in the list: the filter attributes the adapter reported for the event (name to string, integer or boolean, see [Event context](adapters.md#event-context)); null in the mode `handler`, when the adapter reported none, and for events stored before 0.7.0 |

The raw payload is stored but is in no serialization group: neither the list nor the item response contains it, neither do `webhook:event:list` and `webhook:event:show`, and the OpenAPI schema of `WebhookEvent` has no payload field. Only the [payload operation](#payload-of-one-event) and its console twin deliver it.

The filter attributes are written once, with the insert by the intake of an endpoint in the mode `process` (also for an event a filter ignores), and never updated; the [classifier fallback](classifier.md) reads them for its user message. They are identifiers and values of the source, never the note text, but they may contain personal data of the source (e.g. a project path that holds a user name), so they are shown only in the item response, to holders of `webhook:event:read`, and are deleted with the event.

The references are written once, with the insert by the intake, from the event context of the adapter (see [Event context](adapters.md#event-context)): identifiers only, never a text of the source object, and only where kind and id fit their columns (50 and 255 characters). Events stored before 0.4.0 have none.

### Payload of one event

`GET /api/admin/webhook_events/{id}/payload`, operation `webhook_event_payload`, permission `webhook:event:read_payload`, returns the raw request body of one delivery as it was received:

```json
{"id": "<event uuid>", "payload": "<the raw body as one string>"}
```

- **A string, not decoded.** `payload` is the body as received (up to 1 MiB), whatever its format; a JSON body comes back as a JSON string, not as an object. The response has only `id` and `payload` (`Dmstr\Webhook\Dto\WebhookEventPayload`, besides the JSON-LD keys), no other field of the event.
- **Its own permission.** The operation has its own security, which replaces the resource's: a caller with `webhook:event:read` only gets 403, an anonymous one 401. The check runs before anything is read, so such a caller gets the same answer for an unknown id and learns nothing about which events exist.
- **Not found.** An unknown id or one that is no UUID answers 404 with the fixed message `Webhook event not found.`; no error carries payload text.
- **The console twin** `webhook:event:payload <id>` prints the raw payload alone and unformatted to stdout, so it can be piped (e.g. into `jq`); an unknown or invalid id is an error on stderr without payload text, exit code 1. Like every console twin it checks no permission: the console is the explicit opt-in of an operator.

The payload is untrusted text of the source and holds everything it sent (note bodies, names, e-mail addresses). Grant `webhook:event:read_payload` to those who may read that, and do not offer the operation to a language model as a tool.

See also: [intake.md](intake.md), [permissions.md](permissions.md), [console-commands.md](console-commands.md), [architecture.md](architecture.md)
