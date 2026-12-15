<!-- file generated with AI assistance: Claude Code - 2026-12-14 22:41:34 UTC -->

# Logging, redaction and proxies

[Documentation index](README.md) · [Package README](../README.md)

## Audit and logging

- **Endpoint and route changes** are audited through Gedmo loggable: creation and every change of a configuration field, with the actor the application's loggable listener records (the authenticated user for the admin API). The secret and its ciphertext are never versioned; `secretChangedAt` is, so every rotation is in the audit log with its actor. Console writes run without a security token, so the actor of their entries is whatever the application's actor provider returns without one (often null).
- **Events** are not audited: they are the trail themselves.
- **Rejected deliveries** are not stored. Each writes exactly one `warning` line on the log channel `webhook` with `slug`, `ip`, `reason` and `delivery_id` (the sender's delivery id from the first of the headers `webhook-id`, `X-Gitlab-Event-UUID` and `X-Request-Id` that is set), never the secret or the payload. Reasons: `unknown_endpoint`, `ip_not_allowed`, `body_too_large`, `rate_limited`, `verification_failed`, the same as in the response body.
- **Decisions of the intake**: every event the intake sets to `ignored`, `routed` or `classifying` writes one `info` line on the channel `webhook` with `slug`, `event_id`, `type`, `status`, `reason`, `route` and `delivery_id`, never the payload or attribute values.
- **The classifier fallback** writes its lines on the channel `webhook` with event id, slug, outcome or reason, route and exception class, never the note text, the user message, the model's answer, attribute values or the payload; see [What the classifier logs](classifier.md#what-the-classifier-logs).
- **Failed hand-overs** write one `error` line on the channel `webhook` per failing handler (see [Delivery handlers](delivery-handlers.md)).
- **Process starts** write their lines on the channel `webhook` with event id, slug, instance id and category, never engine text: a dispatch that failed in the request (`warning`), each attempt in the worker or the catch-up (`info` started or found, `debug` nothing to do, `warning` failed), an event set to `failed` (`error`) and the summary of a catch-up run (`info`, `debug` when it selected nothing); see [Process start](process-start.md).
- **The answer worker** writes its lines on the channel `webhook` with event id, process instance id, job id, attempt and category or outcome, never the question, the answer, the payload or exception text: `info` for a posted answer, `debug` for nothing to do and a held claim, `warning` for a retry, a give-up or an answer not recorded, `error` when an event ends `failed`; see [What is logged](answer-worker.md#what-is-logged).
- **Prune runs** write one `info` line per run on the channel `webhook` with the retention, the count, the number of batches and whether it was a dry run, never an event; see [Retention](retention.md). Deleted events leave no other trace.

The bundle registers the channel when MonologBundle is installed. In production, give it its own handler: a `fingers_crossed` main handler drops info and warning lines unless an error follows, so the rejection and decision lines would be lost.

```yaml
# config/packages/monolog.yaml
when@prod:
    monolog:
        handlers:
            webhook:
                type: stream
                path: php://stderr
                level: info
                channels: [webhook]
                formatter: monolog.formatter.json
```

## Log redaction

A path secret is part of the URL and a header secret part of the request, so both must be kept out of every log.

**Application log.** Symfony's `RouterListener` logs `request_uri` and `route_parameters` on the channel `request`, a `fingers_crossed` handler flushes those records on any error, and the "No route found" exception of a 405 repeats the URL. The bundle ships the Monolog processor `Dmstr\Webhook\Log\WebhookSecretRedactionProcessor` (`#[AsMonologProcessor]` without a channel, so MonologBundle registers it for every channel). It rewrites the message, the context and the extra fields of every record, recursively, and masks with `********`:

- the secret path segment: everything after `/webhook/<slug>/` up to whitespace, a quote, `?` or `#`;
- the route parameter `route_parameters.secret`;
- the values of the headers `X-Webhook-Token`, `X-Gitlab-Token` and `webhook-signature`, as array keys in any spelling (`x_gitlab_token`, `HTTP_X_GITLAB_TOKEN`) and as `Name: value` in a string;
- the messages of exceptions in the context and of their previous exceptions (rewritten in place, so every formatter sees the masked text).

The processor needs `monolog/monolog` 3 and is active only where MonologBundle registers it. An own adapter whose credential travels in another header is not covered: register a processor of the application for that header. Check the test log after a delivery with a path secret.

**Reverse proxy.** Every reverse proxy in front of the application needs two settings for `/webhook/`: a body cap of 1 MiB and an access log that masks the secret path segment and drops the secret headers. The example is for Caddy, which redacts only `Authorization`, `Cookie` and `Proxy-Authorization` by default; other proxies need the same two settings in their own syntax:

```caddyfile
# Match the bundle's maximum body cap (WebhookBundle::MAX_BODY_CAP, 1048576
# bytes, hence MiB and not MB), so the proxy answers 413 before PHP reads more.
@webhook path /webhook/*
handle @webhook {
    request_body {
        max_size 1MiB
    }
    php_fastcgi php:9000
}

# The secret path segment after /webhook/<slug>/ is masked, the token and
# signature headers are dropped.
log {
    output stdout
    format filter {
        wrap console
        fields {
            request>uri regexp "^(/webhook/[^/?]+/)[^?]+" "${1}********"
            request>headers>X-Gitlab-Token delete
            request>headers>X-Webhook-Token delete
            request>headers>Webhook-Signature delete
        }
    }
}
```

Add a `delete` line for the header of every further adapter that carries a secret. In Caddy `1MB` means 1,000,000 bytes and `1MiB` 1,048,576 bytes, the bundle's maximum. Proxies in front of Caddy (load balancers, ingress controllers) keep access logs of their own that need the same treatment.

## Trusted proxies

The IP allowlist compares the address of `Request::getClientIp()`. Behind proxies that address is only as reliable as the chain that forwards it:

1. The outer reverse proxy (load balancer, ingress) sets `X-Forwarded-For`.
2. The reverse proxy in front of PHP (Caddy in the example above) accepts it only from the proxies it trusts (`trusted_proxies` in Caddy) and passes it on.
3. Symfony accepts it only from the proxies in `SYMFONY_TRUSTED_PROXIES` (together with `SYMFONY_TRUSTED_HEADERS`, or `framework.trusted_proxies` and `framework.trusted_headers`).

An `X-Forwarded-For` sent by an untrusted peer is ignored. Two cases make the allowlist unreliable: a sender that itself has a private address while the chain trusts `private_ranges`, and an outer proxy that passes on an `X-Forwarded-For` the client set. For deployments behind another proxy, set `SYMFONY_TRUSTED_PROXIES` to the address of the reverse proxy in front of PHP instead of `private_ranges`, and let the outer proxy overwrite rather than append the client address.

See also: [intake.md](intake.md), [adapters.md](adapters.md), [configuration.md](configuration.md)
