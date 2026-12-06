<?php

// file generated with AI assistance: Claude Code - 2026-11-27 21:41:27 UTC

declare(strict_types=1);

namespace Dmstr\Webhook;

use Dmstr\Flowable\FlowableBundle;
use Dmstr\Webhook\Adapter\AsWebhookAdapter;
use Dmstr\Webhook\Adapter\GitlabParser;
use Dmstr\Webhook\DependencyInjection\Compiler\RemoveDisabledAdaptersPass;
use Dmstr\Webhook\DependencyInjection\Compiler\RemoveReplyClientsWithoutTransportPass;
use Dmstr\Webhook\DependencyInjection\OptionalLibraries;
use Dmstr\Webhook\Intake\DeliveryHandlerInterface;
use Dmstr\Webhook\Process\Flowable\FlowableProcessEngine;
use Dmstr\Webhook\Process\MissingProcessEngine;
use Dmstr\Webhook\Process\ProcessEngineInterface;
use Dmstr\Webhook\Process\Start\ProcessStartCatchUp;
use Dmstr\Webhook\Process\Start\ProcessStarter;
use Dmstr\Webhook\Process\Start\StartProcess;
use Dmstr\Webhook\Reply\Gitlab\GitlabReplyClient;
use Gitlab\Client as GitlabClient;
use Symfony\Component\Config\Definition\Configurator\DefinitionConfigurator;
use Symfony\Component\DependencyInjection\ChildDefinition;
use Symfony\Component\DependencyInjection\Compiler\PassConfig;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\HttpKernel\Bundle\AbstractBundle;

use function Symfony\Component\DependencyInjection\Loader\Configurator\service;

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
 *    payload excluded from every serialization group;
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
 */
final class WebhookBundle extends AbstractBundle
{
    public const string ADAPTER_TAG = 'dmstr_webhook.adapter';
    /** Tag of the {@see DeliveryHandlerInterface} services (autoconfigured). */
    public const string DELIVERY_HANDLER_TAG = 'dmstr_webhook.delivery_handler';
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
            ->end();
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
     * @param array{adapters: array<string, bool>, body_cap: int, rate_limit: int, catch_up: array{min_age: int, max_age: int}} $config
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
            ->set('dmstr_webhook.catch_up.max_age', $config['catch_up']['max_age']);

        $builder->registerAttributeForAutoconfiguration(
            AsWebhookAdapter::class,
            static function (ChildDefinition $definition, AsWebhookAdapter $attribute): void {
                $definition->addTag(self::ADAPTER_TAG, ['source' => $attribute->source]);
            },
        );

        $builder->registerForAutoconfiguration(DeliveryHandlerInterface::class)
            ->addTag(self::DELIVERY_HANDLER_TAG);

        $container->import(__DIR__.'/../config/services.yaml');

        if ($this->loadsOptionalComponent(GitlabClient::class, GitlabParser::SOURCE, $enabledAdapters)) {
            $services = $container->services();
            $services->alias(self::REPLY_HTTP_CLIENT, 'http_client');
            // Autowired: ConfigSecrets, and the channel `webhook` as
            // `LoggerInterface $webhookLogger` like every bundle service.
            $services->set(GitlabReplyClient::class)
                ->autowire()
                ->arg('$httpClient', service(self::REPLY_HTTP_CLIENT));
        }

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
     * routed to {@see self::TRANSPORT}, and the transport itself with
     * {@see self::DEFAULT_TRANSPORT_DSN} only when none of the given
     * `framework` configurations (the application's, loaded before the
     * prepend) names a transport {@see self::TRANSPORT}. Both are keyed maps
     * that FrameworkBundle merges by key, later configurations winning: the
     * application's routing of other messages keeps the routing of
     * {@see StartProcess}, and the application may route it elsewhere.
     *
     * @param list<array<string, mixed>> $frameworkConfigs
     *
     * @return array{routing: array<class-string, string>, transports?: array<string, string>}
     */
    public static function messengerConfig(array $frameworkConfigs): array
    {
        $messenger = ['routing' => [StartProcess::class => self::TRANSPORT]];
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
     * Whether FlowableBundle is registered in the kernel (parameter
     * `kernel.bundles`): only then are its client locator and the channel
     * `flowable` it binds there. Installed is not enough.
     */
    private static function registersFlowableEngine(ContainerBuilder $builder): bool
    {
        $bundles = $builder->hasParameter('kernel.bundles') ? $builder->getParameter('kernel.bundles') : [];

        return \is_array($bundles) && \in_array(FlowableBundle::class, $bundles, true);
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
