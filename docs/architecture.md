<!-- file generated with AI assistance: Claude Code - 2026-12-14 22:42:39 UTC -->

# Architecture

[Documentation index](README.md) · [Package README](../README.md)

The bundle has one synchronous path, the intake in the webhook request, and four asynchronous ones that run in workers of the application: the process start and the classification on the Messenger transport `webhook`, the answer worker in the external worker runner of `dmstr/flowable-bundle`, and the retention wherever the application routes its message. The process start and the classification each receive one message that carries only the event id of a `webhook_event` row; the answer worker is reached through the engine's external tasks, and the retention message carries only the number of days.

## Request flow

```mermaid
flowchart TD
    sender[Source: GitLab, Basecamp 4, any sender] -->|POST /webhook/slug| checks[Intake checks: endpoint, IP allowlist, body cap, rate limit, adapter verification]
    checks -->|rejected: 404, 403, 413, 429, 401| reject[No event stored]
    checks -->|verified: 202| store[Event stored once per endpoint and dedupe key]
    store --> mode{Endpoint mode}
    mode -->|handler| handoff[Delivery handlers of the application, after the response]
    mode -->|process| filters[Filters and rate limit per actor]
    filters -->|filtered| ignored[ignored with reason]
    filters --> routes{Route rule matches?}
    routes -->|yes| routed[routed]
    routes -->|no, endpoint without classifier| ignored
    routes -->|no, classifier agent set| classifying[classifying]
    classifying -->|ClassifyEvent on transport webhook| classifier[Classifier worker asks the agent]
    classifier -->|route chosen| routed
    classifier -->|no route, invalid, unavailable| ignored
    routed -->|StartProcess on transport webhook| start[Process start in the engine]
    start --> started[started]
    start -->|unrecoverable or retries exhausted| failed[failed]
    started -->|answer process, external worker| answer[Answer worker: agent run, sanitized reply]
    answer --> completed[completed]
    answer -->|gave up, error answer| failed
```

The request never calls the process engine or a model: it stores, decides and dispatches. The [catch-up](process-start.md#catch-up) covers messages that were never dispatched or got lost.

## Asynchronous parts

| Part | Entry point | Runs in | Gives up through |
| --- | --- | --- | --- |
| Hand-off of the mode `handler` | `DeliveryHandOff` on `kernel.terminate`, after the response; `webhook:deliver` after its output | the PHP process of the request | an `error` line and the status `failed` per throwing handler; nothing is retried |
| [Process start](process-start.md) | message `Dmstr\Webhook\Process\Start\StartProcess`, handler `StartProcessHandler` | worker of the transport `webhook` | `ProcessStartFailureListener` (`WorkerMessageFailedEvent`): `routed` to `failed` |
| [Classifier fallback](classifier.md) | message `Dmstr\Webhook\Classifier\ClassifyEvent`, handler `ClassifyEventHandler` | worker of the transport `webhook` | `ClassificationFailureListener` (`WorkerMessageFailedEvent`): `classifying` to `ignored` with `classifier_failed` |
| Catch-up | `ProcessStartCatchUp::run()`, command `webhook:process:catch-up` | the application's schedule or cron | per event: unrecoverable categories end `failed` |
| [Answer worker](answer-worker.md) | `AnswerHandler` (topic `webhook-answer`), `ErrorAnswerHandler` (topic `webhook-error-answer`) | `flowable:external-worker:run` of `dmstr/flowable-bundle` | the BPMN error `WEBHOOK_ANSWER_FAILED`, then the error answer: `started` to `failed` |
| [Retention](retention.md) | message `Dmstr\Webhook\Retention\PruneWebhookEvents`, handler `PruneWebhookEventsHandler`; command `webhook:event:prune`; `POST /api/admin/webhook_events/prune` | where the application routes the message, the console or the request | an exception that names no event |

Every write after the insert is one conditional update from the expected status, and the start, the classification and the answer claim the event with a lease first (`start_claimed_at`, `classify_claimed_at`, `answer_claimed_at`), so late, duplicate and concurrent messages are harmless.

## Decided at compile time

| Pass or check | Decides |
| --- | --- |
| `RemoveDisabledAdaptersPass` | removes the services tagged `dmstr_webhook.adapter` whose source is not enabled under `dmstr_webhook.adapters` |
| `RemoveReplyClientsWithoutTransportPass` | removes the GitLab reply client when its HTTP transport `dmstr_webhook.reply_http_client` resolves to no service (no `http_client` and no own definition) |
| `ResolveClassifierPass` | keeps the classifier worker only when `Dmstr\Webhook\Classifier\Agent\ClassifierAgentInterface` resolves (the application's service, or the Neuron classifier of `dmstr/neuron-ai-bundle`) |
| `ResolveAnswerWorkerPass` | keeps the answer handlers only when `Dmstr\Webhook\Answer\Agent\AnswerAgentInterface` resolves and at least one service is tagged `dmstr_webhook.answer_reply_port` |
| `kernel.bundles` names `Dmstr\Flowable\FlowableBundle` | the engine port `ProcessEngineInterface` is `FlowableProcessEngine`, otherwise `MissingProcessEngine` (every start fails with `engine_port_missing`) |
| `Gitlab\Client` exists and the adapter `gitlab` is enabled | the GitLab reply client and `GitlabAnswerReplyPort` are registered |

Other listeners: `DedupeKeyCollationListener` (Doctrine `postGenerateSchema`) gives `dedupe_key` its binary collation on MySQL, and `WebhookSecretRedactionProcessor` (`#[AsMonologProcessor]`) masks secrets in every log record.

## Statuses and life cycle

| Status | Meaning | Set by |
| --- | --- | --- |
| `received` | stored and not decided yet | the intake |
| `classifying` | no route rule matched, the endpoint's classifier decides; not terminal | the intake, mode `process`, see [Classifier fallback](classifier.md) |
| `ignored` | passed over, with a reason | the intake (filters, rate limit per actor, no route, classifier rate limit), the classifier worker, its failure listener and the catch-up (the classifier reasons), or a delivery handler |
| `routed` | a route matched or the classifier chose one; `route` holds its id, `routeOrigin` says which | the intake (`rule`) or the classifier worker (`classifier`), mode `process` |
| `handled` | a delivery handler of the application processed the event | the application, mode `handler` |
| `started` | a process instance runs (or ran) for the routed event; `processInstanceId` holds its id | the [process start](process-start.md), mode `process` |
| `completed` | the answer was posted; `replyReference` holds its reference | the [answer worker](answer-worker.md), mode `process` |
| `failed` | processing failed, with a reason | a delivery handler, the bundle when a handler throws, the process start with a [reason category](process-start.md#reason-categories), or the answer worker with an [answer reason category](answer-worker.md#answer-reason-categories) |

Life cycle per mode and the number of writes to `webhook_event` per event:

| Case | Status after the intake | Writes by the intake |
| --- | --- | --- |
| rejected delivery (404, 403, 413, 429, 401) | no event | 0 |
| duplicate (either mode) | the earlier event is unchanged | 0 |
| filtered by reasons 1 to 6 (in the mode `handler` only `own_actor`) | `ignored` with the reason | 1 (insert with the final status) |
| mode `process`, over the rate limit per actor or no matching route | `received`, then `ignored` with `actor_rate_limited` or `no_route` | 2 (insert, one conditional update) |
| mode `process`, no matching route, endpoint with a classifier agent and a classifier available | `received`, then `classifying`, or `ignored` with `classifier_rate_limited` | 2 (insert, one conditional update); the classifier worker then writes the claim, a release or the result (`routed` or `ignored`), and its failure listener or the catch-up `ignored`, each one conditional update from `classifying` |
| mode `process`, matching route | `received`, then `routed` with the route id | 2 (insert, one conditional update); the process start in the worker then writes the claim and `started` or `failed`, and the answer worker per attempt the claim, a release or the record (`completed`), and the error answer `failed`, each one conditional update |
| mode `handler`, new event | `received`, then `handled`, `ignored` or `failed` by the application | 1 (insert); the terminal status is one more conditional update by the application, or by the bundle when a handler throws |

Only the [classifier fallback](classifier.md) moves a `classifying` event further, to `routed` (then started like a rule-routed event) or `ignored`, each write one conditional update from `classifying` (the claim in between leaves the status `classifying`). Only the process start moves a `routed` event further, to `started` or `failed`, and only the [answer worker](answer-worker.md) moves a `started` event further, to `completed` or `failed`, each write one conditional update from `started` (the claim in between leaves the status `started`); `EventStatusTransition` only leaves `received`. Without the answer worker, or for a process other than the answer process, an event stays `started`. Whatever its status, an event is deleted once it is older than the [retention](retention.md) and the application runs a prune.

See also: [intake.md](intake.md), [process-start.md](process-start.md), [classifier.md](classifier.md), [answer-worker.md](answer-worker.md), [resources.md](resources.md)
