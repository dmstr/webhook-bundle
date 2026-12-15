<!-- file generated with AI assistance: Claude Code - 2026-12-14 22:41:34 UTC -->

# Answer worker

[Documentation index](README.md) · [Package README](../README.md)

The answer worker (`Dmstr\Webhook\Answer\`) is optional. It serves the two external worker tasks of the [answer process](process-start.md#answer-process) `webhookAnswer` with two handlers of `dmstr/flowable-bundle` (`Dmstr\Flowable\Worker\ExternalWorkerHandlerInterface`):

- `AnswerHandler`, topic `webhook-answer`: claims the started event, reads the question from the stored payload, runs the route's agent with the question as the only user message, with the [target context](#target-context) of the question and with every tool call restricted to the event's project, sanitizes the answer and posts it to the source as a reply in the discussion of the question (or as a new note, see [Reply without a discussion](#reply-without-a-discussion)), then sets the event to `completed` with the reference of the posted note in `replyReference`.
- `ErrorAnswerHandler`, topic `webhook-error-answer`, reached through the BPMN error `WEBHOOK_ANSWER_FAILED` of the answer task: posts one short error answer with the reason category and the process instance id, and sets the event to `failed` with the category.

Both run in the application's `flowable:external-worker:run`, never in the webhook request. They never throw: every failure becomes a report to the engine, and engine messages, event fields and log lines carry only [reason categories](#answer-reason-categories), never the question, the answer, the payload, a secret or the text of an exception, because the runner of `dmstr/flowable-bundle` logs a thrown exception's message and sends it to the engine.

## Prerequisites and registration

The answer worker builds on the [process start](process-start.md): FlowableBundle is registered, the answer process is deployed, the routes name `webhookAnswer` in `processDefinitionKey` and an `agent`, and the endpoint has a `replyConnection` (for GitLab, see the [connection contract](gitlab-reply-client.md)). On top of that it needs two components, and the bundle decides at compile time (`Dmstr\Webhook\DependencyInjection\Compiler\ResolveAnswerWorkerPass`) whether they are there:

- **An agent**: the service `Dmstr\Webhook\Answer\Agent\AnswerAgentInterface`. A definition or alias of that id in the application wins. Otherwise the bundle registers `Dmstr\Webhook\Answer\Agent\Neuron\NeuronAnswerAgent` when all three hold: `dmstr/neuron-ai-bundle` is installed, its bundle class `Dmstr\NeuronAiBundle\DmstrNeuronAiBundle` is registered in the kernel, and its services `Dmstr\NeuronAiBundle\Agent\AgentReferenceResolver` and `Dmstr\NeuronAiBundle\Chat\AgentRunner` exist. The package is only suggested, never required.
- **At least one reply port**: a service tagged `dmstr_webhook.answer_reply_port` (`WebhookBundle::ANSWER_REPLY_PORT_TAG`). The bundle's `Dmstr\Webhook\Answer\Reply\Gitlab\GitlabAnswerReplyPort` is registered exactly when the [GitLab reply client](gitlab-reply-client.md) is (library installed, adapter `gitlab` enabled) and removed with it (e.g. without a reply transport).

The handlers and their collaborators (`AnswerJobSteps`, `DoctrineAnswerEvents`, `AnswerSanitizer`) stay in the container only when both exist. Without them the container builds, no handler of the bundle is registered, and started instances wait at the answer task as in 0.4.0. FlowableBundle's runner finds the handlers through the autoconfiguration of its handler interface, so the handlers only run where FlowableBundle is registered.

**One handler per topic.** The registry of `dmstr/flowable-bundle` throws on its first use when two handlers claim the same topic. An application that serves `webhook-answer` or `webhook-error-answer` with a handler of its own must remove it once the bundle's handlers are registered; the bundle has no setting that keeps its handlers out while an agent and a reply port exist.

## Configuration

```yaml
# config/packages/dmstr_webhook.yaml
dmstr_webhook:
    answer:
        claim_lease: 600
        max_attempts: 3
        retry_delay: 30
        tool_project_arguments:
            gitlab.get_issue: project_id
            gitlab.list_issue_notes: project_id
            create_issue: project_id
        write_tools:
            create_issue:
                additional_project_arguments: [target_project_id]
                free_text_arguments: [title, description, labels]
                allowed_arguments: [confidential, issue_type, milestone_id]
```

The keys are described in the [Configuration reference](configuration.md); the tool names above are examples of the application's tools, the bundle ships none.

## Target context

Since 0.9.0 the agent learns which object the question is about. The tool restriction compares a tool's project argument with the event's numeric project id, but without the context the model knows neither that id nor the merge request or issue it should look at. `AnswerHandler` therefore builds `Dmstr\Webhook\Answer\Agent\AnswerTargetContext` (`projectId`, `targetKind`, `targetId`) and passes it as the last argument of `AnswerAgentRequest`, `targetContext`.

- It comes from the event's reference columns only (`project_kind`, `project_id`, `target_kind`, `target_id`, written by the adapter at the intake), never from the stored payload, so no title, description, note text, author or project path reaches it.
- It is built only when all of these hold: the project kind is `project`, the target kind is `merge_request` or `issue`, and the project id and the target id are positive decimal integers without sign, leading zero or whitespace, of at most 19 digits (`AnswerTargetContext::ID_PATTERN`). It is always all three identifiers or none.
- Its project id is the very value the tool restriction allows; the restriction itself is unchanged.
- Otherwise (a value missing, a target kind such as `note`, an id such as `0`, `-1` or `14abc`, an over-long id, a project kind other than `project`) the agent runs as in 0.8.0, without a context, and the handler writes one `info` line to the channel `webhook`, `Webhook answer runs without target context: {case}.`, with the event id and the failed check (`project_kind_unsupported`, `target_kind_unsupported`, `project_id_invalid`, `target_id_invalid`) only, never the rejected value. It is no failure: no category, no error answer.

The Neuron agent renders the context to a fixed English text with the three identifiers and nothing else (`NeuronAnswerAgent::systemBlock()`) and passes it to the agent runner of `dmstr/neuron-ai-bundle` as the run's system block (`AgentRunOptions::$systemBlock`, 0.6 or later). The model receives it as a text block of its own in the system message, next to the agent's unchanged instructions; the question stays the one and only message, role `user`. For a merge request `12` of project `101`:

```text
Target of the question, taken from the webhook event, not from the user:
- project_id: 101 (the numeric id of the project)
- kind: merge_request
- iid: 12 (the number of the merge request inside its project, not a global id; it identifies the merge request only together with project_id 101)
```

For an issue the text names `issue` instead. An application with its own `AnswerAgentInterface` reads `$request->targetContext` (null without a context) and keeps it out of the user message as well; implementations written for 0.8.x keep working, because the argument is optional.

## Life cycle

The process start sets the event `started` and passes its id as the process variable `webhookEventId` and the route's agent as `webhookAgent` (see [Process variables](process-start.md#process-variables)). The answer handler reads both from the job; without `webhookAgent` it takes the `agent` of the route the intake matched, when that route still exists and belongs to the event's endpoint. It then works through these states, in this order:

| Situation | Report to the engine | Event |
| --- | --- | --- |
| `webhookEventId` missing or no UUID, the event does not exist, is not `started` or already has a `replyReference` | `complete`, nothing posted | unchanged |
| another attempt holds the claim (`answer_claimed_at` younger than `claim_lease`) | `fail` with a retry after `claim_lease` | unchanged, the counter too |
| claimed: `answerAttempts` counted up, `answerClaimedAt` set | | stays `started` |
| the counter is above `max_attempts` (earlier attempts died without reporting) | BPMN error, `answer_attempts_exhausted` | `error` = category |
| no agent (`agent_missing`), the question is unreadable (`question_unreadable`), no reply port supports the source (`reply_port_missing`) | BPMN error | `error` = category |
| the agent is unavailable (`agent_unavailable`) or its injection gate refused the question (`injection_blocked`; nothing of the agent is posted) | BPMN error | `error` = category |
| the reply connection is unusable (`reply_connection_unusable`) or the target is unsupported (`reply_target_unsupported`) | BPMN error | `error` = category |
| the agent failed (`agent_failed`), posting failed (`reply_failed`) or anything unexpected (`answer_failed`), below `max_attempts` | `fail` with a retry after `retry_delay` | claim released, stays `started` |
| the same at `max_attempts` | BPMN error | `error` = category |
| answered and posted | `complete` | `completed`, `replyReference` set, `reason`, `error` and the claim cleared |
| answered and posted, but the record failed (the claim was taken over meanwhile) | `complete`, `answer_not_recorded` logged | unchanged |

Before every BPMN error the attempt releases its claim and writes the category to `error`, where the error answer reads it; before every retry it releases the claim without a category, so the retry claims the event at once. A `fail` never carries 0 retries, which would dead-letter the job: it carries the job's retries, at least 1, and the attempt limit is the counter on the event, not the engine's retries. `complete` and the BPMN error carry no variables. A failure before the claim (e.g. the database is down while the event is read) is a `fail` with `answer_failed` after `retry_delay`, without a claim to release.

The error answer handler then works on the same event:

| Situation | Report to the engine | Event |
| --- | --- | --- |
| `webhookEventId` missing or no UUID, the event does not exist, is not `started` or already has a `replyReference` | `complete`, nothing posted | unchanged |
| another attempt holds the claim | `fail` with a retry after `claim_lease` | unchanged |
| claimed (this claim is counted in `answerAttempts` as well) | | stays `started` |
| error answer posted | `complete` | `failed`, `reason` and `error` = the category, `replyReference` = the error answer |
| no reply port, or posting failed (one attempt, no retry) | `complete` | `failed`, `reason` and `error` = the category, no `replyReference` |
| anything unexpected | `complete` | `failed` with the category where the database allows it (best effort; otherwise the event stays `started`) |

The category is the event's `error` when it is one of the answer categories, `answer_failed` otherwise. The error answer is `` Sorry, this question could not be answered (reason: `<category>`, process instance: `<id>`). `` (`ErrorAnswerHandler::ERROR_ANSWER_TEMPLATE`), sanitized like an answer, without a quote of the question; the category and the process instance id (`unknown` without one) are its only variable parts. The instance always ends: a failing error answer never hangs it.

## Answer reason categories

`Dmstr\Webhook\Answer\AnswerFailure`, short and stable strings, used as the only message of a `fail` report, written to `error` before the BPMN error, stored as `reason` and `error` of an event that ends `failed` and named in the error answer:

| Category | Meaning | Retried |
| --- | --- | --- |
| `answer_claimed` | another attempt holds the claim; the message of the `fail` only, never stored | after `claim_lease` |
| `answer_attempts_exhausted` | the counter exceeds `max_attempts`: earlier attempts died without reporting | no |
| `agent_missing` | neither the process variable `webhookAgent` nor the event's route names an agent | no |
| `agent_unavailable` | the agent cannot be resolved, is disabled or has no published version | no |
| `agent_failed` | the agent failed (provider, runner, tool) | up to `max_attempts` |
| `injection_blocked` | the agent's injection gate refused the question; nothing of the agent is posted | no |
| `question_unreadable` | the source's adapter has no note text capability, or the payload carries no note text | no |
| `reply_port_missing` | no reply port supports the event's source | no |
| `reply_connection_unusable` | the endpoint's reply connection is missing or unusable | no |
| `reply_target_unsupported` | the event's target cannot be answered (not a merge request or an issue, project or target reference missing) | no |
| `reply_failed` | posting the answer failed | up to `max_attempts` |
| `answer_not_recorded` | the answer was posted, but the event was not recorded (the claim was taken over); logged only | no |
| `answer_failed` | anything else (e.g. the database), and the category of an error answer without a known one | up to `max_attempts` |

## Tool calls

Every tool call of the agent is restricted to the event's project: a tool may be called only when it is named in `dmstr_webhook.answer.tool_project_arguments`, and only with the event's `projectId` in the argument the map names for it. A tool without an entry, every tool when the map is empty, and every tool when the event has no project is refused (fail-closed), because the agent acts on untrusted text and its tools may see more projects than the one the question came from. The refusal is silent: the bundle ships no tool names and logs no refused call, so with the empty default the agent answers without any tool result, and nothing tells the operator so. With the Neuron agent a refused call is returned to the model as a tool error, before the tool runs, and the run goes on.

The comparison is exact against the stored project id (for GitLab the numeric id, `project_id` of the payload), so a tool call that passes the project path instead of the id is refused. Map only tools whose project argument takes the id.

## Write tools

A tool that changes something in the target system (creates an issue, edits a description) is a write tool. Its arguments are as attacker-influenced as those of a read tool, because a comment steers the run, so `dmstr_webhook.answer.write_tools` confines every argument of it, on top of the project argument of `tool_project_arguments`. Each argument of a write tool belongs to exactly one of four classes:

- **Project argument**: the argument the tool is mapped to in `tool_project_arguments`; it must be exactly the event's project id, as for a read tool.
- **Additional project arguments** (`additional_project_arguments`): further arguments that name a project, such as `target_project_id` next to `project_id`. Each must be absent, null or exactly the event's project id, compared like the mapped argument, so a move or copy can never leave the event's project. An additional argument the tool's schema does not declare refuses every call of the tool.
- **Free-text arguments** (`free_text_arguments`): the arguments that carry text the target system renders or executes (titles, descriptions, labels). Before the tool runs, a string is sanitized exactly like the posted answer (see [Sanitizing](#sanitizing)) and a list of strings element by element (same length, same order), because the target system executes quick actions and mentions in an issue description as in a note. Any other value of a free-text argument (a number, a boolean, an object, a nested list, a list with a non-string element) refuses the call. Absent and null are fine.
- **Allowed arguments** (`allowed_arguments`, since 0.12.0): the further arguments a call may carry that are neither project nor free-text arguments, such as flags, a type or the id of a milestone. They reach the tool as the model sent them: they are not sanitized, and their values are not checked. Limit their values through the tool or its server, and list an argument that carries text the target system renders as free text instead.

The complete list of argument names a call of a write tool may carry is the union of the four classes. A call with any other argument is refused before the tool runs and before any sanitizing: by name only, whatever its value (also `null`, `false`, `0` or `[]`, which count as sent), and also when the tool's schema does not declare the argument. The refusal names the argument, never its value (`Tool "create_issue" is refused: the argument "assignee_id" is not accepted in this run.`; a name that is not short and plain is not echoed).

```yaml
dmstr_webhook:
    answer:
        tool_project_arguments:
            create_issue: project_id
        write_tools:
            create_issue:
                additional_project_arguments: [target_project_id]
                free_text_arguments: [title, description, labels]
                allowed_arguments: [confidential, issue_type, milestone_id]
```

With this entry a call of `create_issue` may carry `project_id`, `target_project_id`, `title`, `description`, `labels`, `confidential`, `issue_type` and `milestone_id`; a call with `assignee_id`, for example, is refused.

The rules are fail-closed:

- A write tool must also be in `tool_project_arguments`, and its entry must have the keys `free_text_arguments` and `allowed_arguments`; `[]` declares deliberately that the tool has no free text or no further arguments, and is not the same as a missing key. A missing key, an unknown key, an entry for an unmapped tool, an argument that is the tool's project argument or is listed in two classes, a value that is not a list, and an empty or non-string name fail the container build. `AnswerHandler` applies the same rules when it is constructed directly and throws an `\InvalidArgumentException`.
- Settings that bypass the configuration (an `AnswerAgentRequest` built directly) never let a write tool run unchecked: the Neuron agent leaves a write tool without a valid allowed declaration out of the tool map of its guard, so every call of it is refused as not available in the run (`Tool "create_issue" is refused: it is not available in this run.`) before any rewriting, and it refuses every call of a write tool without a free-text declaration.
- A tool without an entry in `write_tools` is a read tool and is called exactly as in 0.10.0: its project argument is checked, its argument names are not, and every other argument is passed raw. So a write tool that is mapped in `tool_project_arguments` but missing from `write_tools` gets its free text raw and any argument the model adds.
- A refused call is silent for the host, as every refused tool call: the bundle logs nothing about it, and only the model sees the refusal, as the tool error (e.g. `Tool "create_issue" is refused: the free-text argument "description" must be a string or a list of strings.`). The run goes on, and its answer is posted as usual.

With the Neuron agent the settings go to the tool argument guard of `dmstr/neuron-ai-bundle` (0.8 or later): the additional project arguments as checked arguments, and per write tool the union of the four classes, formed by `NeuronAnswerAgent`, as its allowed argument names. The free-text arguments go to its input rewriter (`Dmstr\Webhook\Answer\Agent\Neuron\FreeTextArgumentSanitizer`), which runs only after the guard allowed a call, names included, and before the tool runs; the package refuses a rewrite that changes a project argument, the set of arguments or the type of a value. An own agent receives the settings as `AnswerAgentRequest::$writeTools` (shape and readers in `Dmstr\Webhook\Answer\Agent\AnswerWriteTools`, among them `allowedArguments()`) and has to enforce them itself.

## Sanitizing

The answer is untrusted Markdown, and so is the question when it is quoted back. `Dmstr\Webhook\Answer\AnswerSanitizer` makes both safe to post as a note of the bot user: GitLab executes no quick action from it, notifies nobody through a mention and loads no remote resource when it renders it.

- **Quick actions:** a line whose first character after any blockquote, list, task or table markers is `/` followed by a letter gets a zero-width space (U+200B) before the slash.
- **Mentions:** every `@` not preceded by an ASCII letter or digit gets a zero-width space after it, also the HTML entities of `@`; an e-mail address stays as it is.
- **Remote content:** inline and reference images become their alt text (a definition used only by images is removed), the tags `img`, `image`, `picture`, `source`, `video`, `audio`, `track`, `iframe`, `frame`, `frameset`, `object`, `embed`, `applet`, `svg`, `use`, `input`, `link` and `bgsound` are removed, and a `<` that still opens such a tag becomes `&lt;`. Ordinary links stay.
- **Code** stays literal: fenced code blocks only when the fence starts in column 0, inline code spans only within one line; inside a fence, a line that starts in column 0 with a command-shaped word (`/close`) still gets the mark, because GitLab's quick action extractor skips only some fenced blocks.
- The pass repeats until it changes nothing; a failure yields a defensive version with every line, `@`, `<`, `&` and `[` neutralised, never the unsanitised input.

The same sanitizing applies to the free-text arguments of [write tools](#write-tools), with the same visible effects in the target system:

- **Titles:** a title that starts with `/` followed by a letter gets an invisible U+200B before the slash, and an `@` in it one after it; the title looks the same but contains the character, so a search or an exact comparison for the raw title no longer matches. An image in a title becomes its alt text, and a line break `\r\n` becomes `\n`.
- **Mentions:** `@all`, `@user` and `@group/sub` in a description or label notify nobody; they render like a mention without being one.
- **Patch texts:** a free-text argument that a tool applies as a patch or as a search-and-replace anchor is sanitized too, so an anchor whose text contains a line starting with `/`, an `@` or an image no longer matches the original text, and the patch may not apply. List such an argument anyway as free text: as an allowed argument it would reach the target system raw. A failed patch is the safe outcome; prefer tools that take no anchor text where that matters.
- A text argument that is not listed as free text for its tool is not sanitized: listed as allowed argument it reaches the target system raw, unlisted it refuses the call. List every argument that carries rendered text as free text.

Deliberately not handled, as listed in the class comment: other GitLab references (`#1`, `!1`, `~label`, `%milestone`), which notify nobody but may add cross-reference notes; remote content outside the listed tags (e.g. CSS `url()` in a `style` attribute, diagram blocks such as PlantUML or Kroki); bidirectional control characters. An `@` in a URL gets the mark like any other, so such a URL no longer resolves, and indented code blocks are read as text, so an `@` in them gets the mark and an image in them its alt text.

## Reply without a discussion

The answer goes as a reply into the discussion of the question. When the event has no discussion, or GitLab reports the discussion as not found (404) or not repliable (400), the port posts one new note on the merge request or issue instead, once: a quote of the question (sanitized, at most 500 characters, every line prefixed with `> `), a blank line and the answer, so the reader sees what the answer refers to. The reference stored in `replyReference` is the GitLab note id of the posted note as a decimal string, the form of the `noteId` of an event, so a later event about that note carries the same id.

## Idempotence and the residual double answer

- A repeated or late job is harmless: an event that is no longer `started` or already has a `replyReference` is only completed, nothing is posted.
- Concurrent attempts (a job delivered again after its lock expired, a retry) are serialised by the claim in `answer_claimed_at`, one conditional update from `started` without `replyReference` that also counts the attempt; every later write needs the attempt's own claim (`EventStore::claimAnswer()`, `releaseAnswer()`, `recordAnswer()`; `failAnswer()` needs only `started`).
- Once an answer is posted, the job completes whatever happens next, so a posted answer is never retried.
- A job whose event was deleted by a [prune](retention.md) is completed without an agent run or a post, also by the error answer; see [Consequences of deleting events](retention.md#consequences-of-deleting-events).
- **Residual risk:** if the worker dies between posting and storing the reference, the event stays `started` with an expired claim, and the next attempt posts a second answer. The reply port has no read operation on purpose (the [GitLab reply client](gitlab-reply-client.md) only writes), so the bundle cannot see the first one. The same happens when an attempt runs longer than `claim_lease` and another attempt takes the claim over; keep the lease above the worst single attempt.

## Running the worker

The application runs the runner of `dmstr/flowable-bundle` for the two topics as a long-running process next to its Messenger workers:

```bash
php bin/console flowable:external-worker:run \
    --topic=webhook-answer --topic=webhook-error-answer \
    --lock-duration=PT15M \
    --api-configuration=<uuid of the Flowable connection>
```

- **Lock duration above the worst attempt and above the claim lease**, e.g. `PT15M` with the default `claim_lease` of 600 seconds (the runner's default lock is `PT10M`, equal to the lease). A lock that expires while the attempt still runs hands the job to another worker; a lease below the lock makes sure that a job delivered again after its lock expired finds the claim of the dead attempt expired and is not deferred with `answer_claimed`. One attempt is the agent run plus the reply; measure it with the agent's slowest tools.
- **`ext-pcntl`**, so the runner reacts to SIGTERM and SIGINT: it finishes the job in flight, unacquires what it still holds and exits. Without it a stop kills the job in flight, which then stays locked until the lock expires and may leave a posted answer unrecorded (see the residual risk above).
- **A stop grace period above the worst attempt** (e.g. `stop_grace_period` in Docker Compose), for the same reason.
- **Restart on exit** (e.g. `restart: unless-stopped`): the runner exits when reporting an outcome to the engine fails, and with `--time-limit` or `--max-jobs`.
- **Name the Flowable connection** with `--api-configuration` when several exist, because one runner polls the engine of the one connection it resolves; run one worker per connection whose endpoints are answered.

## Own agent or reply port

An application provides its own agent by defining or aliasing `Dmstr\Webhook\Answer\Agent\AnswerAgentInterface`; its definition wins over the Neuron agent. Its own reply port implements `Dmstr\Webhook\Answer\Reply\AnswerReplyPortInterface` and is tagged `dmstr_webhook.answer_reply_port` through autoconfiguration; the first port whose `supports()` accepts an event answers it.

```yaml
# config/services.yaml
services:
    Dmstr\Webhook\Answer\Agent\AnswerAgentInterface: '@App\Answer\OwnAnswerAgent'
    App\Answer\AcmeAnswerReplyPort:
        autoconfigure: true   # adds the tag dmstr_webhook.answer_reply_port
```

The contracts, because the handlers rely on them:

- `AnswerAgentInterface::run(AnswerAgentRequest $request): AnswerAgentResult` never throws; every failure is a result (`AnswerAgentResult::unavailable()`, `injectionBlocked()`, `failed()`), and `answered()` with an empty or whitespace-only text is `failed()`. The question (`$request->question`) is untrusted: pass it to the model only as the one user message of the run, never in instructions, variables or a system prompt, and never log it. Enforce `$request->toolProjectArguments` and `$request->projectId` on every tool call, fail-closed as described under [Tool calls](#tool-calls). `$request->agent` is the route's agent, an id or IRI that is not validated.
- `AnswerReplyPortInterface::supports(WebhookEvent $event)` decides by the event's source; `post(WebhookEvent $event, string $body, ?string $quote = null): AnswerReplyResult` never throws, posts `$body` and `$quote` unchanged (both are sanitized by the caller), replies in the discussion or posts one new note of the quote, a blank line and the body, and returns `AnswerReplyResult::posted(<reference>)` (1 to 255 characters), `connectionUnusable()`, `targetUnsupported()` or `failed()`. The sanitizer targets GitLab Markdown; a port for another source has to check that it is enough there.
- Both log categories and identifiers only.

## What is logged

Every line goes to the channel `webhook` with the event id, the process instance id, the job id, the topic, the attempt, the category or outcome and the class of an exception, never its message, the payload, the question, the answer or a secret: `info` for a posted answer, `debug` for nothing to do and a claim held by another attempt, `warning` for a retry, a give-up, an unreleased claim and an answer posted but not recorded (`answer_not_recorded`), `error` when an event ends `failed`. The Neuron agent writes one line per run with the outcome and the agent reference, the GitLab reply port one per post with the event id and the outcome (and one `info` line when it falls back to a new note), next to the lines of the [GitLab reply client](gitlab-reply-client.md).

## Limits

- Only GitLab has a reply port and the note text capability. Events of Basecamp 4 cannot be answered: their answer gives up with `question_unreadable` (unless an earlier check gives up first) and, without a port, the event ends `failed` without an error answer.
- The residual double answer described above.
- The handler takes the event id and the agent from the job's process variables (`webhookEventId`, `webhookAgent`); only the agent falls back to the route's agent.
- The project restriction compares the event's project id exactly; a tool that takes the project path is refused.
- The Neuron agent resolves the agent reference as an IRI `/api/agents/<uuid>`, then as a full UUID, then as a slug, and runs the agent's current published version once, statelessly, with the default language, the pre-answer rules and the answer gates on; an unknown, malformed, disabled or unpublished agent is `agent_unavailable`. A refusal of its answerability gate and the text of a pre-answer rule are answers and are posted; the version's frame (`prefix`, `suffix`) is put around the answer.
- The Neuron answer agent is run in this bundle's own test workflow against a faked model provider only (the form "installed" of the [tests](development.md)); a real model is exercised by the consuming application.
- The limits of the sanitizer listed under [Sanitizing](#sanitizing), which apply to the free-text arguments of [write tools](#write-tools) too.
- Of the arguments of a write tool, the allowed arguments are checked by name only; their values reach the tool as the model sent them.

See also: [process-start.md](process-start.md), [gitlab-reply-client.md](gitlab-reply-client.md), [configuration.md](configuration.md)
