<!-- file generated with AI assistance: Claude Code - 2026-12-14 22:41:34 UTC -->

# Adapters

[Documentation index](README.md) · [Package README](../README.md)

## Adapters

An adapter is a `symfony/webhook` request parser for one source type that also declares its verification strategy and its filter attributes (`Dmstr\Webhook\Adapter\WebhookAdapterInterface`, see [Writing an own adapter](#writing-an-own-adapter)). It verifies the delivery and returns a `RemoteEvent` whose id is the dedupe key and whose name is the CloudEvents `type`, optionally with a source-neutral context for the filters and routes. Adapters are enabled per source under `dmstr_webhook.adapters`; a disabled adapter registers no service, and an endpoint's `sourceType` must be an enabled source. All comparisons run in constant time (`hash_equals`, for HMACs after `hash_hmac`).

### Shipped adapters

| Source | Default | Strategy and credential | Dedupe key | Type | Time |
| --- | --- | --- | --- | --- | --- |
| `passthrough` | enabled | header token: header `X-Webhook-Token` equal to the secret | SHA-256 hex of the body | `webhook.passthrough` | none |
| `passthrough_path` | disabled | path secret: the secret as path segment, `/webhook/<slug>/<secret>`, for sources that cannot send a header | SHA-256 hex of the body | `webhook.passthrough_path` | none |
| `standard_webhooks` | disabled | [Standard Webhooks](https://www.standardwebhooks.com/), see below | `webhook-id` | `payload.type` if it is a non-empty string, else `webhook.standard_webhooks` | `payload.timestamp` if it is an RFC 3339 date-time, else none |
| `gitlab` | disabled | header token: header `X-Gitlab-Token` equal to the secret, see [GitLab](#gitlab) | semantic key per hook kind, see below | `gitlab.note`, `gitlab.merge_request`, `gitlab.tag_push` | `object_attributes.updated_at` of notes and merge requests, none for tag pushes |
| `basecamp4` | disabled | path secret: the secret as path segment, `/webhook/<slug>/<secret>`, see [Basecamp 4](#basecamp-4) | `basecamp4:event:<event id>`, see below | `basecamp4.<kind>`, `basecamp4.unknown` without a valid `kind` | top-level `created_at` if it is an ISO 8601 date-time with `Z` or an offset, else none |

The adapters `passthrough`, `passthrough_path` and `standard_webhooks` report no event context: no actor, all facts unknown, no references and no filter attributes. In the mode `process` every one of their events ends `ignored` with `actor_not_allowed`, so use them in the mode `handler`. The adapters `gitlab` and `basecamp4` report a context and declare filter attributes, see [GitLab](#gitlab) and [Basecamp 4](#basecamp-4).

The pass-through adapters set no event time. The event row always stores the raw body; for a body that is not a JSON object or array, the decoded payload of the remote event (the one a [delivery handler](delivery-handlers.md) receives) is empty.

A pass-through delivery:

```bash
curl --request POST "https://app.example.com/webhook/ci-builds" \
    --header "X-Webhook-Token: ${WEBHOOK_SECRET}" \
    --header "Content-Type: application/json" \
    --data '{"build": 42, "status": "passed"}'
```

Because the dedupe key of the pass-through adapters is the hash of the body, two deliveries with the same body are one event. A source that may legitimately send the same body twice should include an id or a timestamp in it, or use Standard Webhooks.

### Standard Webhooks

As built:

- Headers `webhook-id` (message id, at most 255 characters), `webhook-timestamp` (Unix seconds) and `webhook-signature` (a space-separated list of `v1,<base64>`; other versions are ignored, any one matching `v1` signature verifies).
- The signature is the base64 of HMAC-SHA256 over `<id>.<timestamp>.<raw body>`, keyed with the base64-decoded part of the endpoint secret `whsec_<base64>`; an endpoint secret without the `whsec_` prefix fails verification.
- A timestamp that differs from the server time by more than 300 s in either direction, or is not an integer, fails verification (replay window; exactly 300 s is accepted). The server time comes from the service `clock` when the container has one (FrameworkBundle registers it with `symfony/clock`; tests can replace it with a `MockClock`), otherwise from the system time.
- `type` and `time` of the event come from the JSON payload (`payload.type`, `payload.timestamp`), not from the headers.

### GitLab

Project and group webhooks of GitLab. The adapter is built and tested against the payloads GitLab 15.11 delivers; the fixtures in `./tests/Fixtures/gitlab/` are anonymised copies of such deliveries (see [Tests](development.md)).

**Enable it** in the bundle configuration and create an endpoint with the source type `gitlab`, the bot's GitLab user id as `actorId`, its username as `actorHandle` and the user ids allowed to trigger a run in `allowedActorIds`:

```yaml
# config/packages/dmstr_webhook.yaml
dmstr_webhook:
    adapters:
        gitlab: true
```

**Hook settings in GitLab** (project or group, Settings, Webhooks): URL `https://<app>/webhook/<slug>`, "Secret token" = the endpoint secret (sent as `X-Gitlab-Token`), and the triggers "Comments" and "Confidential comments" (notes), "Merge request events" and "Tag push events". Other triggers can stay off; their deliveries are accepted with `202` and stored as nothing.

**Hook kinds and event types.** The header `X-Gitlab-Event` selects the kind, and the payload's `object_kind` must agree, else the delivery is accepted without an event:

| Header `X-Gitlab-Event` | `object_kind` | Event type | Notes |
| --- | --- | --- | --- |
| `Note Hook`, `Confidential Note Hook` | `note` | `gitlab.note` | only notes on a merge request or an issue (`noteable_type` `MergeRequest` or `Issue`); a note on a commit or a snippet is accepted without an event |
| `Merge Request Hook` | `merge_request` | `gitlab.merge_request` | every action (`open`, `update`, `approved`, `merge`, `close`, …) |
| `Tag Push Hook` | `tag_push` | `gitlab.tag_push` | created and deleted tags |
| anything else (`Push Hook`, `Issue Hook`, `Pipeline Hook`, …) | | none | accepted with `202`, no event |

A missing, empty or wrong `X-Gitlab-Token` fails verification (401, nothing stored); the token is compared with `hash_equals()` and masked in every log record (see [Log redaction](logging-and-proxies.md#log-redaction)).

**Event context.**

- Actor: the GitLab user id (`user.id`, for a tag push `user_id`) as a string, display name `user.name` (`user_name`). The username is never used for a decision, so a renamed user stays on the allowlist and a new account that takes over an old username does not.
- References: project (`project_id`); target `merge_request` or `issue` with its project-scoped `iid` (the number in the URL and the API path `/projects/:id/merge_requests/:iid`), for a tag push `tag` with the tag name; for notes also the note (`object_attributes.id`) and the discussion (`object_attributes.discussion_id`, present on every note, also on a note that starts no thread; a reply carries the id of its thread).
- `systemGenerated`: `object_attributes.system` of a note; unknown for merge request and tag push hooks.
- `edit`: Yes when the note's `object_attributes.updated_at` differs from its `created_at`, No when they are equal (an unedited note has both the same); unknown for merge request and tag push hooks.
- `confidential`: Yes when the payload's `event_type` is `confidential_note` or the header is `Confidential Note Hook`, or when `issue.confidential` is true. GitLab 15.11 sends both an internal note and a note on a confidential issue as `confidential_note`; an internal note has no `internal` or `confidential` field of its own, and its issue says `confidential: false`. No for every other note and for merge request and tag push hooks.
- `mentionsEndpoint`: for a note, whether `object_attributes.note` mentions the endpoint's `actorHandle` (rule below); unknown when the endpoint has no handle. Merge request and tag push hooks report No, so in the mode `process` they end `ignored` with `not_mentioned` and use no budget; use them in the mode `handler`.

**Mention rule.** A mention is `@<handle>` as a whole token, without regard to case; `actorHandle` may be stored with or without the leading `@`. The handle must end the token: `@agent-example-bot`, `@agent-example2` and `@agent-example.bot` do not mention `agent-example`, while `@agent-example.` or `@agent-example?` at the end of a sentence, `(@agent-example)` and a note that is only `@agent-example` do. A handle preceded by a letter, digit, `.`, `-`, `_`, `+`, `/` or `@` (an e-mail address, a path) is no mention. Occurrences inside fenced code blocks (```` ``` ```` or `~~~`) and inline code (backticks) do not count; indented code blocks are not recognised.

**Filter attributes**, each only on the events whose payload has it:

| Attribute | Kind | Events | Value |
| --- | --- | --- | --- |
| `project_id` | integer | all | `project_id` |
| `project_path` | string | all | `project.path_with_namespace` |
| `noteable_type` | string | notes | `MergeRequest` or `Issue` |
| `target_iid` | integer | notes, merge requests | `iid` of the merge request or issue |
| `action` | string | merge requests | `object_attributes.action`, e.g. `open`, `update`, `approved` |

A route for mentions in merge request notes of one project:

```json
{"endpoint": "/api/admin/webhook_endpoints/<endpoint-uuid>", "name": "mr-mentions", "eventType": "gitlab.note", "filters": {"noteable_type": "MergeRequest", "project_path": "example-group/sample-project"}, "processDefinitionKey": "answer-mention"}
```

No text of a delivery (note bodies, titles, descriptions, commit messages) enters the context, the attributes, the type, the dedupe key or a log line; it stays in the stored payload, which a delivery handler receives unchanged.

**Text of the triggering note.** The adapter implements the optional capability `Dmstr\Webhook\Adapter\TriggeringNoteTextInterface` (see [Note text capability](#note-text-capability)): `triggeringNoteText()` returns the raw `object_attributes.note` of a stored payload whose `object_kind` is `note`, unmodified, and null for another kind, a body that is not JSON or a note that is empty or only whitespace (Unicode spaces, the zero-width space and the byte order mark included). The [answer worker](answer-worker.md) reads the question through it, and the [classifier fallback](classifier.md) the note text of its user message, both from the stored payload and never from the event context.

**Dedupe key.** The semantic key of the event, built from ids and timestamps only (the intake hashes a key longer than 255 characters):

| Kind | Key |
| --- | --- |
| note | `gitlab:note:<project id>:<note id>:<object_attributes.updated_at>` |
| merge request | `gitlab:merge_request:<project id>:<iid>:<action>:<object_attributes.updated_at>` |
| tag push | `gitlab:tag_push:<project id>:<ref>:<before>:<after>` |

When one of the parts is missing, the key is `gitlab:<kind>:sha256:<SHA-256 hex of the body>`. The delivery UUID is not part of the key: GitLab 15.11 sends `X-Gitlab-Event-UUID`, but a "Resend Request" from the hook's "Recent events" carries the identical body with a new UUID, so a key with the UUID would turn every resend into a second event. With the semantic key a resend is a duplicate, while the edit of a note (new `updated_at`), another action on the same merge request, and the deletion of a tag after its creation are events of their own.

Accepted collisions of the semantic key: two updates of one merge request with the same action within the same second (`updated_at` has second precision; GitLab 15.11 sends a description change and a label change made in the same second as two `update` hooks with the same `updated_at`) are one event, and the second is dropped as a duplicate; likewise two approvals of one merge request by different users if `updated_at` does not change, and a tag that is created, deleted and created again on the same commit. A handler that needs every such delivery reads the current state from GitLab instead.

**What GitLab 15.11 does not deliver.** The edit of a note and system notes (e.g. "changed the description", "approved this merge request") produced no Note Hook delivery on GitLab 15.11. The adapter still evaluates `edit` and `systemGenerated` for later versions that send them; the fixtures of these cases are derived from captured deliveries and marked as derived.

### Basecamp 4

Project webhooks of Basecamp 4 (the API documented as `bc3-api`, section [Webhooks](https://github.com/basecamp/bc3-api/blob/master/sections/webhooks.md)). The adapter is built against that documentation, not against captured deliveries: the fixtures in `./tests/Fixtures/basecamp4/` follow the documented payload and headers with invented values and are marked `documented` or derived from such a fixture; none is `captured` (see [Tests](development.md)). Where the documentation is silent, the adapter makes an assumption, listed under "What the documentation leaves open" below.

**Enable it** in the bundle configuration and create an endpoint with the source type `basecamp4`, a token secret (see below) and the Basecamp person ids allowed to trigger a run in `allowedActorIds`; `actorId` is the person id of the application's own Basecamp account, with the caveat under "Event context". `actorHandle` has no effect for this source.

```yaml
# config/packages/dmstr_webhook.yaml
dmstr_webhook:
    adapters:
        basecamp4: true
```

**Secret in the path.** Basecamp signs nothing and sends no secret header, so the endpoint secret is the last segment of the hook URL (`VerificationStrategy::PathSecret`): `https://<app>/webhook/<slug>/<secret>`. The segment is compared with the endpoint secret in constant time; a wrong, missing, shortened or extended segment, a further path segment after it, and a secret sent in a header instead of the path all fail with 401 and store nothing.

- Use a token secret: at least 32 and at most 512 characters from `A-Z a-z 0-9 _ -` (the format the endpoint validates, see [Secrets](resources.md#secrets)), which needs no encoding in a URL path. The endpoint would also accept a Standard Webhooks secret `whsec_<base64>`, but its base64 may contain `+`, `/` and `=`; do not use one for this source.
- Basecamp requires an HTTPS `payload_url`, so the secret travels only inside TLS.
- The secret ends up wherever the URL is logged. The bundle masks the segment after `/webhook/<slug>/` on every Monolog channel (see [Log redaction](logging-and-proxies.md#log-redaction)); the reverse proxy and every proxy or load balancer in front of the application must mask it in their access logs as well (the `request>uri` filter of the Caddy example). Rotating the secret means changing the hook URL in Basecamp.

**Hook settings in Basecamp.** Register the hook URL per project, in the project's webhook settings (Project, Webhooks) or through the API with `POST /buckets/<project id>/webhooks.json` and a JSON body with `payload_url` (the hook URL above) and `types` (the recording types to deliver, e.g. `Comment`, `Message`, `Kanban::Card`). Basecamp documents the delivery headers `Content-Type: application/json`, `User-Agent: Basecamp3 Webhook` and `X-Request-Id`; none of them is used for verification or the dedupe key (`X-Request-Id` only appears as `delivery_id` in the log lines, see [Audit and logging](logging-and-proxies.md#audit-and-logging)). Basecamp retries a delivery that does not get a 2xx answer, up to 10 attempts with exponential backoff, and follows no redirects: point the hook at the final URL. The intake answers every verified delivery with `202`, so an accepted delivery is not retried.

**Event types.** Every verified delivery is one event, whatever its kind; no kind is dropped. The type is `basecamp4.<kind>` with the payload's `kind` taken verbatim when it consists of 1 to 100 characters from `a-z 0-9 _` (e.g. `basecamp4.message_created`, `basecamp4.comment_created`, `basecamp4.todo_completed`), and `basecamp4.unknown` when `kind` is missing or does not fit. The kind `kanban_card_moved` is not in the documented list of kinds; it is known from use and treated like any other kind (`basecamp4.kanban_card_moved`). A body that is not JSON is still an event of the type `basecamp4.unknown` with an empty decoded payload; the stored payload is always the raw body, unchanged.

**Event context.**

- Actor: the person id of the top-level `creator` (`creator.id`, an integer or a string of digits) as a string, display name `creator.name`. A name or e-mail address is never the id, so a person who takes over the display name of the application's account gains nothing. An event without a usable top-level `creator.id` has no actor (the `creator` inside `recording` is not taken) and ends `ignored` with `actor_not_allowed` in the mode `process`.
- Own identity: the endpoint's `actorId` is compared with `creator.id`, and a match is `ignored` with `own_actor` in both modes. Basecamp names the account that performed an action as `creator`, so when the application writes to Basecamp with the account set as `actorId`, the deliveries of its own writes are ignored. An endpoint whose application writes with that account and still needs those deliveries must not set `actorId`.
- References: project `recording.bucket.id`; target of the reference kind `recording` with `recording.id`, the recording the event is about; no note and no discussion. For a comment the target is the comment itself: the recording it belongs to (e.g. the card or message) is only in the payload (`recording.parent`). For copy and move kinds the destination (`copy.bucket.id`) is only in the payload as well.
- `edit`: Yes for a kind ending in `_title_updated` or `_content_updated` (the edit of an existing recording), No for a kind ending in `_created`, unknown for every other kind (archived, unarchived, trashed, untrashed, copied, moved, completed, assignment changes, …) and without a valid kind.
- `systemGenerated`, `confidential` and `mentionsEndpoint`: always unknown; the payload has no equivalent, so their filters never fire.

**No mention gate in the mode `process`.** With `mentionsEndpoint` unknown, the filter `not_mentioned` never applies: every event of an allowed creator that is not an edit and matches a route is `routed`, including trashed, archived, moved and unknown kinds, whose `edit` fact is unknown. A catch-all route therefore starts a process for every such event. Give routes an `eventType` or a `kind` filter, or use the mode `handler` and decide in a [delivery handler](delivery-handlers.md).

**Filter attributes**, each only on the events whose payload has it:

| Attribute | Kind | Value |
| --- | --- | --- |
| `kind` | string | `kind`, only when it fits the pattern above, e.g. `comment_created` |
| `project_id` | integer | `recording.bucket.id` |
| `recording_type` | string | `recording.type`, e.g. `Message`, `Comment`, `Todo`, `Kanban::Card` |

A route for new comments in one project:

```json
{"endpoint": "/api/admin/webhook_endpoints/<endpoint-uuid>", "name": "new-comments", "eventType": "basecamp4.comment_created", "filters": {"project_id": 70200001, "recording_type": "Comment"}, "processDefinitionKey": "answer-comment"}
```

No text of a delivery (titles, content, `details`, names other than the actor's display name) enters the context, the attributes, the type, the dedupe key or a log line; it stays in the stored payload, which a delivery handler receives unchanged.

**Dedupe key.** `basecamp4:event:<id>` from the top-level event `id` (an integer or a string of digits) when the payload also has a valid `kind`; otherwise `basecamp4:event:sha256:<SHA-256 hex of the body>`. Headers never enter the key, so a delivery that arrives again with another `X-Request-Id` and the same body is a duplicate. Each change in Basecamp is an event with an id of its own, so the creation, every edit and the trashing of a recording are separate events.

**What the documentation leaves open.** It does not say whether the top-level `id` stays the same when Basecamp retries a delivery. The dedupe key assumes it does; if a retry carried a new `id`, the retry would be stored as a second event. It does not list `kanban_card_moved` among the kinds, and it describes no field that tells a system-generated, confidential or mentioning event apart, hence the unknown facts.

<!-- Source adapters shipped with the bundle that report an event context get a subsection of their own here, after "Standard Webhooks", and a row in the table of shipped adapters above. -->

## Writing an own adapter

An adapter is a service implementing `Dmstr\Webhook\Adapter\WebhookAdapterInterface` and marked with `#[Dmstr\Webhook\Adapter\AsWebhookAdapter('<source>')]`. The interface extends `Symfony\Component\Webhook\Client\RequestParserInterface` with two methods:

- `verificationStrategy(): VerificationStrategy`, the enum `Dmstr\Webhook\Adapter\VerificationStrategy` with the cases `HeaderToken`, `PathSecret` and `StandardWebhooks`;
- `filterAttributes(): FilterAttributes`, the attributes a route may filter on (see below).

The attribute tags the service `dmstr_webhook.adapter` with the source name; when the source is not enabled under `dmstr_webhook.adapters`, the service is removed from the container. Classes under the application's own namespace need autoconfiguration (the default in `config/services.yaml`) for the attribute to take effect.

The usual base is `Dmstr\Webhook\Adapter\AbstractWebhookParser`, an `AbstractRequestParser` that matches `POST` only, declares no filter attributes (`FilterAttributes::none()`) and offers `bodyHash()` (SHA-256 hex of the raw body), `jsonPayload()` (the body decoded as a JSON object or array, an empty array otherwise) `endpointHandle()` (the endpoint's handle, see below) and `verifyPathSecret()` (the check of the strategy `PathSecret`: the secret path segment must equal the endpoint secret, compared in constant time, else a `RejectWebhookException` with 401; the adapters `passthrough_path` and `basecamp4` use it). Return a `Dmstr\Webhook\Adapter\WebhookRemoteEvent` to also pass the event time and the event context; a plain `RemoteEvent` has neither.

How the intake calls `parse(Request $request, string $secret)`:

- `$secret` is the endpoint's decrypted secret.
- The secret path segment, if the request has one, is in the request attribute `Dmstr\Webhook\Intake\WebhookIntake::PATH_SECRET_ATTRIBUTE`; the intake lets it through only to an adapter whose strategy is `PathSecret`, and requires it there.
- The endpoint's own handle (`actorHandle`), if it has one, is in the request attribute `Dmstr\Webhook\Intake\WebhookIntake::ENDPOINT_HANDLE_ATTRIBUTE` (null without); an adapter needs it only for the fact "mentions the endpoint", which is unknown when the endpoint has no handle.
- A `RejectWebhookException` with any status code becomes `401 verification_failed`; `AbstractRequestParser` also turns a malformed body read with `$request->toArray()` into one, so prefer `jsonPayload()` after the verification.
- Return one `RemoteEvent` or a list of them (one event row each), or null to accept the delivery without storing anything (e.g. an event kind the adapter does not handle). `createSuccessfulResponse()` and `createRejectedResponse()` are not used: the intake's responses are the same for every source.
- The id of each returned event is the complete dedupe key: the intake stores one row per endpoint and id, and treats a second event with the same id as a duplicate.

### Event context

`Dmstr\Webhook\Model\EventContext` is the source-neutral description of one event, passed as the fifth argument of `WebhookRemoteEvent`. Every part is optional; an event without a context has no actor, no references, all facts unknown and no attributes (`EventContext::none()`).

- `actor`: `Dmstr\Webhook\Model\Actor` with `id`, the source's stable, immutable account id as a string (never a renamable username), and an optional `displayName` for humans only. The own-identity filter, the allowlist and the rate limit per actor compare `id` with `===`. Without an actor, an event never passes the allowlist of the mode `process`.
- `project`, `target`, `note`, `discussion`: `Dmstr\Webhook\Model\Reference` with a lower snake_case `kind` (suggested: `project`, `merge_request`, `issue`, `note`, `discussion`; a source uses its own word where none fits) and the source's `id` as a string.
- `facts`: `Dmstr\Webhook\Model\EventFacts` with the four tri-state facts `systemGenerated`, `edit`, `confidential` and `mentionsEndpoint`, each a `Dmstr\Webhook\Model\Fact` (`Yes`, `No`, `Unknown`, default `Unknown`; `Fact::fromBool()` maps true, false and null). Report `Unknown` for what the source does not tell: an unknown fact never triggers its filter. An event kind that cannot mention anyone reports `mentionsEndpoint` as `No`, not `Unknown`, so its events do not pass the "not mentioned" filter.
- `attributes`: values for the route matcher by name, string, int or bool only, of the kinds the adapter declares in `filterAttributes()`. An attribute an event does not carry matches no route filter. In the mode `process` they are also stored with the event (`attributes`, item response only) and given to the [classifier fallback](classifier.md).

**Filter attributes.** `filterAttributes()` returns a `Dmstr\Webhook\Model\FilterAttributes` that maps lower snake_case names (at most 64 characters) to a `Dmstr\Webhook\Model\AttributeKind` (`String`, `Integer`, `Boolean`). The declaration is per adapter, not per event, and must be the same on every call; route filters are validated against it.

**No text of the source.** The context carries no text of the source object. The body of a note or comment, and any other free text of the source, must not be exposed through the actor's display name, a reference id or an attribute value: these reach routes, logs and the admin API. The text stays in the stored payload, which a delivery handler receives unchanged.

### Note text capability

An adapter may also implement `Dmstr\Webhook\Adapter\TriggeringNoteTextInterface`, the optional capability the [answer worker](answer-worker.md) reads the question with and the [classifier fallback](classifier.md) the note text of its user message, so that neither needs knowledge of the source's payload format:

```php
public function triggeringNoteText(string $payload): ?string;
```

It gets the stored raw payload (`WebhookEvent::getPayload()`) and returns the text of the note or comment that triggered the event, or null when the payload is not such a note of this source, is not valid JSON, or carries no text or only whitespace; it never throws. The text is untrusted input of any user of the source: never log it and never put it into the event context or a process variable. An adapter without the interface lacks the capability: the answer worker gives up on its events with `question_unreadable`, and the classifier decides on metadata and attributes alone. Of the shipped adapters only [GitLab](#gitlab) implements it.

### Example

```php
use Dmstr\Webhook\Adapter\AbstractWebhookParser;
use Dmstr\Webhook\Adapter\AsWebhookAdapter;
use Dmstr\Webhook\Adapter\VerificationStrategy;
use Dmstr\Webhook\Adapter\WebhookRemoteEvent;
use Dmstr\Webhook\Model\Actor;
use Dmstr\Webhook\Model\AttributeKind;
use Dmstr\Webhook\Model\EventContext;
use Dmstr\Webhook\Model\EventFacts;
use Dmstr\Webhook\Model\Fact;
use Dmstr\Webhook\Model\FilterAttributes;
use Dmstr\Webhook\Model\Reference;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\RemoteEvent\RemoteEvent;
use Symfony\Component\Webhook\Exception\RejectWebhookException;

#[AsWebhookAdapter('acme')]
final class AcmeParser extends AbstractWebhookParser
{
    public function verificationStrategy(): VerificationStrategy
    {
        return VerificationStrategy::HeaderToken;
    }

    public function filterAttributes(): FilterAttributes
    {
        return new FilterAttributes(['project_id' => AttributeKind::Integer]);
    }

    protected function doParse(Request $request, #[\SensitiveParameter] string $secret): ?RemoteEvent
    {
        // Constant-time comparison with the endpoint's decrypted secret.
        $token = $request->headers->get('X-Acme-Token');
        if (null === $token || '' === $secret || !hash_equals($secret, $token)) {
            throw new RejectWebhookException(401, 'Invalid token.');
        }

        $payload = self::jsonPayload($request);
        $deliveryId = $payload['delivery_id'] ?? null;
        if ('comment' !== ($payload['event'] ?? null) || !\is_string($deliveryId) || '' === $deliveryId) {
            return null; // accepted, nothing stored
        }

        $user = \is_array($payload['user'] ?? null) ? $payload['user'] : [];
        $projectId = $payload['project_id'] ?? null;
        $body = $payload['comment']['body'] ?? null;
        $handle = self::endpointHandle($request);

        $context = new EventContext(
            actor: \is_int($user['id'] ?? null) ? new Actor((string) $user['id'], \is_string($user['name'] ?? null) ? $user['name'] : null) : null,
            project: \is_int($projectId) ? new Reference(Reference::PROJECT, (string) $projectId) : null,
            facts: new EventFacts(
                systemGenerated: Fact::fromBool(\is_bool($payload['system'] ?? null) ? $payload['system'] : null),
                edit: Fact::fromBool(\is_bool($payload['edited'] ?? null) ? $payload['edited'] : null),
                // The source does not tell confidentiality: unknown, the filter never fires.
                mentionsEndpoint: null === $handle || !\is_string($body)
                    ? Fact::Unknown
                    : Fact::fromBool(1 === preg_match('/(?<![\w@-])@'.preg_quote($handle, '/').'(?![\w-])/i', $body)),
            ),
            // Only declared attributes; never the comment text.
            attributes: \is_int($projectId) ? ['project_id' => $projectId] : [],
        );

        // Name: the CloudEvents type; id: the complete dedupe key.
        return new WebhookRemoteEvent('acme.comment', $deliveryId, $payload, null, $context);
    }
}
```

```yaml
dmstr_webhook:
    adapters:
        acme: true
```

Rules for an adapter:

- Verify before anything else and compare in constant time; never log the secret, the presented credential or the payload.
- Return a stable dedupe key: the sender's delivery or message id where there is one, otherwise a hash of the body or of the fields that identify the event.
- Report an actor by its stable id, unknown facts as `Fact::Unknown`, and no text of the source in the context.
- Do no processing in the parser; the request path ends with storing and deciding on the event, and source-specific work belongs in a [delivery handler](delivery-handlers.md).
- Add the header that carries the credential to the access-log filter of the reverse proxy and, unless it is one the shipped processor knows, to a redaction processor of the application (see [Log redaction](logging-and-proxies.md#log-redaction)).

See also: [intake.md](intake.md), [resources.md](resources.md), [logging-and-proxies.md](logging-and-proxies.md), [gitlab-reply-client.md](gitlab-reply-client.md)
