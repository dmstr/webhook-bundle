<!-- file generated with AI assistance: Claude Code - 2026-12-14 22:41:34 UTC -->

# Console commands

[Documentation index](README.md) · [Package README](../README.md)

Console twins of the admin API, with the same validation and the same secret semantics. The secret is never printed: the output shows `********` and `secretChangedAt`. The payload of an event is printed only by `webhook:event:payload`; `webhook:event:list` and `webhook:event:show` never show it.

| Command | Twin of |
| --- | --- |
| `webhook:endpoint:list [--source-type=<type>] [--active=true\|false] [--limit=50]` | `GET /api/admin/webhook_endpoints` |
| `webhook:endpoint:show <endpoint>` | `GET /api/admin/webhook_endpoints/{id}` |
| `webhook:endpoint:create <slug> --mode=process\|handler [options]` | `POST /api/admin/webhook_endpoints` |
| `webhook:endpoint:update <endpoint> [--slug=<new>] [options]` | `PATCH /api/admin/webhook_endpoints/{id}` |
| `webhook:endpoint:delete <endpoint> [--force]` | `DELETE /api/admin/webhook_endpoints/{id}` |
| `webhook:route:list [--endpoint=<endpoint>] [--name=<name>] [--event-type=<type>] [--active=true\|false] [--limit=50]` | `GET /api/admin/webhook_routes` |
| `webhook:route:show <route> [--endpoint=<endpoint>]` | `GET /api/admin/webhook_routes/{id}` |
| `webhook:route:create <name> --endpoint=<endpoint> --process-definition-key=<key> [options]` | `POST /api/admin/webhook_routes` |
| `webhook:route:update <route> [--endpoint=<endpoint>] [--name=<new>] [options]` | `PATCH /api/admin/webhook_routes/{id}` |
| `webhook:route:delete <route> [--endpoint=<endpoint>] [--force]` | `DELETE /api/admin/webhook_routes/{id}` |
| `webhook:event:list [--endpoint=<endpoint>] [--status=<status>] [--type=<type>] [--dedupe-key=<key>] [--limit=50]` | `GET /api/admin/webhook_events` |
| `webhook:event:show <id>` | `GET /api/admin/webhook_events/{id}` |
| `webhook:event:payload <id>` | `GET /api/admin/webhook_events/{id}/payload`, see [Payload of one event](resources.md#payload-of-one-event) |
| `webhook:event:prune [--days=N] [--dry-run] [--async]` | `POST /api/admin/webhook_events/prune`, see [Prune command](retention.md#prune-command) |
| `webhook:deliver <slug> <file> [--header="Name: Value"]... [--secret=<path secret>] [--ip=<address>]` | `POST /webhook/{slug}[/{secret}]` |
| `webhook:process:deploy [--endpoint=<endpoint>]` | no API twin; deploys the [answer process](process-start.md#answer-process) |
| `webhook:process:catch-up [--limit=100] [--dry-run]` | no API twin; runs the [catch-up](process-start.md#catch-up) |

`<endpoint>` is a slug or a full UUID. The `webhook:*` options have no shortcuts that collide with the global options of the console application (`-h`, `-q`, `-v`, `-V`, `-n`, `-e`): `--endpoint` is long-only everywhere, because `-e` is `--env`; the remaining shortcuts are `-l` for `--limit` of the list commands and of `webhook:process:catch-up`, and `-f` for `--force` of `webhook:endpoint:delete` and `webhook:route:delete`.

## Endpoint commands

The options of create and update are the endpoint fields: `--source-type`, `--mode=process|handler`, `--secret=<value>` or `--ask-secret` (hidden prompt; prefer it, because an option value lands in the shell history and the process list), `--active=true|false`, `--actor-id`, `--actor-handle`, `--allowed-actor-ids=<csv>`, `--actor-rate-limit`, `--ip-allowlist=<csv>`, `--flowable-connection` and `--reply-connection` (UUID, IRI or name of a connection), `--classifier-agent` (empty clears), `--classifier-rate-limit`, `--body-cap` and `--rate-limit`. `webhook:endpoint:show` prints every field, `classifierAgent` and `classifierRateLimit` included.

- `--mode` has no default: `webhook:endpoint:create` without it fails validation, as a POST without `mode` does. Scripts that create endpoints must pass it.
- Update changes only the options given. An empty value clears an optional field (`--ip-allowlist=` removes the filter), `default` or an empty value resets `--body-cap` and `--rate-limit` to the bundle defaults, and `none` or an empty value clears a connection.
- The mask `********` as `--secret` keeps the stored secret, an empty `--secret=` is rejected like `null` through the API, and a rotation reports the new `secretChangedAt`.
- A rejected create or update writes nothing and prints the violations with their property paths, as the API answers 422.
- Delete asks for confirmation unless `--force` is given, and reports how many events go with the endpoint; its routes are deleted with it.

```bash
php bin/console webhook:endpoint:create ci-builds --mode=handler --ask-secret --ip-allowlist=192.0.2.0/24 --rate-limit=30
php bin/console webhook:endpoint:update ci-builds --ask-secret
php bin/console webhook:endpoint:update ci-builds --mode=process --allowed-actor-ids=4711,4712 --actor-rate-limit=10
php bin/console webhook:event:list --endpoint=ci-builds --status=ignored
php bin/console webhook:event:list --status=classifying
```

`webhook:event:list` takes every status for `--status`, `classifying` included. `webhook:event:show <id>` prints the event without the payload, among its rows `routeOrigin` (`rule`, `classifier` or `-`) and `attributes` (the stored filter attributes as one JSON object, or `-`).

## Route commands

A route is addressed by its full UUID, or by its name together with `--endpoint=<slug or UUID>` (the name is unique per endpoint only). With a UUID and `--endpoint`, the route must belong to that endpoint. The options of create and update are the route fields: `--event-type` (empty: any type), `--filter=<name>=<value>` and `--variable=<name>=<value>` (one option per entry), `--process-definition-key`, `--agent` (empty clears), `--priority` and `--active=true|false`; update also takes `--name`.

- Create needs `--endpoint` and `--process-definition-key`; left-out options take the defaults (any event type, no filters, no variables, no agent, priority 0, active). The endpoint cannot be changed later; on update `--endpoint` only addresses the route by name.
- Update changes only the options given. The `--filter` and `--variable` options given replace the whole map, as `filters` and `variables` in a PATCH do; a single empty value (`--filter=`, `--variable=`) clears it.
- A route is validated like a POST or PATCH through the admin API before anything is written, including the check of the filters against the adapter's declared attributes; a rejected write prints the violations and writes nothing.
- Show and the output of create and update print the maps in the notation of the options, `name=<JSON value>`, so a printed entry can be passed back unchanged.
- Delete asks for confirmation unless `--force` is given. Events that name the route keep its id.

Typing of `--filter` and `--variable` values: the value is read as JSON when it is a JSON string, integer or boolean, and taken as a plain string otherwise. `confidential=true` is the boolean true, `project_id=42` the integer 42, `project_id='"42"'` the string "42", `flag='"true"'` the string "true", and `object_kind=comment` the string "comment" (not JSON, so taken as is). Quote a value as JSON to make it a string (mind the shell: `--filter 'ref="42"'`). `null`, numbers with a fraction or exponent, arrays and objects are rejected. Since route filters compare strictly, the kind must match the adapter's declaration: an integer attribute needs `project_id=42`, not `project_id='"42"'`.

```bash
php bin/console webhook:route:create mention --endpoint=acme --event-type=acme.comment --filter project_id=42 --process-definition-key=answer-mention --variable language=en --priority=10
php bin/console webhook:route:list --endpoint=acme
php bin/console webhook:route:update mention --endpoint=acme --active=false
php bin/console webhook:route:update 0193a5c4-7e2b-7c1d-9f3e-2a4b6c8d0e1f --priority=-10 --filter=
php bin/console webhook:route:delete mention --endpoint=acme --force
```

## Delivery twin

`webhook:deliver` is the twin of the intake: it runs the raw body in `<file>` through the same checks, filters, rate limits, routing, log lines and storage as the HTTP route, prints the status code and the response body (`202 {"status":"accepted"}`), then one line per event of an accepted delivery, and then hands the new events over like the HTTP path, only for an endpoint in the mode `handler`.

- `<file>` is the path of the raw request body, or `-` to read it from stdin.
- `--header="Name: Value"` sets one request header and is repeatable; `X-Forwarded-*` and `Forwarded` headers given this way are dropped, so the sender address never comes from a header.
- `--secret` is the secret path segment (path strategy only), `--ip` the sender address checked against the IP allowlist (default `127.0.0.1`).
- Per event it prints `event <id> <type> <status>` with ` reason=<reason>` for an ignored event or ` route=<route id>` for a routed one (a `classifying` event has neither), or `duplicate <type> (stored before, nothing written)`.
- For an endpoint in the mode `handler` it ends with `Handed over to the delivery handlers: <n> event(s).`; for the mode `process` with `Endpoint mode "process": nothing is handed over to the delivery handlers.` A routed event is queued for its [process start](process-start.md) and a `classifying` event for its [classification](classifier.md) on the transport `webhook`, as by the HTTP route.
- Exit code `0` when the delivery is accepted (also a duplicate or an ignored event), `1` when it is rejected (404, 403, 413, 429, 401), `2` for invalid input (unreadable file, an `--ip` that is no IPv4 or IPv6 address, a `--header` without `Name: Value`).

```bash
php bin/console webhook:deliver ci-builds ./payload.json --header="X-Webhook-Token: ${WEBHOOK_SECRET}"
echo '{"build": 42}' | php bin/console webhook:deliver ci-builds - --header="X-Webhook-Token: ${WEBHOOK_SECRET}" --ip=192.0.2.10
```

Like `--secret=<value>`, a `--header` value with a token lands in the shell history and the process list; use it for tests and diagnosis.

## Process commands

`webhook:process:deploy` deploys the [answer process](process-start.md#answer-process) through the [engine port](process-start.md#engine-port) to Flowable connections, each connection once. Without options, the targets are the distinct `flowableConnection`s of the active endpoints in the mode `process`; such endpoints without a connection are named in a warning and skipped. With `--endpoint=<slug or UUID>`, the target is the connection of that one endpoint, whatever its mode; without a connection that target fails with `connection_missing`. It is idempotent: where the latest definition of `webhookAnswer` already has the same content, the result is `unchanged` and no new definition version is created, so it can run in every deployment.

```console
$ php bin/console webhook:process:deploy
Process definition webhookAnswer (webhook-answer.bpmn20.xml):
 ---------------------------------------------------------- ------------- ---------- ------------ ------------------------- ---------
  Connection                                                 Endpoints     Result     Deployment   Definition                Version
 ---------------------------------------------------------- ------------- ---------- ------------ ------------------------- ---------
  flowable-main (0193a5c4-7e2b-7c1d-9f3e-2a4b6c8d0e1f)       acme, docs    deployed   12501        webhookAnswer:1:12504     1
 ---------------------------------------------------------- ------------- ---------- ------------ ------------------------- ---------

 [OK] 1 target(s): 1 deployed, 0 unchanged, 0 failed.
```

- One row per connection with the endpoints that use it and the result `deployed`, `unchanged` or `failed: <reason category>`; a failed target does not stop the others. The output names only the category, never text of the engine or a secret.
- Exit code `0` when every target was deployed or unchanged, and when there is no target at all (a note says so, so a deployment pipeline of an installation without process endpoints does not fail); `1` when a target failed, the endpoint of `--endpoint` does not exist or the BPMN resource cannot be read.

`webhook:process:catch-up` runs the [catch-up](process-start.md#catch-up) once: it starts the routed events without process instance in the configured window whose claim is empty or expired, oldest first, through the starter and not through the transport, and then catches up the classification (re-dispatch and expiry of `classifying` events). `--limit` (`-l`, default 100) caps the number of events of each selection; `--dry-run` lists the events a run would start and claims, starts, dispatches and expires nothing.

```console
$ php bin/console webhook:process:catch-up
Routed events without process instance, received 300 to 86400 seconds ago:
Classifying events: 1 dispatched again to the classifier, 0 not dispatched (left for the next run), 0 expired.
 -------------------------------------- -----------------------------
  Event                                  Result
 -------------------------------------- -----------------------------
  0193a5c4-8a10-7d2e-b1c3-5f6a7b8c9d01   started
  0193a5c4-9b21-7e3f-a2d4-6e7f8a9b0c12   retrying: engine_unreachable
 -------------------------------------- -----------------------------

 [WARNING] 2 event(s): 1 started, 0 found existing, 0 nothing to do, 0 claim lost, 0 not recorded, 0 failed, 1 left for the next run.
```

- The line `Classifying events: …` follows the header in every run that is not a dry run; without a classifier in the container it reads `Classifying events: none dispatched again (no classifier available), 0 not dispatched (left for the next run), <n> expired.` Its counts do not change the exit code.
- The result per event is a start outcome (`started`, `found_existing`, `nothing_to_do`, `claim_lost`, `not_recorded`), `failed: <category>` when the event was set to `failed`, or `retrying: <category>` when it stays `routed` for the next run.
- Exit code `0` when no event was set to `failed`, also when some stay `routed` after a retryable failure (a warning names the count; a schedule should not alarm on every run while the engine is down) and when there is nothing to catch up; `1` when an event was set to `failed` (an operator has to fix its connection, route or definition; the event is not selected again, so a schedule alarms once per event) or `--limit` is not a positive integer.

See also: [resources.md](resources.md), [retention.md](retention.md), [process-start.md](process-start.md)
