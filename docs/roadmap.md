<!-- file generated with AI assistance: Claude Code - 2026-12-14 22:41:34 UTC -->

# Roadmap

[Documentation index](README.md) · [Package README](../README.md)

Not built yet:

- MCP tools for the routes; the [MCP tools](mcp-tools.md) cover endpoints and events only.
- A reply port and the note text capability for Basecamp 4: the [answer worker](answer-worker.md) answers GitLab events only.
- A read operation that finds an answer already posted, which would close the residual double answer of the answer worker.
- A setting that keeps the bundle's answer handlers out of the container while an agent and a reply port exist.
- Ending the event of a process other than the answer process: such an event stays `started`.
- A check of `classifierAgent` when an endpoint is saved: an unknown agent shows only at run time (`classifier_unavailable`).
- A transport of its own for the classification by default: it shares the transport `webhook` with the process start unless the application routes `ClassifyEvent` elsewhere.
- A way to start a `failed` event again, to answer it again, or to resolve a `routed` or `started` event by hand.
- A retention per endpoint or per status: a prune deletes by age only, every event before the cutoff.
- A guard against a re-delivery after its event was deleted: such a delivery is a new event (see [Consequences of deleting events](retention.md#consequences-of-deleting-events)).
- Re-delivery of events that stayed `received` (a lost hand-over or a missing handler).

See also: [upgrading.md](upgrading.md), [architecture.md](architecture.md)
