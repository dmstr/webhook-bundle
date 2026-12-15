<?php

// file generated with AI assistance: Claude Code - 2026-11-27 21:41:27 UTC

declare(strict_types=1);

namespace Dmstr\Webhook;

use Dmstr\Flowable\FlowableBundle;
use Dmstr\Webhook\Adapter\AsWebhookAdapter;
use Dmstr\Webhook\Adapter\GitlabParser;
use Dmstr\Webhook\Answer\Agent\AnswerAgentInterface;
use Dmstr\Webhook\Answer\Agent\AnswerWriteTools;
use Dmstr\Webhook\Answer\Agent\Neuron\NeuronAnswerAgent;
use Dmstr\Webhook\Answer\AnswerEventsInterface;
use Dmstr\Webhook\Answer\AnswerHandler;
use Dmstr\Webhook\Answer\AnswerJobSteps;
use Dmstr\Webhook\Answer\AnswerSanitizer;
use Dmstr\Webhook\Answer\DoctrineAnswerEvents;
use Dmstr\Webhook\Answer\ErrorAnswerHandler;
use Dmstr\Webhook\Answer\Reply\AnswerReplyPortInterface;
use Dmstr\Webhook\Answer\Reply\Gitlab\GitlabAnswerReplyPort;
use Dmstr\Webhook\Classifier\Agent\ClassifierAgentInterface;
use Dmstr\Webhook\Classifier\Agent\Neuron\NeuronClassifierAgent;
use Dmstr\Webhook\Classifier\ClassificationCatchUp;
use Dmstr\Webhook\Classifier\ClassificationFailureListener;
use Dmstr\Webhook\Classifier\ClassifierMessageBuilder;
use Dmstr\Webhook\Classifier\ClassifyEvent;
use Dmstr\Webhook\Classifier\ClassifyEventHandler;
use Dmstr\Webhook\Classifier\EventClassifier;
use Dmstr\Webhook\DependencyInjection\Compiler\RemoveDisabledAdaptersPass;
use Dmstr\Webhook\DependencyInjection\Compiler\RemoveReplyClientsWithoutTransportPass;
use Dmstr\Webhook\DependencyInjection\Compiler\ResolveAnswerWorkerPass;
use Dmstr\Webhook\DependencyInjection\Compiler\ResolveClassifierPass;
use Dmstr\Webhook\DependencyInjection\OptionalLibraries;
use Dmstr\Webhook\Intake\DeliveryHandlerInterface;
use Dmstr\Webhook\Process\Flowable\FlowableProcessEngine;
use Dmstr\Webhook\Process\MissingProcessEngine;
use Dmstr\Webhook\Process\ProcessEngineInterface;
use Dmstr\Webhook\Process\Start\ProcessStartCatchUp;
use Dmstr\Webhook\Process\Start\ProcessStarter;
use Dmstr\Webhook\Process\Start\StartProcess;
use Dmstr\Webhook\Reply\Gitlab\GitlabReplyClient;
use Dmstr\Webhook\Retention\WebhookEventPruner;
use Gitlab\Client as GitlabClient;
use Symfony\Component\Config\Definition\Configurator\DefinitionConfigurator;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\DependencyInjection\ChildDefinition;
use Symfony\Component\DependencyInjection\Compiler\PassConfig;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\HttpKernel\Bundle\AbstractBundle;

use function Symfony\Component\DependencyInjection\Loader\Configurator\service;
use function Symfony\Component\DependencyInjection\Loader\Configurator\tagged_iterator;

/**
 * Incoming webhooks: one {@see Entity\WebhookEndpoint} per URL slug and
 * source, and one {@see Entity\WebhookEvent} per accepted delivery.
 *
 * The bundle provides
 *  - the endpoint entity with its audited admin CRUD
 *    (`/api/admin/webhook_endpoints`, permission `webhook:endpoint:manage`),
 *    the secret encrypted with {@see \Dmstr\ApiPlatformUtils\Service\CredentialEncryption}
 *    and masked in every response ({@see Secret\WebhookEndpointSecrets});
 *  - the event entity with its read-only admin list
 *    (`/api/admin/webhook_events`, permission `webhook:event:read`), the
 *    payload excluded from every serialization group; the payload of one
 *    event only through its own operation
 *    (`GET /api/admin/webhook_events/{id}/payload`, permission
 *    `webhook:event:read_payload`, console twin `webhook:event:payload`);
 *  - the retention of events ({@see WebhookEventPruner}): the deletion of
 *    events received before the retention, through
 *    `POST /api/admin/webhook_events/prune` (permission
 *    `webhook:event:prune`), the console twin `webhook:event:prune` and the
 *    message {@see Retention\PruneWebhookEvents}, which the bundle does not
 *    route (the application routes and schedules it);
 *  - the migrations of both tables (namespace `Dmstr\Webhook\Migrations`);
 *  - the permissions of {@see Security\WebhookPermissions}, announced at the
 *    container tag `za7_core.permission`;
 *  - the log channel `webhook` (when MonologBundle is registered);
 *  - the adapter switch: services marked with {@see Adapter\AsWebhookAdapter}
 *    are tagged `dmstr_webhook.adapter` and removed from the container
 *    when their source is not enabled ({@see RemoveDisabledAdaptersPass});
 *  - the intake `POST /webhook/{slug}/{secret?}` (route `dmstr_webhook_intake`,
 *    config/routes.yaml; {@see Intake\WebhookIntake}) and its console twin
 *    `webhook:deliver`, with the adapters `passthrough` (header token),
 *    `passthrough_path` (secret path segment), `standard_webhooks`
 *    (signature), `gitlab` (header token, notes, merge requests and tag
 *    pushes with an event context) and `basecamp4` (secret path segment,
 *    every project webhook event with an event context), and the hand-off seam
 *    {@see DeliveryHandlerInterface}
 *    (tag `dmstr_webhook.delivery_handler`, no implementation shipped);
 *  - a Monolog processor that masks the secret path segment and secret
 *    header values in every log record ({@see Log\WebhookSecretRedactionProcessor});
 *  - the GitLab reply client ({@see GitlabReplyClient}), only when
 *    m4tthumphrey/php-gitlab-api is installed and the adapter `gitlab` is
 *    enabled ({@see self::loadsOptionalComponent()}); its HTTP transport is
 *    the service {@see self::REPLY_HTTP_CLIENT}, by default an alias of
 *    `http_client`, which a host may define itself (e.g. a `MockHttpClient`
 *    in its tests). Without a transport the client is removed
 *    ({@see RemoveReplyClientsWithoutTransportPass});
 *  - the process engine port {@see ProcessEngineInterface} (autowire the
 *    interface): {@see FlowableProcessEngine} over dmstr/flowable-bundle when
 *    FlowableBundle is registered in the kernel
 *    ({@see self::registersFlowableEngine()}), otherwise
 *    {@see MissingProcessEngine}, whose every call fails with the reason
 *    `engine_port_missing`. A hard Composer dependency is no registration:
 *    FlowableBundle's services need MonologBundle (its channel `flowable`),
 *    so nothing of it is referenced in a kernel without it;
 *  - the asynchronous process start of routed events: the intake dispatches
 *    one {@see StartProcess} message (the event id only) per event that
 *    became `routed`, {@see Process\Start\StartProcessHandler} claims the
 *    event, checks the engine for an instance of an earlier attempt, starts
 *    the route's process and records it ({@see Process\Start\ProcessStarter}),
 *    and {@see Process\Start\ProcessStartFailureListener} sets the event to
 *    `failed` when Messenger gives the message up. The bundle prepends
 *    `framework.messenger` ({@see self::messengerConfig()}): the routing of
 *    {@see StartProcess} to the transport {@see self::TRANSPORT}, and that
 *    transport with the DSN {@see self::DEFAULT_TRANSPORT_DSN} only when the
 *    application defines no transport of that name. The default keeps
 *    messages in the memory of the process that dispatched them: an
 *    application must define the transport `webhook` itself with a durable
 *    DSN (e.g. `doctrine://default?queue_name=webhook`, with
 *    symfony/doctrine-messenger) and a worker that consumes it; until then
 *    routed events wait for the catch-up of routed events. Never `sync://`:
 *    the start must not run in the request.
 *  - the classifier fallback of the mode `process` (optional): an event no
 *    route rule matched on an endpoint with a classifier agent becomes
 *    `classifying` in the intake, which dispatches one {@see ClassifyEvent}
 *    (the event id only, routed to {@see self::TRANSPORT} like the start
 *    message); {@see ClassifyEventHandler} claims the event, asks the agent
 *    {@see ClassifierAgentInterface} once ({@see EventClassifier}) and routes
 *    or ignores it, and {@see ClassificationFailureListener} ignores it
 *    (`classifier_failed`) when Messenger gives the message up. The worker
 *    is in the container only when a {@see ClassifierAgentInterface}
 *    service exists ({@see ResolveClassifierPass}): the host's own
 *    definition or alias of that id wins; otherwise {@see NeuronClassifierAgent}
 *    under the same conditions as {@see NeuronAnswerAgent} (below). The
 *    catch-up of the process start also catches up the classification
 *    ({@see ClassificationCatchUp}).
 *
 * Configuration (`dmstr_webhook`), published as container parameters:
 *  - `adapters`: map source => enabled flag; `passthrough` is enabled
 *    unless set to false, every other source is disabled unless set to
 *    true. Parameters `dmstr_webhook.adapters` (the full map) and
 *    `dmstr_webhook.enabled_adapters` (list of enabled source names).
 *  - `body_cap`: default maximum request body in bytes for endpoints without
 *    their own cap, at most 1 MiB (1048576), the cap of the reverse proxy.
 *    Parameter `dmstr_webhook.body_cap`.
 *  - `rate_limit`: default deliveries per minute and endpoint for endpoints
 *    without their own limit. Parameter `dmstr_webhook.rate_limit`.
 *  - `catch_up.min_age`, `catch_up.max_age`: the window of the catch-up of
 *    routed events without process instance ({@see ProcessStartCatchUp},
 *    command `webhook:process:catch-up`), the age since the event was
 *    received in seconds: at least 300 (5 minutes) and at most 86400 (24
 *    hours) by default. `max_age` must exceed `min_age` and the lease of a
 *    start claim ({@see ProcessStarter::LEASE_SECONDS}): a claim blocks the
 *    catch-up until it expired, so a shorter window would never reach an
 *    event whose start attempt died. Parameters
 *    `dmstr_webhook.catch_up.min_age` and `dmstr_webhook.catch_up.max_age`.
 *    The bundle ships no schedule: the application runs
 *    {@see ProcessStartCatchUp::run()} itself (e.g. from a Scheduler
 *    message handler).
 *  - `retention.days`: how many days events are kept by default
 *    ({@see WebhookEventPruner}), at least 1 and at most
 *    {@see WebhookEventPruner::MAX_DAYS}, 90 by default. Parameter
 *    `dmstr_webhook.retention.days`.
 *  - `answer.claim_lease`, `answer.max_attempts`, `answer.retry_delay`,
 *    `answer.tool_project_arguments`, `answer.write_tools`: the settings of
 *    the answer worker, bound to the arguments of the same name of
 *    {@see AnswerHandler} (and `claim_lease` of {@see ErrorAnswerHandler});
 *    not published as parameters. The tool map is empty by default and the
 *    bundle ships no tool names: an empty map refuses every tool call of the
 *    agent. `write_tools` (empty by default, since 0.11.0) marks tools of the
 *    tool map as write tools, with their additional project arguments,
 *    their free-text arguments and (mandatory since 0.12.0) their allowed
 *    arguments ({@see AnswerWriteTools}), one class per argument; a call of
 *    a write tool with an argument of no class is refused. It is validated
 *    in every form, with or without dmstr/neuron-ai-bundle.
 *  - `classifier.claim_lease`: seconds the claim of a classification attempt
 *    blocks other attempts (default {@see EventClassifier::DEFAULT_CLAIM_LEASE},
 *    longer than one model call, shorter than `catch_up.max_age`); bound to
 *    the classifier and the catch-up of the classification, not published
 *    as a parameter.
 *
 * The answer worker (optional; external worker handlers of the topics
 * `webhook-answer` and `webhook-error-answer` of the shipped BPMN,
 * {@see AnswerHandler}, {@see ErrorAnswerHandler}): FlowableBundle's
 * runner picks the handlers up through the autoconfiguration of its
 * handler interface. They are in the container only when an agent and a
 * reply port are there ({@see ResolveAnswerWorkerPass}):
 *  - the agent is the service {@see AnswerAgentInterface}: the host's own
 *    definition or alias of that id wins; otherwise {@see NeuronAnswerAgent}
 *    when dmstr/neuron-ai-bundle is installed, its bundle is registered in the
 *    kernel and its `AgentRunner` and `AgentReferenceResolver` services exist
 *    ({@see self::loadsNeuronAgent()}, the services checked by the pass);
 *  - reply ports are the services tagged {@see self::ANSWER_REPLY_PORT_TAG}
 *    (every autoconfigured {@see AnswerReplyPortInterface}, so a host adds
 *    its own); the bundle's {@see GitlabAnswerReplyPort} is registered
 *    exactly with the GitLab reply client, and removed with it.
 *
 * @phpstan-import-type ConfiguredWriteToolMap from AnswerWriteTools
 */
final class WebhookBundle extends AbstractBundle
{
    public const string ADAPTER_TAG = 'dmstr_webhook.adapter';
    /** Tag of the {@see DeliveryHandlerInterface} services (autoconfigured). */
    public const string DELIVERY_HANDLER_TAG = 'dmstr_webhook.delivery_handler';
    /** Tag of the {@see AnswerReplyPortInterface} services of the answer worker (autoconfigured). */
    public const string ANSWER_REPLY_PORT_TAG = 'dmstr_webhook.answer_reply_port';
    public const string LOG_CHANNEL = 'webhook';
    /** Source that is enabled unless the configuration switches it off. */
    public const string DEFAULT_ADAPTER = 'passthrough';
    /** Hard upper bound of every body cap: the request body limit of the reverse proxy. */
    public const int MAX_BODY_CAP = 1048576;
    public const int DEFAULT_RATE_LIMIT = 60;
    /**
     * Service id of the HTTP transport of the reply clients: an alias of
     * FrameworkBundle's `http_client` unless the host defines this id itself.
     */
    public const string REPLY_HTTP_CLIENT = 'dmstr_webhook.reply_http_client';
    /** Name of the Messenger transport of the process start ({@see StartProcess}). */
    public const string TRANSPORT = 'webhook';
    /**
     * DSN of the transport {@see self::TRANSPORT} when the application
     * defines none: in memory, so the container builds without
     * symfony/doctrine-messenger and the start never runs in the request;
     * not durable, see the class comment.
     */
    public const string DEFAULT_TRANSPORT_DSN = 'in-memory://';
    /**
     * The bundle class of dmstr/neuron-ai-bundle, the package of the default
     * answer agent: its marker for {@see OptionalLibraries} and its entry in
     * `kernel.bundles`. A string, because the package is only suggested.
     */
    public const string NEURON_BUNDLE = 'Dmstr\\NeuronAiBundle\\DmstrNeuronAiBundle';

    protected string $extensionAlias = 'dmstr_webhook';

    /**
     * @param OptionalLibraries $optionalLibraries decides which suggested libraries count as installed
     */
    public function __construct(
        private readonly OptionalLibraries $optionalLibraries = new OptionalLibraries(),
    ) {
    }

    public function configure(DefinitionConfigurator $definition): void
    {
        $definition->rootNode()
            ->children()
                ->arrayNode('adapters')
                    ->info('Enabled flag per source adapter, e.g. {passthrough: true, gitlab: true}. "passthrough" is on unless set to false; every other source is off unless set to true. A disabled adapter registers no service.')
                    ->useAttributeAsKey('source')
                    ->booleanPrototype()->end()
                    ->defaultValue([])
                ->end()
                ->integerNode('body_cap')
                    ->info('Default maximum request body in bytes for endpoints without their own cap; at most 1048576 (1 MiB), the limit of the reverse proxy.')
                    ->min(1)
                    ->max(self::MAX_BODY_CAP)
                    ->defaultValue(self::MAX_BODY_CAP)
                ->end()
                ->integerNode('rate_limit')
                    ->info('Default number of deliveries per minute and endpoint for endpoints without their own limit.')
                    ->min(1)
                    ->defaultValue(self::DEFAULT_RATE_LIMIT)
                ->end()
                ->arrayNode('catch_up')
                    ->info('Window of the catch-up of routed events without process instance (ProcessStartCatchUp, command webhook:process:catch-up), in seconds of age since the event was received.')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->integerNode('min_age')
                            ->info('Minimum age: a younger event is left to its first dispatch.')
                            ->min(1)
                            ->defaultValue(ProcessStartCatchUp::DEFAULT_MIN_AGE)
                        ->end()
                        ->integerNode('max_age')
                            ->info('Age limit: an older event is never started by the catch-up. Greater than min_age and than the lease of a start claim (600 seconds).')
                            ->min(1)
                            ->defaultValue(ProcessStartCatchUp::DEFAULT_MAX_AGE)
                        ->end()
                    ->end()
                    ->validate()
                        ->ifTrue(static fn (array $catchUp): bool => $catchUp['max_age'] <= $catchUp['min_age'])
                        ->thenInvalid('The age limit max_age must be greater than the minimum age min_age: %s.')
                    ->end()
                    ->validate()
                        ->ifTrue(static fn (array $catchUp): bool => $catchUp['max_age'] <= ProcessStarter::LEASE_SECONDS)
                        ->thenInvalid('The age limit max_age must be greater than the lease of a start claim ('.ProcessStarter::LEASE_SECONDS.' seconds), or an event whose start attempt died is never caught up: %s.')
                    ->end()
                ->end()
                ->arrayNode('classifier')
                    ->info('Settings of the classifier worker (the fallback of the mode process for events no route rule matched).')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->integerNode('claim_lease')
                            ->info('Seconds the claim of a classification attempt blocks other attempts; longer than one model call and shorter than catch_up.max_age. The claim of an attempt that died expires after it.')
                            ->min(1)
                            ->defaultValue(EventClassifier::DEFAULT_CLAIM_LEASE)
                        ->end()
                    ->end()
                ->end()
                ->arrayNode('retention')
                    ->info('Retention of webhook events (WebhookEventPruner, command webhook:event:prune, message PruneWebhookEvents).')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->integerNode('days')
                            ->info('Default retention in days: a prune run deletes every event received before now minus this many days, whatever its status and endpoint.')
                            ->min(1)
                            ->max(WebhookEventPruner::MAX_DAYS)
                            ->defaultValue(WebhookEventPruner::DEFAULT_DAYS)
                        ->end()
                    ->end()
                ->end()
                ->arrayNode('answer')
                    ->info('Settings of the answer worker (external worker handlers of the topics webhook-answer and webhook-error-answer).')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->integerNode('claim_lease')
                            ->info('Seconds the answer claim of an event blocks other attempts; the claim of an attempt that died expires after it.')
                            ->min(1)
                            ->defaultValue(AnswerHandler::DEFAULT_CLAIM_LEASE)
                        ->end()
                        ->integerNode('max_attempts')
                            ->info('Attempts per event; the last one gives up with the BPMN error (error answer) instead of a retry.')
                            ->min(1)
                            ->defaultValue(AnswerHandler::DEFAULT_MAX_ATTEMPTS)
                        ->end()
                        ->integerNode('retry_delay')
                            ->info('Seconds before the engine retries a failed attempt.')
                            ->min(0)
                            ->defaultValue(AnswerHandler::DEFAULT_RETRY_DELAY)
                        ->end()
                        ->arrayNode('tool_project_arguments')
                            ->info('Map tool name => name of the argument that carries the project, e.g. {"gitlab.get_issue": "project_id"}: the agent may call only these tools, and only with the project of the event in that argument. Tool names are kept verbatim; names and arguments are non-empty strings. Empty by default and no tool names are shipped: an empty map refuses every tool call (fail-closed).')
                            ->useAttributeAsKey('tool')
                            ->normalizeKeys(false)
                            ->scalarPrototype()->end()
                            ->defaultValue([])
                            ->validate()
                                ->ifTrue(static fn (array $map): bool => !self::isToolMap($map))
                                ->thenInvalid('tool_project_arguments maps tool names to the names of the argument that carries the project, both non-empty strings: %s.')
                            ->end()
                        ->end()
                        ->arrayNode('write_tools')
                            ->info('Write tools of the answer agent: tool name => {additional_project_arguments: [...], free_text_arguments: [...], allowed_arguments: [...]}, e.g. {"create_issue": {"free_text_arguments": ["title", "description"], "allowed_arguments": ["confidential"]}}. Every tool named here must be in tool_project_arguments. additional_project_arguments (optional, default []) are further arguments that name a project (e.g. target_project_id): each must be absent, null or the project of the event. free_text_arguments (required, [] is valid) are the arguments that carry free text: a string or a list of strings, sanitized like the posted answer before the tool runs; any other value refuses the call. allowed_arguments (required since 0.12.0, [] is valid) are the further arguments a call may carry; they reach the tool unsanitized and their values are not checked. Each argument has exactly one class: the project argument of tool_project_arguments, an additional project argument, a free-text argument or an allowed argument. A call with an argument of none of these classes is refused, whatever its value (null and false included) and whether the tool declares it or not. Tool and argument names are kept verbatim. Empty by default: every tool of tool_project_arguments is a read tool without a name check, as before 0.11.0.')
                            ->useAttributeAsKey('tool')
                            ->normalizeKeys(false)
                            ->arrayPrototype()
                                ->children()
                                    ->arrayNode(AnswerWriteTools::ADDITIONAL_PROJECT_ARGUMENTS)
                                        ->info('Further arguments that name a project; each must be absent, null or the project of the event. Not the argument of tool_project_arguments itself.')
                                        ->beforeNormalization()
                                            ->ifTrue(static fn (mixed $names): bool => !\is_array($names))
                                            ->then(self::invalidNameList('additional_project_arguments is a list of argument names'))
                                        ->end()
                                        ->scalarPrototype()->end()
                                        ->defaultValue([])
                                    ->end()
                                    ->arrayNode(AnswerWriteTools::FREE_TEXT_ARGUMENTS)
                                        ->info('The arguments that carry free text, sanitized like the posted answer. Required: [] declares that the tool has none.')
                                        ->isRequired()
                                        ->beforeNormalization()
                                            ->ifTrue(static fn (mixed $names): bool => !\is_array($names))
                                            ->then(self::invalidNameList('free_text_arguments is a list of argument names ([] for none)'))
                                        ->end()
                                        ->scalarPrototype()->end()
                                    ->end()
                                    ->arrayNode(AnswerWriteTools::ALLOWED_ARGUMENTS)
                                        ->info('The further arguments a call may carry, neither project nor free-text arguments; passed unsanitized, their values unchecked. Required: [] declares that the tool has none. Any other argument refuses the call.')
                                        ->isRequired()
                                        ->beforeNormalization()
                                            ->ifTrue(static fn (mixed $names): bool => !\is_array($names))
                                            ->then(self::invalidNameList('allowed_arguments is a list of argument names ([] for none)'))
                                        ->end()
                                        ->scalarPrototype()->end()
                                    ->end()
                                ->end()
                            ->end()
                            ->defaultValue([])
                        ->end()
                    ->end()
                    ->validate()
                        ->ifTrue(static fn (array $answer): bool => null !== AnswerWriteTools::violation($answer['write_tools'], $answer['tool_project_arguments']))
                        ->then(static function (array $answer): never {
                            throw new InvalidConfigurationException(\sprintf('Invalid write_tools: %s.', AnswerWriteTools::violation($answer['write_tools'], $answer['tool_project_arguments'])));
                        })
                    ->end()
                ->end()
            ->end()
            ->validate()
                ->ifTrue(static fn (array $config): bool => $config['classifier']['claim_lease'] >= $config['catch_up']['max_age'])
                ->thenInvalid('The lease of a classification claim (classifier.claim_lease) must be below the age limit of the catch-up (catch_up.max_age), or an event whose classification attempt died is never dispatched again: %s.')
            ->end();
    }

    /**
     * A normalization closure that rejects the value with $message, as an
     * {@see InvalidConfigurationException} like the other checks of the
     * configuration (`thenInvalid()` throws a plain \InvalidArgumentException
     * before normalization).
     *
     * @return \Closure(mixed): never
     */
    private static function invalidNameList(string $message): \Closure
    {
        return static function (mixed $names) use ($message): never {
            throw new InvalidConfigurationException(\sprintf('%s: %s.', $message, json_encode($names)));
        };
    }

    /**
     * Whether every key and every value of $map is a non-empty string.
     *
     * @param array<mixed> $map
     */
    private static function isToolMap(array $map): bool
    {
        foreach ($map as $tool => $argument) {
            if (!\is_string($tool) || '' === $tool || !\is_string($argument) || '' === $argument) {
                return false;
            }
        }

        return true;
    }

    public function prependExtension(ContainerConfigurator $container, ContainerBuilder $builder): void
    {
        $builder->prependExtensionConfig('doctrine', [
            'orm' => [
                'mappings' => [
                    'DmstrWebhook' => [
                        'type' => 'attribute',
                        'is_bundle' => false,
                        'dir' => __DIR__.'/Entity',
                        'prefix' => 'Dmstr\\Webhook\\Entity',
                        'alias' => 'DmstrWebhook',
                    ],
                ],
            ],
        ]);

        // No `api_platform.mapping.paths`: API Platform finds the resources in
        // `src/Entity` of every registered bundle by itself, and it adds the
        // host application's default directories (`src/Entity`,
        // `src/ApiResource`, `config/api_platform`) only while that list is
        // empty. A prepended path would drop the host's own resources.
        $builder->prependExtensionConfig('doctrine_migrations', [
            'migrations_paths' => [
                'Dmstr\\Webhook\\Migrations' => __DIR__.'/../migrations',
            ],
        ]);

        // The transport of the process start and the routing of its message
        // (FrameworkBundle is always there; the check keeps a bare builder
        // working). The application's own configuration comes later and wins.
        if ($builder->hasExtension('framework')) {
            $builder->prependExtensionConfig('framework', [
                'messenger' => self::messengerConfig($builder->getExtensionConfig('framework')),
            ]);
        }

        // Dedicated log channel; services receive it as `LoggerInterface
        // $webhookLogger` (named autowiring alias of MonologBundle) or with
        // #[WithMonologChannel('webhook')].
        if ($builder->hasExtension('monolog')) {
            $builder->prependExtensionConfig('monolog', [
                'channels' => [self::LOG_CHANNEL],
            ]);
        }
    }

    /**
     * @param array{adapters: array<string, bool>, body_cap: int, rate_limit: int, catch_up: array{min_age: int, max_age: int}, classifier: array{claim_lease: int}, retention: array{days: int}, answer: array{claim_lease: int, max_attempts: int, retry_delay: int, tool_project_arguments: array<string, string>, write_tools: ConfiguredWriteToolMap}} $config
     */
    public function loadExtension(array $config, ContainerConfigurator $container, ContainerBuilder $builder): void
    {
        $adapters = $config['adapters'] + [self::DEFAULT_ADAPTER => true];
        ksort($adapters);
        $enabledAdapters = array_keys(array_filter($adapters));

        $container->parameters()
            ->set('dmstr_webhook.adapters', $adapters)
            ->set('dmstr_webhook.enabled_adapters', $enabledAdapters)
            ->set('dmstr_webhook.body_cap', $config['body_cap'])
            ->set('dmstr_webhook.rate_limit', $config['rate_limit'])
            ->set('dmstr_webhook.catch_up.min_age', $config['catch_up']['min_age'])
            ->set('dmstr_webhook.catch_up.max_age', $config['catch_up']['max_age'])
            ->set('dmstr_webhook.retention.days', $config['retention']['days']);

        $builder->registerAttributeForAutoconfiguration(
            AsWebhookAdapter::class,
            static function (ChildDefinition $definition, AsWebhookAdapter $attribute): void {
                $definition->addTag(self::ADAPTER_TAG, ['source' => $attribute->source]);
            },
        );

        $builder->registerForAutoconfiguration(DeliveryHandlerInterface::class)
            ->addTag(self::DELIVERY_HANDLER_TAG);
        $builder->registerForAutoconfiguration(AnswerReplyPortInterface::class)
            ->addTag(self::ANSWER_REPLY_PORT_TAG);

        $container->import(__DIR__.'/../config/services.yaml');

        if ($this->loadsOptionalComponent(GitlabClient::class, GitlabParser::SOURCE, $enabledAdapters)) {
            $services = $container->services();
            $services->alias(self::REPLY_HTTP_CLIENT, 'http_client');
            // Autowired: ConfigSecrets, and the channel `webhook` as
            // `LoggerInterface $webhookLogger` like every bundle service.
            $services->set(GitlabReplyClient::class)
                ->autowire()
                ->arg('$httpClient', service(self::REPLY_HTTP_CLIENT));
            // The answer worker's reply port over the client (tagged through
            // autoconfiguration); removed with the client
            // (ResolveAnswerWorkerPass).
            $services->set(GitlabAnswerReplyPort::class)
                ->autowire()
                ->autoconfigure();
        }

        $this->loadAnswerWorker($config['answer'], $container, $builder);
        $this->loadClassifier($config['classifier'], $container, $builder);

        // The process engine port: one implementation, the alias of the
        // interface points to it. FlowableProcessEngine takes the
        // `resolve()` method of FlowableBundle's client locator as a closure
        // (#[AutowireCallable]).
        $services = $container->services();
        $engine = self::registersFlowableEngine($builder) ? FlowableProcessEngine::class : MissingProcessEngine::class;
        $services->set($engine)->autowire();
        $services->alias(ProcessEngineInterface::class, $engine);
    }

    /**
     * The prepended `framework.messenger` configuration: {@see StartProcess}
     * and {@see ClassifyEvent} routed to {@see self::TRANSPORT}, and the transport itself with
     * {@see self::DEFAULT_TRANSPORT_DSN} only when none of the given
     * `framework` configurations (the application's, loaded before the
     * prepend) names a transport {@see self::TRANSPORT}. Both are keyed maps
     * that FrameworkBundle merges by key, later configurations winning: the
     * application's routing of other messages keeps the routing of
     * {@see StartProcess} and {@see ClassifyEvent}, and the application may
     * route them elsewhere.
     *
     * @param list<array<string, mixed>> $frameworkConfigs
     *
     * @return array{routing: array<class-string, string>, transports?: array<string, string>}
     */
    public static function messengerConfig(array $frameworkConfigs): array
    {
        $messenger = ['routing' => [StartProcess::class => self::TRANSPORT, ClassifyEvent::class => self::TRANSPORT]];
        foreach ($frameworkConfigs as $config) {
            $transports = $config['messenger']['transports'] ?? null;
            if (\is_array($transports) && \array_key_exists(self::TRANSPORT, $transports)) {
                return $messenger;
            }
        }
        $messenger['transports'] = [self::TRANSPORT => self::DEFAULT_TRANSPORT_DSN];

        return $messenger;
    }

    /**
     * The answer worker: the handlers and their collaborators with the
     * settings of `dmstr_webhook.answer`, and the Neuron agent as the
     * default {@see AnswerAgentInterface} where {@see self::loadsNeuronAgent()}.
     * All of it is removed again unless an agent and a reply port exist at
     * compile time ({@see ResolveAnswerWorkerPass}). The handlers are
     * autoconfigured, so FlowableBundle tags them for its runner.
     *
     * @param array{claim_lease: int, max_attempts: int, retry_delay: int, tool_project_arguments: array<string, string>, write_tools: ConfiguredWriteToolMap} $answer
     */
    private function loadAnswerWorker(array $answer, ContainerConfigurator $container, ContainerBuilder $builder): void
    {
        $services = $container->services()
            ->defaults()
            ->autowire()
            ->autoconfigure();

        $services->set(AnswerSanitizer::class);
        $services->set(DoctrineAnswerEvents::class);
        $services->alias(AnswerEventsInterface::class, DoctrineAnswerEvents::class);
        // The clock as for the process start; the channel `webhook` autowired.
        $services->set(AnswerJobSteps::class)
            ->arg('$replyPorts', tagged_iterator(self::ANSWER_REPLY_PORT_TAG))
            ->arg('$clock', service('clock')->ignoreOnInvalid());
        $services->set(AnswerHandler::class)
            ->arg('$claimLease', $answer['claim_lease'])
            ->arg('$maxAttempts', $answer['max_attempts'])
            ->arg('$retryDelay', $answer['retry_delay'])
            // Escaped: tool names are kept verbatim, a `%` is no parameter.
            ->arg('$toolProjectArguments', self::escapeParameters($answer['tool_project_arguments']))
            ->arg('$writeTools', self::escapeParameters($answer['write_tools']));
        $services->set(ErrorAnswerHandler::class)
            ->arg('$claimLease', $answer['claim_lease']);

        // The default agent. A host's own definition or alias of the
        // interface wins over this alias (its configuration is merged after
        // the extensions'), as for the process engine port.
        if ($this->loadsNeuronAgent($builder)) {
            $services->set(NeuronAnswerAgent::class)
                ->arg('$agents', service(ResolveAnswerWorkerPass::NEURON_AGENT_RESOLVER))
                ->arg('$runner', service(ResolveAnswerWorkerPass::NEURON_AGENT_RUNNER))
                // The sanitizer of the free-text arguments of write tools
                // (FreeTextArgumentSanitizer, built per run): a worker
                // service, removed without a reply port while the agent
                // stays (ResolveAnswerWorkerPass), so null then.
                ->arg('$sanitizer', service(AnswerSanitizer::class)->nullOnInvalid());
            $services->alias(AnswerAgentInterface::class, NeuronAnswerAgent::class);
        }
    }

    /**
     * The classifier worker: the message builder, the classifier with the
     * lease of `dmstr_webhook.classifier`, the message handler and the
     * failure listener (autoconfigured: Messenger's handler tag and the
     * event listener tag come from their attributes), all removed again
     * unless a {@see ClassifierAgentInterface} service exists at compile time
     * ({@see ResolveClassifierPass}); and the catch-up of the classification,
     * which stays (it expires old `classifying` events also without a
     * classifier) and is autowired into {@see ProcessStartCatchUp}. The
     * default {@see ClassifierAgentInterface} is {@see NeuronClassifierAgent}
     * under the same decision as the Neuron answer agent
     * ({@see self::loadsNeuronAgent()}); it is removed again unless the
     * services of neuron-ai-bundle it takes exist ({@see ResolveClassifierPass}).
     *
     * @param array{claim_lease: int} $classifier
     */
    private function loadClassifier(array $classifier, ContainerConfigurator $container, ContainerBuilder $builder): void
    {
        $services = $container->services()
            ->defaults()
            ->autowire()
            ->autoconfigure();

        $services->set(ClassifierMessageBuilder::class);
        // The clock as for the process start; the channel `webhook` autowired.
        $services->set(EventClassifier::class)
            ->arg('$clock', service('clock')->ignoreOnInvalid())
            ->arg('$claimLease', $classifier['claim_lease']);
        $services->set(ClassifyEventHandler::class);
        // The same clock and lease: it ends only an event without a live claim.
        $services->set(ClassificationFailureListener::class)
            ->arg('$clock', service('clock')->ignoreOnInvalid())
            ->arg('$claimLease', $classifier['claim_lease']);
        // Its classifier flag is set by ResolveClassifierPass.
        $services->set(ClassificationCatchUp::class)
            ->arg('$clock', service('clock')->ignoreOnInvalid())
            ->arg('$minAgeSeconds', '%dmstr_webhook.catch_up.min_age%')
            ->arg('$maxAgeSeconds', '%dmstr_webhook.catch_up.max_age%')
            ->arg('$leaseSeconds', $classifier['claim_lease']);

        // The default classifier agent. A host's own definition or alias of
        // the interface wins over this alias (its configuration is merged
        // after the extensions'), as for the answer agent.
        if ($this->loadsNeuronAgent($builder)) {
            $services->set(NeuronClassifierAgent::class)
                ->arg('$agents', service(ResolveAnswerWorkerPass::NEURON_AGENT_RESOLVER))
                ->arg('$runner', service(ResolveAnswerWorkerPass::NEURON_AGENT_RUNNER));
            $services->alias(ClassifierAgentInterface::class, NeuronClassifierAgent::class);
        }
    }

    /**
     * Whether the Neuron agents (answer and classifier) are registered:
     * dmstr/neuron-ai-bundle is installed ({@see OptionalLibraries}) and its
     * bundle is registered in the kernel. Its services are checked at compile
     * time ({@see ResolveAnswerWorkerPass}, {@see ResolveClassifierPass}),
     * because that bundle's extension may load after this one.
     */
    private function loadsNeuronAgent(ContainerBuilder $builder): bool
    {
        return $this->optionalLibraries->installed(self::NEURON_BUNDLE) && self::registersBundle($builder, self::NEURON_BUNDLE);
    }

    /**
     * $map with every `%` of its string keys and string values doubled, in
     * nested arrays too, so that the container resolves no parameter
     * placeholder in it.
     *
     * @template T of array<mixed>
     *
     * @param T $map
     *
     * @return T
     */
    private static function escapeParameters(array $map): array
    {
        $escaped = [];
        foreach ($map as $key => $value) {
            $escaped[\is_string($key) ? str_replace('%', '%%', $key) : $key] = match (true) {
                \is_string($value) => str_replace('%', '%%', $value),
                \is_array($value) => self::escapeParameters($value),
                default => $value,
            };
        }

        return $escaped;
    }

    /**
     * Whether FlowableBundle is registered in the kernel: only then are its
     * client locator and the channel `flowable` it binds there. Installed is
     * not enough.
     */
    private static function registersFlowableEngine(ContainerBuilder $builder): bool
    {
        return self::registersBundle($builder, FlowableBundle::class);
    }

    /**
     * Whether the bundle class is registered in the kernel (parameter
     * `kernel.bundles`).
     *
     * @param class-string|string $bundleClass
     */
    private static function registersBundle(ContainerBuilder $builder, string $bundleClass): bool
    {
        $bundles = $builder->hasParameter('kernel.bundles') ? $builder->getParameter('kernel.bundles') : [];

        return \is_array($bundles) && \in_array($bundleClass, $bundles, true);
    }

    /**
     * The one decision for components that depend on a suggested library
     * (excluded from resource discovery in config/services.yaml): they load
     * only when the library is installed and the adapter of their source is
     * enabled, so a disabled adapter registers nothing.
     *
     * @param class-string $libraryMarkerClass a class of the suggested library
     * @param list<string> $enabledAdapters
     */
    private function loadsOptionalComponent(string $libraryMarkerClass, string $adapter, array $enabledAdapters): bool
    {
        return \in_array($adapter, $enabledAdapters, true) && $this->optionalLibraries->installed($libraryMarkerClass);
    }

    public function build(ContainerBuilder $container): void
    {
        parent::build($container);

        // After the attribute autoconfiguration (priority 100), before the
        // tagged iterators and locators are resolved (optimization passes).
        $container->addCompilerPass(new RemoveDisabledAdaptersPass(), PassConfig::TYPE_BEFORE_OPTIMIZATION, 0);
        // After the extensions are loaded (FrameworkBundle's `http_client`
        // included), before references are checked.
        $container->addCompilerPass(new RemoveReplyClientsWithoutTransportPass(), PassConfig::TYPE_BEFORE_OPTIMIZATION, 0);
        // After the pass above (a reply port goes with its client) and after
        // the autoconfiguration that tags reply ports and handlers (priority
        // 100), before the tagged iterators are resolved (optimization
        // passes) and before the kernel's own pass (priority -10000).
        $container->addCompilerPass(new ResolveAnswerWorkerPass(), PassConfig::TYPE_BEFORE_OPTIMIZATION, -10);
        // After the autoconfiguration that tags the classifier's message
        // handler and failure listener (priority 100), before Messenger's
        // pass collects the handlers and the listeners are registered
        // (FrameworkBundle, priority 0 and later).
        $container->addCompilerPass(new ResolveClassifierPass(), PassConfig::TYPE_BEFORE_OPTIMIZATION, 10);
    }
}

// - revised 2026-11-27 (intake: delivery handler tag, class doc)
// - revised 2026-12-01 (no api_platform.mapping.paths prepend, host defaults stay)
// - revised 2026-12-03 (GitLab adapter in the class doc)
// - revised 2026-12-03 (Basecamp 4 adapter in the class doc)
// - revised 2026-12-04 (GitLab reply client: conditional registration, reply transport)
// - revised 2026-12-05 (process engine port: Flowable implementation only with FlowableBundle, missing implementation otherwise)
// - revised 2026-12-05 (process start: Messenger transport and routing prepended, class doc)
// - revised 2026-12-06 (process start catch-up: configuration of its window)
// - revised 2026-12-07 (answer worker: configuration node, conditional registration of handlers, reply port and Neuron agent)
// - revised 2026-12-08 (retention: configuration of the default retention, class doc of the payload and prune operations)
// - revised 2026-12-08 (classifier worker: configuration node, Messenger routing of the classify message, conditional registration, catch-up)
// - revised 2026-12-08 (Neuron classifier agent as the default classifier port)
// - revised 2026-12-08 (classifier failure listener: clock and claim lease)
