<!-- file generated with AI assistance: Claude Code - 2026-12-14 22:41:34 UTC -->

# Delivery handlers

[Documentation index](README.md) · [Package README](../README.md)

The seam for endpoints in the mode `handler` is `Dmstr\Webhook\Intake\DeliveryHandlerInterface`:

```php
public function handle(Dmstr\Webhook\Intake\AcceptedDelivery $delivery): void;
```

`AcceptedDelivery` carries `eventId` (the id of the stored event row), `endpoint`, `event` (the adapter's `RemoteEvent`: id = dedupe key, name = type, decoded payload, unchanged) and `source` (`/webhook/<slug>`).

- Every service implementing the interface is autoconfigured with the tag `dmstr_webhook.delivery_handler`. Every handler gets every delivery of every endpoint in the mode `handler`; return early for endpoints the handler does not serve (`$delivery->endpoint->getSourceType()`, the slug).
- Only endpoints in the mode `handler` hand over. An endpoint in the mode `process` never reaches a delivery handler, neither after an HTTP delivery nor through `webhook:deliver`.
- Each new event that was not ignored (`own_actor`) is handed over exactly once, after the response: on `kernel.terminate` for HTTP (with php-fpm after the response was sent), and after the command printed the response for `webhook:deliver`. A duplicate is not handed over; its first delivery was.
- "Exactly once" is at most once in operation: if the PHP process dies between storing the event and the hand-over, the event stays `received` and is never handed over. Nothing is retried, neither a lost hand-over nor a failed handler.
- Do no slow or remote work in a handler (no process start, no HTTP call): enqueue it, for example as a messenger message with the event id, and return.

**Terminal status.** The event stays `received` until the application gives it a terminal status with `Dmstr\Webhook\Intake\EventStatusTransition`, either in the handler or later from asynchronous code that only knows the event id:

```php
use Dmstr\Webhook\Intake\AcceptedDelivery;
use Dmstr\Webhook\Intake\DeliveryHandlerInterface;
use Dmstr\Webhook\Intake\EventStatusTransition;
use Symfony\Component\Messenger\MessageBusInterface;

final readonly class CiBuildHandler implements DeliveryHandlerInterface
{
    public function __construct(
        private MessageBusInterface $bus,
        private EventStatusTransition $transition,
    ) {
    }

    public function handle(AcceptedDelivery $delivery): void
    {
        if ('ci-builds' !== $delivery->endpoint->getSlug()) {
            return;
        }
        if (!\is_int($delivery->event->getPayload()['build'] ?? null)) {
            $this->transition->ignored($delivery->eventId, 'no build number');

            return;
        }

        // The message handler calls $transition->handled($eventId) or ->failed($eventId, '...') when done.
        $this->bus->dispatch(new ProcessCiBuild($delivery->eventId->toRfc4122()));
    }
}
```

- `handled()`, `ignored()` and `failed()` take the event id (`Uuid` or its string form) and an optional reason (at most 255 characters, clipped; it is shown in the admin API, so put no payload text in it).
- A transition is allowed only from `received`, as one conditional `UPDATE … WHERE id = ? AND status = 'received'`: race-free, the first transition wins and a terminal status is never left. The return value says whether the call changed the event (false for an unknown id or an event that is no longer `received`, which includes events the intake ignored or routed).
- **A handler that throws** is logged with one `error` line on the channel `webhook` (`slug`, `event_id`, `handler`, `exception_class`; no message, no payload), the event is set to `failed` with the reason `handler_exception: <exception class>` unless the handler already gave it a terminal status, and the other handlers still run. The delivery stays accepted.

The bundle ships no delivery handler; without one, the events of an endpoint in the mode `handler` stay `received`.

See also: [intake.md](intake.md), [architecture.md](architecture.md)
