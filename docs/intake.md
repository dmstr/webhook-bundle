<!-- file generated with AI assistance: Claude Code - 2026-12-14 22:41:34 UTC -->

# Intake

[Documentation index](README.md) · [Package README](../README.md)

## Request and checks

`POST /webhook/{slug}/{secret}`, route name `dmstr_webhook_intake`, where the `secret` segment is optional and used only by the path strategy (sources that cannot send a header). The `secret` segment takes the rest of the path, so every `POST /webhook/<slug>/<anything>` reaches the intake. Two request shapes never reach it:

- Other methods than `POST` get the router's 405 (the application's error response, not the JSON below), before the firewall runs.
- `POST /webhook/<slug>/` with an empty trailing segment matches no route and gets the router's 404.

The checks run in this order; every rejection stores no event:

| Step | Rejection |
| --- | --- |
| 1. The slug is known, the endpoint active and its source adapter enabled | 404, identical for an unknown slug, an inactive endpoint and a source that is not enabled |
| 2. The sender address (from the trusted proxy chain, see [Trusted proxies](logging-and-proxies.md#trusted-proxies)) is inside a non-empty `ipAllowlist` | 403 |
| 3. The body is within the endpoint's body cap (the declared `Content-Length` first, then the body read) | 413 |
| 4. The delivery is within the endpoint's rate limit (sliding window per minute, per endpoint) | 429 with `Retry-After` (seconds) |
| 5. The request shape fits the adapter's verification strategy and the adapter verifies the delivery (token, path secret, signature) | 401 |

Step 5 also rejects a `secret` path segment on an endpoint whose adapter does not use the path strategy, and a request without the segment on one that does, both with 401.

Every rejection answers its status code with the JSON body `{"status":"rejected","reason":"<reason>"}`, where `<reason>` is `unknown_endpoint` (404), `ip_not_allowed` (403), `body_too_large` (413), `rate_limited` (429) or `verification_failed` (401).

A verified delivery is answered `202 Accepted` with `{"status":"accepted"}`, whatever happens to its events: stored, duplicate, ignored by a filter or routed. Each event is stored once per (endpoint, dedupe key) as long as it is kept; a duplicate gets the same answer and stores nothing (after a [prune](retention.md) deleted the event, the same delivery is a new event). This also holds for two identical deliveries arriving at the same time (unique index on `endpoint_id` and `dedupe_key`; a unique violation counts as a duplicate). An adapter that returns no event (null) gets the same answer too, so the response never tells a sender anything about earlier deliveries or about the filters. What happens to each event after the verification depends on the [endpoint mode](#endpoint-modes); the request path does the lookup, the verification, the filters, the rate limit per actor and the routing, with at most two writes per event (see [Statuses and life cycle](architecture.md#statuses-and-life-cycle)) and, for an event that became `routed`, the dispatch of one message for its [process start](process-start.md); no other I/O, and no call to the process engine. New events of an endpoint in the mode `handler` are passed to the [delivery handlers](delivery-handlers.md) after the response.

**Rate limit before verification.** The endpoint's limit is consumed after the IP allowlist and the body cap but before the verification, so a party that knows the slug and passes the IP allowlist can use up the budget with unverified requests and delay genuine deliveries with 429 (some senders disable a hook after repeated 4xx answers). This is a decided trade-off of the fixed check order. The mitigation is the IP allowlist, because the requests it rejects never reach the limiter: set it wherever the source publishes its sender addresses. The [rate limit per actor](#rate-limit-per-actor) is a second, separate limit that never rejects a delivery.

**Body cap.** The cap of an endpoint can only lower the bundle's maximum of 1 MiB (`WebhookBundle::MAX_BODY_CAP`), never raise it.

## Endpoint modes

Every endpoint has a mode, `process` or `handler` (`Dmstr\Webhook\Model\EndpointMode`). The mode is mandatory: there is no default, and creating an endpoint without it fails with 422 in the admin API and in `webhook:endpoint:create`. Change it with `PATCH /api/admin/webhook_endpoints/{id}` and the body `{"mode": "handler"}` (`application/merge-patch+json`) or with `webhook:endpoint:update <endpoint> --mode=handler`; the change is audited like every endpoint field and applies to the next delivery.

Both modes share the checks of the [intake](#request-and-checks) (404, 403, 413, 429, 401) and answer every verified delivery with the same `202`. After the verification, each event the adapter returns goes through these steps:

**Mode `process`**: the bundle decides.

1. The [filters](#filters-and-reasons) run in their fixed order. If one applies, the event is inserted directly as `ignored` with its reason (one write), and nothing else happens.
2. Otherwise the event is inserted as `received`. A duplicate (same endpoint and dedupe key) writes nothing and stops here.
3. The [rate limit per actor](#rate-limit-per-actor) counts the event. Over the budget, the event becomes `ignored` with `actor_rate_limited`.
4. The [routes](resources.md#routes) of the endpoint are matched. The first matching route makes the event `routed` with the route's id in `route` and `routeOrigin` `rule`; without a match it becomes `ignored` with `no_route`, unless the endpoint names a classifier agent and a classifier is available: then the [classifier fallback](classifier.md) consumes the endpoint's classifier budget and the event becomes `classifying` (or `ignored` with `classifier_rate_limited` over the budget).
5. Steps 3 and 4 end in one conditional update, so an event is written at most twice. Nothing of this mode reaches a delivery handler.
6. An event that became `routed` is queued for its [process start](process-start.md): one message with the event id on the transport `webhook`. The request makes no call to the process engine; a worker starts the route's process and sets the event to `started` or `failed`. An event that became `classifying` is queued for its classification the same way: one message with the event id, and no model call in the request; a worker asks the classifier agent and routes or ignores the event.

**Mode `handler`**: the application decides.

1. Only the filter on the endpoint's own identity runs: an event whose actor id equals the endpoint's `actorId` is inserted as `ignored` with `own_actor` (one write) and is not handed over.
2. Otherwise the event is inserted as `received` (one write). A duplicate writes nothing and is not handed over again.
3. After the response, the new event goes to every [delivery handler](delivery-handlers.md) of the application, once, with the payload unchanged. The handlers set its terminal status (`handled`, `ignored` or `failed`). No other filter, no rate limit per actor, no routing and no classifier apply; routes and the `classifierAgent` of such an endpoint are stored but never consulted, and its events store no filter attributes.

Which mode fits: the mode `process` needs an adapter that reports who caused an event (an actor), because the allowlist allows no event without one (see [Filters and reasons](#filters-and-reasons)). A source whose adapter reports no actor, which includes the shipped adapters `passthrough`, `passthrough_path` and `standard_webhooks`, is in practice only usable in the mode `handler`; the shipped adapters [GitLab](adapters.md#gitlab) and [Basecamp 4](adapters.md#basecamp-4) report an actor and work in both modes (for Basecamp 4 mind the missing mention fact in the mode `process`).

## Filters and reasons

The filters decide, per event and without I/O, whether the intake ignores it. They read the source-neutral context the adapter reports (actor, facts; see [Writing an own adapter](adapters.md#writing-an-own-adapter)). They run in this fixed order, and when several apply, the first one is the reason stored in the event's `reason` (`Dmstr\Webhook\Model\IgnoreReason`; the values never change):

| Order | Reason | The event is ignored when | Mode |
| --- | --- | --- | --- |
| 1 | `own_actor` | its actor id equals the endpoint's `actorId` (both set) | `process` and `handler` |
| 2 | `system_generated` | the fact "system generated" is yes (the source generated the event itself) | `process` |
| 3 | `edit` | the fact "edit" is yes (the event is the edit of something that existed before) | `process` |
| 4 | `not_mentioned` | the fact "mentions the endpoint" is no | `process` |
| 5 | `confidential` | the fact "confidential or internal" is yes | `process` |
| 6 | `actor_not_allowed` | the actor id is not in `allowedActorIds`, or the event has no actor | `process` |
| 7 | `actor_rate_limited` | the actor used up its budget at the endpoint, see [Rate limit per actor](#rate-limit-per-actor) | `process` |
| 8 | `no_route` | no active route of the endpoint matches, see [Routes](resources.md#routes), and the [classifier fallback](classifier.md) does not take over | `process` |

Reasons 1 to 6 are decided before the event is stored, so a filtered event is inserted once with its final status `ignored`. Reasons 7 and 8 come after the insert of a new event, in one conditional update.

The [classifier fallback](classifier.md) has seven reasons of its own for an event no route rule matched on an endpoint with a classifier agent (mode `process` only): `classifier_rate_limited` (set by the intake instead of `classifying`), `classifier_no_route`, `classifier_unknown_route`, `classifier_invalid_answer`, `classifier_unavailable`, `classifier_failed` and `classifier_expired` (set by the classifier worker, its failure listener and the catch-up), see [Reasons of the classifier](classifier.md#reasons-of-the-classifier).

- **Unknown facts are neutral.** Each fact is yes, no or unknown (`Dmstr\Webhook\Model\Fact`), and an unknown fact never triggers its filter. A source that cannot tell whether an event is an edit, for example, never gets `edit`.
- **The allowlist allows only the listed ids.** An empty `allowedActorIds` allows nobody, so a new endpoint in the mode `process` ignores every event with `actor_not_allowed` until actors are added. An event without actor is never on the allowlist. A source whose adapter reports no actor therefore ends every event `ignored` with `actor_not_allowed` in the mode `process` and is in practice only usable in the mode `handler`; creating such an endpoint is not rejected.
- **Actors are compared by id.** The ids are strings compared exactly (`===`), never display names, so a renamed actor keeps its place on the allowlist and a reused name gains nothing. Put the source's stable account ids into `allowedActorIds` and `actorId`, not usernames.
- **Passing.** An event that passes filters 1 to 6 is stored as `received` and goes on to the rate limit per actor and the routing.

Every `ignored`, `routed` or `classifying` decision of the intake writes one `info` line on the log channel `webhook` (see [Audit and logging](logging-and-proxies.md#audit-and-logging)).

## Rate limit per actor

In the mode `process`, each pair of endpoint and actor has its own budget: `actorRateLimit` events (default 20, 1 to 10000) within a sliding hour. It is a second limit next to the endpoint's `rateLimit` (deliveries per minute, 429), with its own limiter id (`dmstr_webhook_actor`) on the same storage (the cache pool `cache.rate_limiter`) and the same lock factory. A changed `actorRateLimit` applies to the next event.

- **What consumes budget:** only a new event that passed all filters (reasons 1 to 6). Duplicates, filtered events and events of endpoints in the mode `handler` consume nothing.
- **Over the budget**, the event is stored as `ignored` with `actor_rate_limited`. The delivery is still answered `202`; nothing is retried, and the sender is not told.
- **Counted before routing.** The budget is consumed before the routes are matched, so an event that matches no route has used budget as well, and so has every event that reaches the [classifier fallback](classifier.md), which has a separate budget per endpoint on top ([Classifier rate limit](classifier.md#classifier-rate-limit)). An endpoint in the mode `process` without a matching route (no routes, all routes inactive, or a rule that never matches) burns the budget of its allowed actors while nothing is started. Recognise it by events `ignored` with the reason `no_route` (`webhook:event:list --endpoint=<endpoint> --status=ignored`, or the filter `status=ignored` of `/api/admin/webhook_events`), followed by `actor_rate_limited` once the budget is used up.

See also: [resources.md](resources.md), [adapters.md](adapters.md), [process-start.md](process-start.md), [delivery-handlers.md](delivery-handlers.md), [logging-and-proxies.md](logging-and-proxies.md)
