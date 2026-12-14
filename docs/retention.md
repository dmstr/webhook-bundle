<!-- file generated with AI assistance: Claude Code - 2026-12-14 22:41:34 UTC -->

# Retention

[Documentation index](README.md) · [Package README](../README.md)

Events are kept until a prune deletes them: `Dmstr\Webhook\Retention\WebhookEventPruner` deletes every event received before the cutoff, now minus the retention in days, whatever its status and its endpoint. An event received exactly at the cutoff stays. The retention is `dmstr_webhook.retention.days` (default 90, 1 to 36500, see [Configuration reference](configuration.md)) unless a run names its own. **The bundle deletes nothing by itself**: it routes and schedules nothing, so events are kept for ever until the application runs a prune.

| Way | Runs |
| --- | --- |
| `POST /api/admin/webhook_events/prune` | synchronously in the request; permission `webhook:event:prune` |
| `webhook:event:prune [--days=N] [--dry-run]` | in the console process |
| `webhook:event:prune [--days=N] --async` | dispatches the message `PruneWebhookEvents`; runs where the application routes it |
| the message `Dmstr\Webhook\Retention\PruneWebhookEvents` | in the worker of the transport the application routes it to, or where it is dispatched when unrouted |

## How a run deletes

- **Cutoff.** The time of the service `clock` when the application has one (system time otherwise), in PHP's default time zone, minus the retention in days, cut to whole seconds (`WebhookEventPruner::cutoff()`).
- **Batches.** The run selects the ids of at most 100 events before the cutoff (`WebhookEventPruner::BATCH_SIZE`), oldest first, and deletes exactly those with one `DELETE … WHERE id IN (…) AND received_at < :before`, until a selection comes back with fewer than 100. Each `DELETE` is its own transaction (autocommit), so a long run holds no long locks and never writes one huge transaction to the binary log. The batches are small because every event carries its payload of up to 1 MiB, which a row-based MySQL binlog records for every deleted row.
- **Dry run.** One `SELECT COUNT(*)` with the same cutoff; nothing is deleted, and `deleted` is the number a real run would delete.
- **Portable.** The statements are built with the DBAL query builder (the limit through `setMaxResults()`), the ids bound as the DBAL type `uuid`, so the same code runs on PostgreSQL and MySQL 8.
- **Result.** `WebhookEventPruneResult` with `days` (the retention used), `before` (the cutoff), `deleted` and `dryRun`: counts and the cutoff only, never an event.
- **Log.** One `info` line per run on the channel `webhook`: `Webhook events pruned.` with `days`, `deleted`, `batches` and `dry_run`, or `Webhook events counted for pruning (dry run).` with `days`, `deleted` and `dry_run`; never a payload or another column of an event.

## Prune operation

`POST /api/admin/webhook_events/prune`, operation `webhook_event_prune`, permission `webhook:event:prune` (its own security, like the payload operation), answers 200 with the result. The body is a JSON object with two optional keys; send `{}` to prune with the configured retention:

| Key | Type | Default | Meaning |
| --- | --- | --- | --- |
| `days` | int, 1 to 36500 | `dmstr_webhook.retention.days` | delete the events received before now minus this many days |
| `dryRun` | bool | `false` | count the events a run would delete, delete nothing |

`days` of 0, below 0 or above 36500 answers 422; a key other than these two (e.g. `status` or `before`) and a value of the wrong type (`"thirty"`, `1.5`, `"yes"`) answer 400. Nothing is deleted on a rejected request.

```bash
curl --request POST "https://app.example.com/api/admin/webhook_events/prune" \
    --header "Authorization: Bearer ${TOKEN}" \
    --header "Content-Type: application/ld+json" \
    --data '{"days": 90, "dryRun": true}'
```

```json
{"days": 90, "before": "2026-09-09T10:00:00+00:00", "deleted": 1234, "dryRun": true}
```

(JSON-LD keys left out.) The operation runs in the request: for a large backlog use the command with `--async` or the message, so the run happens on a worker and not within a request timeout.

## Prune command

`webhook:event:prune` is the console twin:

- `--days=N` sets the retention (1 to 36500; default the configured one); any other value is an error, exit code 1, nothing deleted.
- `--dry-run` counts and prints the events a run would delete, with the cutoff, and deletes nothing.
- `--async` dispatches `PruneWebhookEvents` with the given `--days` instead of deleting in the console process; where it runs is the application's routing of the message (unrouted, it is handled at once in the command's own process). `--async` together with `--dry-run` is rejected with exit code 1, because a dry run reports in the console.
- The output names the retention, the cutoff and the count, never an event. Exit code 0 on success.

```bash
php bin/console webhook:event:prune --dry-run
php bin/console webhook:event:prune --days=180
php bin/console webhook:event:prune --async
```

## Scheduling and routing the message

`PruneWebhookEvents` (`?int $days = null`, null for the configured retention) is handled by `PruneWebhookEventsHandler`, which runs `WebhookEventPruner::prune()`; a retention out of range throws an `\InvalidArgumentException` that names no event. The bundle neither routes nor schedules the message. Route it to a transport of the application, so that `webhook:event:prune --async` runs on a worker, and schedule it, e.g. daily with Symfony Scheduler:

```yaml
# config/packages/messenger.yaml
framework:
    messenger:
        transports:
            maintenance: 'doctrine://default?queue_name=maintenance'
        routing:
            Dmstr\Webhook\Retention\PruneWebhookEvents: maintenance
```

```php
use Dmstr\Webhook\Retention\PruneWebhookEvents;
use Symfony\Component\Messenger\Message\RedispatchMessage;
use Symfony\Component\Scheduler\Attribute\AsSchedule;
use Symfony\Component\Scheduler\RecurringMessage;
use Symfony\Component\Scheduler\Schedule;
use Symfony\Component\Scheduler\ScheduleProviderInterface;

#[AsSchedule('maintenance')]
final class MaintenanceSchedule implements ScheduleProviderInterface
{
    public function getSchedule(): Schedule
    {
        return new Schedule()->add(
            RecurringMessage::every('1 day', new RedispatchMessage(new PruneWebhookEvents(), 'maintenance')),
        );
    }
}
```

A recurring message is handled inside the worker of the schedule (`messenger:consume scheduler_maintenance`), and the Messenger routing does not apply to it there: `RecurringMessage::every('1 day', new PruneWebhookEvents())` would run the prune in the scheduler's worker. `RedispatchMessage` moves the run to the transport it names, consumed by its own worker (`messenger:consume maintenance`). A cron entry with `php bin/console webhook:event:prune` does the same without Messenger.

## Consequences of deleting events

- **The dedupe lock goes with the event.** An event is stored once per endpoint and dedupe key only while its row exists. A delivery that arrives again after its event was deleted (a sender's retry or a manual re-send of the same delivery) is a new event: in the mode `handler` it is handed to the delivery handlers a second time; in the mode `process` it is filtered, routed and queued for a process start again. The start's second check finds the instance of the earlier event while the engine still lists it by business key for this endpoint (running or in its history) and records that instance (`found_existing`); otherwise a second process is started. This is documented, not prevented: keep the retention above the time in which a source re-sends a delivery.
- **Waiting process instances.** A prune also deletes `started` events whose process instance still waits at the answer task. The [answer worker](answer-worker.md) then finds no event: the answer task and the error answer report `complete` without an agent run, a post or a retry, so the instance ends instead of waiting. When the event is deleted during an attempt that already holds it, an answer that is posted cannot be recorded (`answer_not_recorded`, logged) and the job completes; it stays at one post. Keep the retention above the longest time an instance may wait, and list the candidates before a run, with the cutoff of the run in UTC:

  ```sql
  SELECT dedupe_key, type, process_instance_id, received_at
  FROM webhook_event
  WHERE status = 'started' AND reply_reference IS NULL
    AND received_at < '2026-09-09 10:00:00'
  ORDER BY received_at;
  ```

- **Classification.** A `classifying` event is deleted like an event of any other status. A `ClassifyEvent` message, a [classification](classifier.md) attempt, its failure listener and the catch-up of a deleted event find no row and do nothing: no model call before the claim, no write and no process start after a model call that was already running, never an exception or a retry.
- **Application code** that holds an event id (e.g. a message of a delivery handler) finds the event gone: `EventStatusTransition` returns false for an unknown id, and a `StartProcess` message of a deleted event is "nothing to do".
- **The audit log** is not touched: events are not audited, and endpoint and route changes stay in the application's log entries.

## First run on a large table

The first prune of an installation that has kept events for a long time deletes most of the table in one run. Every event carries its payload (up to 1 MiB), and on MySQL a row-based binary log records every deleted row with its payload, so the binlog grows by about the data deleted until it expires, and replicas replay all of it. The tablespace (InnoDB) or the table files (PostgreSQL, until a `VACUUM FULL`) do not shrink by themselves; the space is reused by new rows. Therefore:

1. **Dry run first** (`webhook:event:prune --dry-run`, or with the retention you intend) and look at the count.
2. **Stagger the runs** with a decreasing retention, e.g. `--days=365`, then `--days=180`, then `--days=90`, each after a dry run of its own.
3. **Watch the binlog and the disk** between the runs (`SHOW BINARY LOGS` on MySQL), and leave time for the binlog to expire when space is short.
4. **Run on a worker** (`--async`, with the message routed to a transport) rather than through the HTTP operation, which holds a request open for the whole run.

See also: [resources.md](resources.md), [console-commands.md](console-commands.md), [configuration.md](configuration.md)
