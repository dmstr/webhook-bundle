<!-- file generated with AI assistance: Claude Code - 2026-12-14 22:41:34 UTC -->

# Process start

[Documentation index](README.md) · [Package README](../README.md)

In the mode `process`, every event that becomes `routed` starts one instance of its route's process definition in the process engine, asynchronously and at most once per event (`Dmstr\Webhook\Process\Start\`). Before you use it, wire the transport, the worker and FlowableBundle (see [Messenger transport and FlowableBundle](installation.md#messenger-transport-and-flowablebundle)), deploy the process definition (`webhook:process:deploy`, see [Process commands](console-commands.md#process-commands)) and schedule the [catch-up](#catch-up).

1. **Dispatch in the request.** After the conditional update to `routed` succeeded, the intake dispatches one `StartProcess` message on the transport `webhook` (for an event the [classifier fallback](classifier.md) routed, its worker does so after its own update to `routed`, in the same way). The message carries only the event id: no payload, no note text, no endpoint data, so neither a transport nor its failure records hold anything of the source. The request makes no call to the process engine. A dispatch that fails (e.g. the transport is down) does not fail the delivery: the event stays `routed`, one `warning` line goes to the channel `webhook` (slug, event id, delivery id and the exception class, never its message), and the catch-up starts the event later.
2. **Read.** `StartProcessHandler` runs `ProcessStarter::start()` in the worker. It reads the event's columns (never the payload); an event that does not exist, is not `routed` or has a process instance ends here as "nothing to do", which makes late and duplicate messages harmless.
3. **Claim.** One conditional update sets `start_claimed_at` while the event is `routed`, has no process instance and no unexpired claim. The claim is a lease of 600 seconds (`ProcessStarter::LEASE_SECONDS`); an attempt that does not get it ends here (`claim_lost`). The status stays `routed`.
4. **Endpoint and route.** The endpoint and the route the intake matched are loaded again: a deleted route fails with `route_missing`, an endpoint that left the mode `process` with `endpoint_not_process`.
5. **Second check.** The engine is asked for the instances of the route's `processDefinitionKey` whose business key is the event's dedupe key, running and finished, with their variables. An instance whose variable `webhookEndpointId` is this endpoint is the instance of an earlier attempt that died after the engine started it: it is recorded, nothing is started (`found_existing`). Instances of other endpoints with the same business key (the same note delivered to two endpoints) do not count.
6. **Start.** Otherwise the latest definition of the key is started on the endpoint's `flowableConnection`, with the dedupe key as business key and the [process variables](#process-variables).
7. **Record.** One conditional update sets the event from `routed` to `started` with the instance id in `processInstanceId` and clears `reason`; `route` and the claim stay. If the event changed meanwhile (no longer `routed` without instance), nothing is recorded (`not_recorded`).

A failure in steps 4 to 7 releases the attempt's own claim, so a retry can claim the event at once, and throws `ProcessStartFailedException` with the [reason category](#reason-categories) only. Messenger retries it with the transport's retry strategy, unless the category cannot change on a retry: then it is an `UnrecoverableProcessStartException`, which Messenger does not retry. When Messenger gives the message up (after the last retry, or at once for an unrecoverable category), `ProcessStartFailureListener` sets the event from `routed` to `failed` with the category as `reason`; an event that became `started` meanwhile stays untouched. Neither the exception nor anything Messenger stores about it (the message, `ErrorDetailsStamp` in a failure transport, log records) carries text of the engine, the transport, a secret or the payload.

**Guarantees.**

- One message per event: the intake (or the classifier worker) dispatches only when its own update to `routed` changed the row, and a duplicate delivery writes and dispatches nothing.
- One instance per event and endpoint: concurrent attempts (a message delivered twice, a retry and the catch-up) are serialised by the claim; an attempt that died between the engine's start and the record is covered by the second check once its claim expired. This holds as far as the engine lists the instance of the first attempt by business key; the Flowable implementation asks both the runtime and the history.
- The status stays `routed` until the instance id is written: the start has no status of its own, and a crashed attempt leaves an event the next attempt or the catch-up can claim once the lease expired.
- Failures travel as categories only, see [Reason categories](#reason-categories).

**Log lines** on the channel `webhook` (event id, endpoint slug, instance id, category, exception class; never the payload, a note text, a secret or engine text): `info` for a started or found instance, `debug` for nothing to do and a lost claim, `warning` for a failed attempt and an instance that could not be recorded, `error` when an event is set to `failed`.

## Process variables

A started instance gets these variables (`Dmstr\Webhook\Process\Start\ProcessStartVariables`) and nothing else:

| Variable | Value |
| --- | --- |
| `webhookEventId` | the event id (RFC 4122) |
| `webhookEndpointId` | the endpoint id (RFC 4122); two endpoints that receive the same note share the business key, and this variable tells their instances apart |
| `webhookProjectKind`, `webhookProjectId` | the project reference of the event, when it has one |
| `webhookTargetKind`, `webhookTargetId` | the target reference (e.g. `merge_request` and its `iid`), when it has one |
| `webhookNoteKind`, `webhookNoteId` | the note reference, when it has one |
| `webhookDiscussionKind`, `webhookDiscussionId` | the discussion reference, when it has one |
| `webhookAgent` | the route's `agent`, when it has one |
| the route's `variables` | the static values of the matched route, except those named like a variable above (the bundle's own values win, also where the event has no value for them) |

The references are the ones stored with the event (see [Events](resources.md#events)), set only as a pair of kind and id. Values are scalars only; the Flowable implementation sends them as `string`, `integer` (32 bits), `long`, `double` or `boolean`.

**The note text and the payload never become variables.** Neither does a title, a description or any other text of the source: the variables are identifiers and values an administrator configured. A worker that needs the text reads it from the stored event by `webhookEventId`.

## Reason categories

Every failure of a start is one of these categories, stored as the `reason` of an event that ends `failed`. They are public API (`Dmstr\Webhook\Process\ProcessEngineFailure` and the constants of `Dmstr\Webhook\Process\Start\ProcessStartFailure`) and never contain text of the engine, the transport, a secret or a payload.

| Category | Meaning | Retried |
| --- | --- | --- |
| `connection_missing` | the endpoint has no Flowable connection (none set, or deleted) | no |
| `connection_wrong_type` | the connection is not of the type the engine needs (`flowable`) | no |
| `connection_inactive` | the connection is switched off | no |
| `connection_invalid` | no client can be built from the connection (e.g. no `base_url` or `auth_type`) | no |
| `secret_unreadable` | a stored secret of the connection cannot be decrypted (changed or missing credential key) | no |
| `engine_port_missing` | no engine implementation is registered (FlowableBundle not registered in the kernel) | no |
| `definition_not_deployed` | the engine knows no process definition of the route's key | no |
| `engine_rejected` | the engine refused the request as invalid (Flowable answered 400) | no |
| `engine_error` | any other answer of the engine, a rejected login of the connection's credentials (401, 403) and an answer of an unexpected shape included | yes |
| `engine_unreachable` | no answer (connection refused, timeout) | yes |
| `route_missing` | the route the intake matched no longer exists | no |
| `endpoint_not_process` | the endpoint is no longer in the mode `process` | no |
| `start_failed` | anything else (e.g. the database) | yes |

"Retried" means: in the worker by the transport's retry strategy, and by the catch-up in its next run while the event is in its window. A category that is not retried ends the event `failed` at once (`ProcessStartFailure::UNRECOVERABLE`), without using up the retries; fix the cause (connection, deployment, route) for the events that follow, because a `failed` event is not started again. A retried category ends the event `failed` after the last retry of its message.

## Engine port

`Dmstr\Webhook\Process\ProcessEngineInterface` is the only way the bundle talks to a process engine. It has three calls, each addressed by a connection (an `ApiConfiguration`, null for none):

- `deploy($connection, $resourceName, $content, $processDefinitionKey): ProcessDeployment`: deploys one BPMN resource, unless the latest definition of the key was deployed with the same resource name and content (then nothing is deployed and `deployed` is false), so deploying unchanged content twice creates no new definition version.
- `start($connection, $processDefinitionKey, $businessKey, $variables): string`: starts the latest definition of the key and returns the instance id; scalar variables only (`\InvalidArgumentException` otherwise).
- `findInstances($connection, $processDefinitionKey, $businessKey): list<ProcessInstance>`: the running and finished instances with exactly this business key, each with its variables.

Every failure is a `ProcessEngineException` with a `ProcessEngineFailure` (`reason`) and the `ProcessEngineCall` (`call`) only: the original exception is never attached and its message never copied, because Messenger serialises the whole exception chain of a failed message.

The bundle registers one implementation and aliases the interface to it: `Dmstr\Webhook\Process\Flowable\FlowableProcessEngine` when FlowableBundle is registered in the kernel, `Dmstr\Webhook\Process\MissingProcessEngine` otherwise. The Flowable implementation checks the connection first (present, type `flowable`, active; `ProcessEngineGuard::connection()`), resolves the Flowable client of `dmstr/flowable-bundle` with the full UUID of the connection, and maps the client's failures to categories by HTTP status, never by message text. To supply another engine, implement the interface (check the connection with `ProcessEngineGuard::connection()` and the variables with `ProcessEngineGuard::variables()`, throw only `ProcessEngineException`) and point the alias to it; the application's definition wins over the bundle's:

```yaml
# config/services.yaml
services:
    Dmstr\Webhook\Process\ProcessEngineInterface: '@App\Process\OwnProcessEngine'
```

## Answer process

The bundle ships the BPMN of an answer process, `./config/bpmn/webhook-answer.bpmn20.xml`, with its public names in `Dmstr\Webhook\Process\AnswerProcess`:

| Constant | Value | Meaning |
| --- | --- | --- |
| `PROCESS_DEFINITION_KEY` | `webhookAnswer` | the key a route names in `processDefinitionKey` |
| `RESOURCE_NAME` | `webhook-answer.bpmn20.xml` | the file name, also the resource and deployment name in the engine |
| `ANSWER_TOPIC` | `webhook-answer` | topic of the answer task, an external worker task |
| `ERROR_ANSWER_TOPIC` | `webhook-error-answer` | topic of the error-answer task, an external worker task |
| `ERROR_CODE` | `WEBHOOK_ANSWER_FAILED` | the BPMN error a worker of the answer topic raises when it gives up |

The flow: start, the answer task (topic `webhook-answer`), end `Answered`. An error boundary event on the answer task catches `WEBHOOK_ANSWER_FAILED` and leads to the error-answer task (topic `webhook-error-answer`), end `Failed`. The definition reads no process variable. `AnswerProcess::resourcePath()` and `resourceContent()` give the file and its XML.

The bundle's [answer worker](answer-worker.md) serves both topics where an agent and a reply port are in the container. Without them no handler of the bundle is registered: a started instance waits at the answer task until a worker completes it, and the event stays `started`.

## Catch-up

`Dmstr\Webhook\Process\Start\ProcessStartCatchUp` is the safety net for a `StartProcess` message (and, below, a `ClassifyEvent` message) that was never dispatched, got lost (e.g. the default in-memory transport) or whose handler died mid-start. It selects the events that are `routed` without process instance, were received at least `catch_up.min_age` and at most `catch_up.max_age` ago (see [Configuration reference](configuration.md); 5 minutes and 24 hours by default) and have an empty or expired claim, oldest first, at most 100 per run by default, and runs each through `ProcessStarter::start()` directly, not through the transport. The minimum age leaves a fresh event to its first dispatch; the age limit keeps old events from a retroactive start: an event that leaves the window still `routed` is never touched by the catch-up again. An unrecoverable category sets the event to `failed` at once; a retryable one leaves it `routed` for the next run. One failing event never stops the others.

- `run(?int $limit = null): ProcessStartCatchUpResult` starts the selection and returns the counts per outcome (`started`, `foundExisting`, `nothingToDo`, `claimLost`, `notRecorded`), the failures per category (`failed`, events set to `failed`; `retrying`, events left `routed`), the result per event and `hasFailures()`. It throws only when a selection itself fails.
- `candidates(?int $limit = null): list<Uuid>` lists what a run would start, without claiming or starting anything; it does not cover the classification.

**Classification.** The same run then catches up the [classifier fallback](classifier.md) (`Dmstr\Webhook\Classifier\ClassificationCatchUp`), so a schedule of the process start covers it without any change:

1. **Expiry**, always: every `classifying` event received more than `catch_up.max_age` ago whose claim is empty or expired becomes `ignored` with `classifier_expired`, one conditional update each.
2. **Re-dispatch**, only where a classifier is available in the container: one `ClassifyEvent` message per `classifying` event received between `catch_up.min_age` and `catch_up.max_age` ago whose claim is empty or expired, oldest first, e.g. an event whose first dispatch failed or got lost. The catch-up never calls the model itself; the worker's claim keeps a re-dispatched message from a second model call while an attempt runs. A failed dispatch is logged with the exception class and left for the next run.

Each of the two selections takes at most the run's limit. Its counts are `ProcessStartCatchUpResult::$classification`, a `Dmstr\Webhook\Classifier\ClassificationCatchUpResult` (`dispatching`, whether a classifier is available; `selected`, `dispatched`, `dispatchFailed`, `expired`, `expireFailed`), and its summary is a log line of its own. The counts never make `hasFailures()` true.
- The command `webhook:process:catch-up` runs it by hand (see [Process commands](console-commands.md#process-commands)).

The bundle ships no schedule. Run the catch-up regularly from the application, e.g. every five minutes with a Symfony Scheduler message and its handler:

```php
use Dmstr\Webhook\Process\Start\ProcessStartCatchUp;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Scheduler\Attribute\AsSchedule;
use Symfony\Component\Scheduler\RecurringMessage;
use Symfony\Component\Scheduler\Schedule;
use Symfony\Component\Scheduler\ScheduleProviderInterface;

final class CatchUpWebhookProcessStarts
{
}

#[AsMessageHandler]
final readonly class CatchUpWebhookProcessStartsHandler
{
    public function __construct(private ProcessStartCatchUp $catchUp)
    {
    }

    public function __invoke(CatchUpWebhookProcessStarts $message): void
    {
        $this->catchUp->run();
    }
}

#[AsSchedule('webhook')]
final class WebhookSchedule implements ScheduleProviderInterface
{
    public function getSchedule(): Schedule
    {
        return new Schedule()->add(RecurringMessage::every('5 minutes', new CatchUpWebhookProcessStarts()));
    }
}
```

Consume the schedule with a worker (`php bin/console messenger:consume scheduler_webhook`). A cron entry with `php bin/console webhook:process:catch-up` does the same.

See also: [installation.md](installation.md), [classifier.md](classifier.md), [answer-worker.md](answer-worker.md), [console-commands.md](console-commands.md)
