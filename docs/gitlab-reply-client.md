<!-- file generated with AI assistance: Claude Code - 2026-12-14 22:41:34 UTC -->

# GitLab reply client

[Documentation index](README.md) · [Package README](../README.md)

`Dmstr\Webhook\Reply\Gitlab\GitlabReplyClient` posts answers to GitLab with the reply connection of an endpoint (`replyConnection`), for example the answer of a process to the note that mentioned the bot. The [answer worker](answer-worker.md) posts through it with its reply port `GitlabAnswerReplyPort`, which uses `replyToDiscussion()` and `addNote()` and nothing else; an application may also use the client in its own process steps. It does exactly three things and nothing else:

| Method | GitLab API | Returns |
| --- | --- | --- |
| `replyToDiscussion(WebhookEndpoint $endpoint, GitlabNoteable $noteable, int\|string $projectId, int $iid, string $discussionId, string $body)` | `POST /projects/:id/merge_requests/:iid/discussions/:discussion_id/notes` or the same under `issues` | `GitlabNote` |
| `addNote(WebhookEndpoint $endpoint, GitlabNoteable $noteable, int\|string $projectId, int $iid, string $body)` | `POST /projects/:id/merge_requests/:iid/notes` or the same under `issues` | `GitlabNote` |
| `currentUser(WebhookEndpoint $endpoint)` | `GET /user` | `GitlabUser` (id, username, name, bot flag) |

`GitlabNoteable` is `MergeRequest` or `Issue`; `$projectId` is the numeric id or the full path of the project. The [GitLab adapter](adapters.md#gitlab) reports what a reply needs in its event context: the project, the target `iid` and the discussion. `GitlabNote` carries the note id, its type, the author's id and username, the noteable type and `iid` and the creation time, never the body. `currentUser()` tells which GitLab user the token belongs to, e.g. to compare it with the endpoint's `actorId`.

**Packages.** The client is built on `m4tthumphrey/php-gitlab-api` (`^12.1.1`) over `symfony/http-client` (through its `Psr18Client`, which is also the PSR-17 factory the library is given); the library itself requires a PSR-17 implementation such as `nyholm/psr7`. All three are suggestions of the bundle, not requirements; install them in the application to use the client:

```bash
composer require m4tthumphrey/php-gitlab-api:^12.1.1 symfony/http-client nyholm/psr7
```

**Registration.** The service `Dmstr\Webhook\Reply\Gitlab\GitlabReplyClient` (private, autowired, inject it by its class) exists only when both hold: the library is installed (the class `Gitlab\Client` exists) and the adapter `gitlab` is enabled (`dmstr_webhook.adapters.gitlab: true`). Otherwise nothing of it is registered and the container builds as without it. A service of the application that should work either way takes `?GitlabReplyClient $replyClient = null`.

**HTTP transport.** The client sends its requests through the service `dmstr_webhook.reply_http_client` (`WebhookBundle::REPLY_HTTP_CLIENT`), which the bundle defines as an alias of FrameworkBundle's `http_client`. Without `http_client` (no `symfony/http-client`, or `framework.http_client.enabled: false`) and without an own definition of `dmstr_webhook.reply_http_client`, the client is removed from the container, which still builds. To replace the transport, for example in an end-to-end test of the application, define the service id yourself; the application's definition wins over the bundle's alias:

```yaml
# config/services.yaml
when@test:
    services:
        dmstr_webhook.reply_http_client:
            class: Symfony\Component\HttpClient\MockHttpClient
            arguments: ['@App\Tests\GitlabResponses']   # a callable that answers each request
```

**Connection contract.** The endpoint's `replyConnection` is an `ApiConfiguration` of `dmstr/api-configuration-bundle` with the `type` `gitlab` and two config keys: `base_url`, the GitLab root URL as an absolute `http` or `https` URL without a path, query or credentials (`https://gitlab.example.com`, a trailing slash is fine; the library appends `/api/v4/…` to the host, so a path prefix would be dropped), and `token`, the access token of the bot user, stored encrypted and decrypted with `ConfigSecrets::decrypt()` only for the request. This is a contract with the GitLab connection schema of the application: the bundle registers no connection type and no schema of its own, so the application's schema for the type `gitlab` must provide these keys and mark `token` as `writeOnly`.

**Errors.** Every failure is an exception under `Dmstr\Webhook\Reply\Gitlab\Exception\`, all extending `GitlabReplyException`:

| Exception | When |
| --- | --- |
| `ReplyConnectionException` | the endpoint has no reply connection, it is not of the type `gitlab`, `base_url` is missing or not an absolute http(s) root URL, or `token` is missing or empty; no request is sent |
| `DiscussionNotFoundException` | `replyToDiscussion()`: GitLab answered 404 (no such project, target or discussion, or the token cannot see it) |
| `DiscussionNotRepliableException` | `replyToDiscussion()`: GitLab answered 400 (the discussion takes no replies) |
| `GitlabRequestFailedException` | every other failure: another HTTP status (`getStatusCode()`), a redirect, a transport error (status null) or a response of an unexpected shape |

No exception of the library or the HTTP client is chained; a message names the operation, the status and at most GitLab's shortened error text, with the token masked if GitLab echoed it.

**No redirects.** Neither the HTTP client (`max_redirects: 0`) nor the library (its redirect plugin is removed) follows a redirect, so a request and its token never go to another host; a 3xx answer fails with `GitlabRequestFailedException`.

**No permission checks.** The client checks no permission and no role. What it may do is bounded by the bot's role in the GitLab project and the scope of its token (`api` for notes); give the bot user only the projects and the role it needs. The caller decides whether an answer is due.

**Logging.** Each request writes one `info` line (success) or one `warning` line (failure) on the channel `webhook` with the operation, the endpoint id, the noteable type, the project, the `iid` and the HTTP status; never the token, the base URL or the note body.

**Not a model tool.** The client is deterministic code for the application's process steps: the application decides what to post where. Do not offer it, or a wrapper that passes model output into its arguments, as a tool to a language model; a model that can choose the project, target and body could post anywhere the bot's token reaches. The answer worker keeps to this: the project, the target and the discussion come from the stored event, and the model's output is only the body, sanitized.

See also: [adapters.md](adapters.md), [answer-worker.md](answer-worker.md)
