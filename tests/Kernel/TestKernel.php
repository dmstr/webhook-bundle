<?php

// file generated with AI assistance: Claude Code - 2026-11-30 21:46:11 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\Tests\Kernel;

use ApiPlatform\Symfony\Bundle\ApiPlatformBundle;
use Dmstr\ApiConfiguration\ApiConfigurationBundle;
use Dmstr\ApiConfiguration\Entity\ApiConfiguration;
use Dmstr\ApiPlatformUtils\ApiPlatformUtilsBundle;
use Dmstr\DoctrineAuditLog\DoctrineAuditLogBundle;
use Dmstr\DoctrineAuditLog\Entity\LogEntry;
use Dmstr\Flowable\FlowableBundle;
use Dmstr\OpenApiJsonSchema\OpenApiJsonSchemaBundle;
use Dmstr\OpenApiJsonSchema\Service\OperationInputSchemaResolver;
use Dmstr\Flowable\Worker\ExternalWorkerHandlerRegistry;
use Dmstr\NeuronAiBundle\Agent\AgentPublisher;
use Dmstr\NeuronAiBundle\DmstrNeuronAiBundle;
use Dmstr\NeuronAiBundle\Mcp\McpTransportFactoryInterface;
use Dmstr\NeuronAiBundle\Provider\ModelDescriberInterface;
use Dmstr\NeuronAiBundle\Provider\ModelListerInterface;
use Dmstr\NeuronAiBundle\ProviderFactory;
use Dmstr\NeuronAiBundle\Security\CurrentJwtProviderInterface;
use Dmstr\NeuronAiBundle\Testing\FakeCurrentJwtProvider;
use Dmstr\NeuronAiBundle\Testing\FakeMcpTransportFactory;
use Dmstr\NeuronAiBundle\Testing\FakeModelDescriber;
use Dmstr\NeuronAiBundle\Testing\FakeModelLister;
use Dmstr\NeuronAiBundle\Testing\FakeProviderFactory;
use Dmstr\SymfonyJobQueue\Entity\Job;
use Dmstr\SymfonyJobQueue\Message\JobMessage;
use Dmstr\SymfonyJobQueue\SymfonyJobQueueBundle;
use Dmstr\Webhook\Adapter\GitlabParser;
use Dmstr\Webhook\Answer\Agent\AnswerAgentInterface;
use Dmstr\Webhook\Answer\AnswerHandler;
use Dmstr\Webhook\Answer\AnswerJobSteps;
use Dmstr\Webhook\Answer\ErrorAnswerHandler;
use Dmstr\Webhook\Answer\Reply\Gitlab\GitlabAnswerReplyPort;
use Dmstr\Webhook\Classifier\Agent\ClassifierAgentInterface;
use Dmstr\Webhook\Classifier\ClassificationCatchUp;
use Dmstr\Webhook\Classifier\EventClassifier;
use Dmstr\Webhook\DependencyInjection\OptionalLibraries;
use Dmstr\Webhook\Process\ProcessEngineInterface;
use Dmstr\Webhook\Process\Start\ProcessStartCatchUp;
use Dmstr\Webhook\Process\Start\ProcessStarter;
use Dmstr\Webhook\Reply\Gitlab\GitlabReplyClient;
use Dmstr\Webhook\Retention\WebhookEventPruner;
use Dmstr\Webhook\Tests\Support\FakeAnswerAgent;
use Dmstr\Webhook\Tests\Support\FakeClassifierAgent;
use Dmstr\Webhook\Tests\Support\FakeProcessEngine;
use Dmstr\Webhook\Tests\Support\HostTestMessage;
use Dmstr\Webhook\Tests\Support\RecordingDeliveryHandler;
use Dmstr\Webhook\Tests\Support\RecordingGitlabHttpClient;
use Dmstr\Webhook\WebhookBundle;
use Doctrine\Bundle\DoctrineBundle\DoctrineBundle;
use Doctrine\Bundle\MigrationsBundle\DoctrineMigrationsBundle;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Gedmo\Loggable\Entity\MappedSuperclass\AbstractLogEntry;
use Gitlab\Client as GitlabClient;
use Psr\Clock\ClockInterface as PsrClockInterface;
use Symfony\AI\McpBundle\McpBundle;
use Symfony\Bundle\FrameworkBundle\FrameworkBundle;
use Symfony\Bundle\FrameworkBundle\Kernel\MicroKernelTrait;
use Symfony\Bundle\MonologBundle\MonologBundle;
use Symfony\Bundle\SecurityBundle\SecurityBundle;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\DependencyInjection\Loader\Configurator\DefaultsConfigurator;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpKernel\Kernel;
use Symfony\Component\Routing\Loader\Configurator\RoutingConfigurator;

use function Symfony\Component\DependencyInjection\Loader\Configurator\param;
use function Symfony\Component\DependencyInjection\Loader\Configurator\service;

/**
 * Minimal host application for the kernel tests of the bundle. It wires
 * what a host application provides around the bundle, as the README
 * describes it, so the tests see the bundle as an application runs it.
 *
 * Booting: tests extend `KernelTestCase` or API Platform's `ApiTestCase`;
 * `KERNEL_CLASS` and `APP_ENV=test` come from `phpunit.dist.xml`
 * (`static::bootKernel()`, `static::createClient()`). A variant is booted
 * with `static::bootKernel(['environment' => TestKernel::ENV_...])`.
 *
 * - PostgreSQL or MySQL from `DATABASE_URL` (PostgreSQL by default in
 *   `phpunit.dist.xml`; the platform follows the URL, nothing else in the
 *   kernel changes). The container itself never connects, so tests without
 *   the group `database` run without a server. Tests of that group create
 *   the schema with {@see TestDatabase::migrate()}, which runs the
 *   migrations of all bundles, this bundle's own ones included. Doctrine:
 *   IDENTITY generation on PostgreSQL with DBAL 3 (the audit-log table keeps
 *   the sequence name of its predecessor, so SEQUENCE would ask for a
 *   sequence that does not exist; MySQL uses IDENTITY anyway), savepoints.
 *   PHP runs in UTC (`date.timezone` in `phpunit.dist.xml`), because a
 *   MySQL DATETIME stores no offset.
 * - API Platform below {@see self::API_PREFIX} with the resources of the
 *   bundles, discovered through the registered bundles: no
 *   `api_platform.mapping.paths`, and the project directory
 *   ({@see self::getProjectDir()}) holds none of API Platform's default
 *   resource directories; dmstr/api-platform-utils-bundle with relation labels in
 *   collections (as a host enables them) and the insecure test key
 *   {@see self::INSECURE_TEST_KEY} for `CredentialEncryption`;
 *   dmstr/api-configuration-bundle for the connections an endpoint
 *   references; dmstr/doctrine-audit-log-bundle with
 *   {@see TestActorProvider} as actor of the audit entries.
 * - FrameworkBundle: `framework.webhook` and `framework.remote_event` off
 *   (the bundle has its own intake), trusted proxy 127.0.0.1 with
 *   `X-Forwarded-For` (the test client sends from there), lock store
 *   `flock`, `cache.app` as array and `cache.rate_limiter` on the
 *   filesystem (an array pool is reset by `services_resetter` between the
 *   requests of the test client, so a sliding-window counter would never
 *   reach its limit; tests use random slugs). Messenger (a hard requirement
 *   of the bundle) with the host's transport {@see self::MESSENGER_TRANSPORT}
 *   in memory ({@see self::MESSENGER_TRANSPORT_DSN}), as a host overrides the
 *   transport, and the bundle's default retry strategy; the routing of the
 *   start message is the bundle's prepend. Nothing consumes the transport:
 *   tests read it (public service {@see self::TRANSPORT_SERVICE}) and run its
 *   messages themselves ({@see \Dmstr\Webhook\Tests\Support\TransportDrain}).
 * - The `clock` service is a {@see MockClock} frozen at
 *   {@see self::FROZEN_NOW}; the Standard Webhooks adapter takes it for its
 *   replay window, so signatures built with {@see self::frozenNow()} are
 *   independent of the run time.
 * - `dmstr_webhook`: all five adapters enabled ({@see self::ADAPTERS}), so
 *   the tests reach every verification strategy and the GitLab fixtures
 *   (`tests/Fixtures/gitlab/`) run against the database; the bundle default
 *   (`passthrough` only) is covered without kernel. Also enabled: the
 *   test-only {@see FilterAttributesTestAdapter} (`test_filters`), which
 *   declares filter attributes for the route rules, the test-only
 *   {@see ContextTestAdapter} (`test_context`), whose event context comes
 *   from the request body (filter, rate limit and routing cases of the
 *   intake), and the test-only {@see ActorlessTestAdapter}
 *   (`test_actorless`), a second source without actor, mention,
 *   confidentiality and discussion. The test-only delivery handler
 *   {@see RecordingDeliveryHandler} records every hand-over.
 * - Monolog: the bundle's channel `webhook` and the channel `request` (the
 *   RouterListener's "Matched route" record and the 405 exception record)
 *   go unbuffered to `<logs_dir>/<environment>.log`, read by the tests
 *   ({@see self::logFile()}): rejection lines are counted there, and no
 *   secret may appear in it.
 * - Security: firewall `webhook` (`^/webhook/`, stateless, no
 *   authenticator) before firewall `api` (`^/api`, stateless,
 *   {@see TestHeaderAuthenticator}, 401 entry point); access_control:
 *   `POST ^/webhook/` public, a full login for `^/api`.
 * - The permission contract of a host: {@see self::process()} collects the
 *   `za7_core.permission` tags into `za7_core.permissions.registered`,
 *   {@see TestRoles::PERMISSIONS} is `za7_core.permissions`,
 *   {@see TestRoles::HIERARCHY} the role hierarchy, and
 *   {@see TestPermissionVoter} decides with all three.
 *
 * Variants, selected by the kernel environment:
 * - {@see self::ENV_WITH_VOTER}: everything above;
 * - {@see self::ENV_NO_VOTER}: no permission voter, so every permission
 *   check of the bundle is denied;
 * - {@see self::ENV_NO_CLOCK}: the `clock` service and its aliases are
 *   removed, as in a host without symfony/clock;
 * - {@see self::ENV_MINIMAL}: no MonologBundle, no lock factory and no
 *   `http_client` (all only suggested by the bundle), so the GitLab reply
 *   client has no transport and is removed;
 * - {@see self::ENV_NO_GITLAB_LIBRARY}: m4tthumphrey/php-gitlab-api counts as
 *   not installed (the bundle is built with
 *   `new OptionalLibraries([Gitlab\Client::class])`), so the GitLab reply
 *   client is not registered although the adapter `gitlab` is enabled;
 * - {@see self::ENV_GITLAB_OFF}: the adapter `gitlab` is disabled, so the
 *   GitLab reply client is not registered;
 * - {@see self::ENV_REPLY_TRANSPORT}: the host defines the reply transport
 *   `dmstr_webhook.reply_http_client` itself, as a `MockHttpClient`;
 * - {@see self::ENV_FLOWABLE}: FlowableBundle is registered (with MonologBundle,
 *   whose channel `flowable` it binds, security and `http_client` as above),
 *   so the process engine port is the Flowable implementation
 *   ({@see self::hasFlowable()}); in every other variant FlowableBundle is
 *   not registered, although installed, and the port is the missing
 *   implementation;
 * - {@see self::ENV_FAKE_ENGINE}: the host replaces the process engine port
 *   with the in-memory {@see FakeProcessEngine} (public service
 *   {@see FakeProcessEngine}, the alias {@see ProcessEngineInterface} points
 *   to it), without FlowableBundle;
 * - {@see self::ENV_CATCH_UP}: as {@see self::ENV_FAKE_ENGINE}, with a
 *   non-default window of the catch-up of the process start
 *   (`dmstr_webhook.catch_up`: {@see self::CATCH_UP_MIN_AGE},
 *   {@see self::CATCH_UP_MAX_AGE});
 * - {@see self::ENV_DEFAULT_TRANSPORT}: the host defines no transport
 *   {@see self::MESSENGER_TRANSPORT}, so the bundle's default is used, and
 *   routes a message of its own ({@see HostTestMessage}) to its transport
 *   {@see self::HOST_TRANSPORT} (in memory, public service
 *   {@see self::HOST_TRANSPORT_SERVICE}).
 * - {@see self::ENV_ANSWER}: the answer worker complete, as a host runs it
 *   without dmstr/neuron-ai-bundle: FlowableBundle registered (as in
 *   {@see self::ENV_FLOWABLE}), the GitLab adapter with its library, the
 *   host's own agent {@see FakeAnswerAgent} (public service, the alias
 *   {@see AnswerAgentInterface} points to it), the reply transport
 *   `dmstr_webhook.reply_http_client` over a {@see RecordingGitlabHttpClient}
 *   (public service; its base URL is the default of the reply fixtures) and a
 *   non-default `dmstr_webhook.answer` ({@see self::ANSWER_CLAIM_LEASE},
 *   {@see self::ANSWER_MAX_ATTEMPTS}, {@see self::ANSWER_RETRY_DELAY},
 *   {@see self::ANSWER_TOOLS}, {@see self::ANSWER_WRITE_TOOLS}, in both forms
 *   of dmstr/neuron-ai-bundle);
 * - {@see self::ENV_ANSWER_GITLAB_OFF}: as {@see self::ENV_ANSWER} with the
 *   adapter `gitlab` disabled and `http_client` as reply transport, so there
 *   is no reply port and no answer handler;
 * - {@see self::ENV_ANSWER_NO_GITLAB_LIBRARY}: as {@see self::ENV_ANSWER}
 *   with m4tthumphrey/php-gitlab-api counting as not installed and
 *   `http_client` as reply transport, so there is no reply port and no
 *   answer handler;
 * - {@see self::ENV_CLASSIFIER}: as {@see self::ENV_FAKE_ENGINE}, plus the
 *   host's own classifier agent {@see FakeClassifierAgent} (public service,
 *   the alias {@see ClassifierAgentInterface} points to it), so the
 *   classifier worker is registered and the intake has a classifier
 *   available; in every other variant there is no classifier agent, so the
 *   classifier worker is not registered (except {@see self::ENV_NEURON}).
 * - {@see self::ENV_NEURON}: the answer worker as in {@see self::ENV_ANSWER},
 *   but with the bundle's own agent: dmstr/neuron-ai-bundle registered with
 *   dmstr/symfony-job-queue-bundle ({@see self::configureNeuron()}), so the
 *   bundle registers `NeuronAnswerAgent` (and `NeuronClassifierAgent`); the
 *   model provider is the package's `FakeProviderFactory` (public), and
 *   the migrations of the package run with the others. Only in the form
 *   "installed" of the test run (tests in the group
 *   `neuron-ai-bundle-installed`); the class names of the package are
 *   resolved only when the variant boots.
 * - {@see self::ENV_MCP}: symfony/mcp-bundle registered with one MCP server
 *   ({@see self::MCP_SERVER}, every tool, HTTP at {@see self::MCP_PATH},
 *   sessions in files of the cache directory) behind the firewall `mcp` with
 *   {@see TestHeaderAuthenticator}, so the bundle's MCP tools are served;
 *   in every other variant symfony/mcp-bundle is installed (a dev
 *   dependency) but not registered, so the tool declarations are inert and
 *   there is no MCP route.
 * In every other variant there is no agent (no bundle of
 * dmstr/neuron-ai-bundle is registered, whether the package is installed or
 * not), so the answer handlers are not registered.
 *
 * Where the GitLab reply client is registered, {@see self::process()} makes
 * it public, as a consumer of the host would keep it, so the tests can fetch
 * it; the same for the alias {@see ProcessEngineInterface} of the process
 * engine port, the {@see ProcessStarter}, the {@see ProcessStartCatchUp},
 * the Messenger transports, the services of the answer worker,
 * FlowableBundle's {@see ExternalWorkerHandlerRegistry}, the
 * {@see EventClassifier}, the {@see ClassificationCatchUp} and, in
 * {@see self::ENV_NEURON}, the {@see AgentPublisher} of neuron-ai-bundle.
 *
 * Cache and logs live under the system temp directory, one directory per
 * variant, so a test run leaves no files in the repository.
 */
final class TestKernel extends Kernel implements CompilerPassInterface
{
    use MicroKernelTrait;

    public const string ENV_WITH_VOTER = 'test';
    public const string ENV_NO_VOTER = 'test_no_voter';
    public const string ENV_NO_CLOCK = 'test_no_clock';
    public const string ENV_MINIMAL = 'test_minimal';
    public const string ENV_NO_GITLAB_LIBRARY = 'test_no_gitlab_library';
    public const string ENV_GITLAB_OFF = 'test_gitlab_off';
    public const string ENV_REPLY_TRANSPORT = 'test_reply_transport';
    public const string ENV_FLOWABLE = 'test_flowable';
    public const string ENV_FAKE_ENGINE = 'test_fake_engine';
    public const string ENV_DEFAULT_TRANSPORT = 'test_default_transport';
    public const string ENV_CATCH_UP = 'test_catch_up';
    public const string ENV_ANSWER = 'test_answer';
    public const string ENV_ANSWER_GITLAB_OFF = 'test_answer_gitlab_off';
    public const string ENV_ANSWER_NO_GITLAB_LIBRARY = 'test_answer_no_gitlab_library';
    public const string ENV_CLASSIFIER = 'test_classifier';
    public const string ENV_NEURON = 'test_neuron';
    public const string ENV_MCP = 'test_mcp';

    /** The MCP server of {@see self::ENV_MCP} and its HTTP path. */
    public const string MCP_SERVER = 'webhook';
    public const string MCP_PATH = '/mcp';

    /** `dmstr_webhook.answer.claim_lease` of the answer variants (the default is 600). */
    public const int ANSWER_CLAIM_LEASE = 120;
    /** `dmstr_webhook.answer.max_attempts` of the answer variants, configured explicitly (equal to the default 3). */
    public const int ANSWER_MAX_ATTEMPTS = 3;
    /** `dmstr_webhook.answer.retry_delay` of the answer variants (the default is 30). */
    public const int ANSWER_RETRY_DELAY = 7;
    /** `dmstr_webhook.answer.tool_project_arguments` of the answer variants: tool names with `-` and `.`, kept verbatim. */
    public const array ANSWER_TOOLS = [
        'gitlab-mcp.get_issue' => 'project_id',
        'search_notes' => 'project-path',
        self::ANSWER_WRITE_TOOL => 'project_id',
    ];
    /** The write tool of {@see self::ANSWER_WRITE_TOOLS}, in {@see self::ANSWER_TOOLS} as every write tool must be. */
    public const string ANSWER_WRITE_TOOL = 'gitlab-mcp.create_issue';
    /**
     * `dmstr_webhook.answer.write_tools` of the variants with the host's agent
     * ({@see self::hasFakeAgent()}; not of {@see self::ENV_NEURON}, whose
     * tool map stays as in 0.10.0): names with `-` and `.`, kept verbatim.
     */
    public const array ANSWER_WRITE_TOOLS = [
        self::ANSWER_WRITE_TOOL => [
            'additional_project_arguments' => ['target-project_id'],
            'free_text_arguments' => ['title', 'description', 'labels'],
            'allowed_arguments' => ['confidential', 'due-date.v2'],
        ],
    ];

    /** `dmstr_webhook.catch_up.min_age` of {@see self::ENV_CATCH_UP} (the default is 300). */
    public const int CATCH_UP_MIN_AGE = 60;
    /** `dmstr_webhook.catch_up.max_age` of {@see self::ENV_CATCH_UP} (the default is 86400). */
    public const int CATCH_UP_MAX_AGE = 3600;

    /** The host's Messenger transport of the process start, in memory. */
    public const string MESSENGER_TRANSPORT = 'webhook';
    public const string MESSENGER_TRANSPORT_DSN = 'in-memory://';
    /** The service id of the transport {@see self::MESSENGER_TRANSPORT} (public in every variant). */
    public const string TRANSPORT_SERVICE = 'messenger.transport.'.self::MESSENGER_TRANSPORT;

    /** The host's own transport of {@see self::ENV_DEFAULT_TRANSPORT}, for {@see HostTestMessage}. */
    public const string HOST_TRANSPORT = 'host_async';
    public const string HOST_TRANSPORT_SERVICE = 'messenger.transport.'.self::HOST_TRANSPORT;

    public const string API_PREFIX = '/api';

    /** The frozen time of the `clock` service (Unix 1795773600). */
    public const string FROZEN_NOW = '2026-11-27 10:00:00 UTC';

    /**
     * Publicly known, insecure credential key (32 raw bytes, as a host
     * passes `%env(base64:CREDENTIALS_ENCRYPTION_KEY)%`) for the tests only;
     * never use it outside a test.
     */
    public const string INSECURE_TEST_KEY = 'webhook-bundle-insecure-test-key';

    /** `dmstr_webhook.adapters` of the test kernel */
    public const array ADAPTERS = [
        'basecamp4' => true,
        'gitlab' => true,
        'passthrough' => true,
        'passthrough_path' => true,
        'standard_webhooks' => true,
        // Sorted by source, as the bundle publishes the map.
        ActorlessTestAdapter::SOURCE => true,
        ContextTestAdapter::SOURCE => true,
        FilterAttributesTestAdapter::SOURCE => true,
    ];

    public const string PERMISSION_TAG = 'za7_core.permission';
    public const string PERMISSION_MAP_PARAMETER = 'za7_core.permissions';
    public const string PERMISSIONS_REGISTERED_PARAMETER = 'za7_core.permissions.registered';

    public function registerBundles(): iterable
    {
        yield new FrameworkBundle();
        yield new SecurityBundle();
        yield new DoctrineBundle();
        yield new DoctrineMigrationsBundle();
        yield new ApiPlatformBundle();
        yield new OpenApiJsonSchemaBundle();
        yield new ApiPlatformUtilsBundle();
        yield new ApiConfigurationBundle();
        yield new DoctrineAuditLogBundle();
        if ($this->hasMonolog()) {
            yield new MonologBundle();
        }
        if ($this->hasFlowable()) {
            yield new FlowableBundle();
        }
        if ($this->hasNeuron()) {
            yield new SymfonyJobQueueBundle();
            yield new DmstrNeuronAiBundle();
        }
        if ($this->hasMcp()) {
            yield new McpBundle();
        }
        yield new WebhookBundle(new OptionalLibraries(\in_array($this->environment, [self::ENV_NO_GITLAB_LIBRARY, self::ENV_ANSWER_NO_GITLAB_LIBRARY], true) ? [GitlabClient::class] : []));
    }

    /**
     * A host project directory outside the bundle, without `src/Entity`,
     * `src/ApiResource` or `config/api_platform`. Were it the repository
     * root, API Platform's default `<project_dir>/src/Entity` would be the
     * bundle's entity directory, and the API tests would pass even if the
     * resources were not discovered through the registered bundle.
     */
    public function getProjectDir(): string
    {
        return self::tmpDir().'/'.$this->environment;
    }

    public function getCacheDir(): string
    {
        return self::tmpDir().'/'.$this->environment.'/cache';
    }

    public function getLogDir(): string
    {
        return self::tmpDir().'/'.$this->environment.'/log';
    }

    /** The test log of this kernel: the channels `webhook` and `request`. */
    public function logFile(): string
    {
        return $this->getLogDir().'/'.$this->environment.'.log';
    }

    /** The time of the frozen `clock` service in Unix seconds. */
    public static function frozenNow(): int
    {
        return new \DateTimeImmutable(self::FROZEN_NOW)->getTimestamp();
    }

    public function hasPermissionVoter(): bool
    {
        return self::ENV_NO_VOTER !== $this->environment;
    }

    public function hasMonolog(): bool
    {
        return self::ENV_MINIMAL !== $this->environment;
    }

    /** Whether the host replaces the process engine port with the {@see FakeProcessEngine}. */
    public function hasFakeEngine(): bool
    {
        return \in_array($this->environment, [self::ENV_FAKE_ENGINE, self::ENV_CATCH_UP, self::ENV_CLASSIFIER], true);
    }

    /** Whether FlowableBundle is registered (it needs MonologBundle). */
    public function hasFlowable(): bool
    {
        return (self::ENV_FLOWABLE === $this->environment || $this->hasFakeAgent() || $this->hasNeuron()) && $this->hasMonolog();
    }

    /** Whether the host provides the answer agent {@see FakeAnswerAgent} (the answer variants). */
    public function hasFakeAgent(): bool
    {
        return \in_array($this->environment, [self::ENV_ANSWER, self::ENV_ANSWER_GITLAB_OFF, self::ENV_ANSWER_NO_GITLAB_LIBRARY], true);
    }

    /**
     * Whether the bundle of dmstr/neuron-ai-bundle is registered
     * ({@see self::ENV_NEURON}); only in the form "installed" of the test
     * run, where the package is installed.
     */
    public function hasNeuron(): bool
    {
        return self::ENV_NEURON === $this->environment;
    }

    /** Whether the answer worker runs with the settings of the answer variants (the host's fake agent or the Neuron agent). */
    public function hasAnswerSettings(): bool
    {
        return $this->hasFakeAgent() || $this->hasNeuron();
    }

    /** Whether symfony/mcp-bundle is registered and serves the MCP tools ({@see self::ENV_MCP}). */
    public function hasMcp(): bool
    {
        return self::ENV_MCP === $this->environment;
    }

    /** Whether the host provides the classifier agent {@see FakeClassifierAgent}. */
    public function hasFakeClassifier(): bool
    {
        return self::ENV_CLASSIFIER === $this->environment;
    }

    /**
     * Host-application wiring that needs the complete container: the list of
     * registered permissions, the actor of audit-log entries and, in
     * {@see self::ENV_NO_CLOCK}, the removal of the clock.
     */
    public function process(ContainerBuilder $container): void
    {
        $registered = [];
        foreach ($container->findTaggedServiceIds(self::PERMISSION_TAG) as $tags) {
            foreach ($tags as $attributes) {
                if (\is_string($attributes['permission'] ?? null)) {
                    $registered[$attributes['permission']] = true;
                }
            }
        }
        $registered = array_keys($registered);
        sort($registered);
        $container->setParameter(self::PERMISSIONS_REGISTERED_PARAMETER, $registered);

        if ($container->hasDefinition('gedmo.listener.loggable')) {
            $container->getDefinition('gedmo.listener.loggable')
                ->addMethodCall('setActorProvider', [new Reference(TestActorProvider::class)]);
        }

        // Nothing of the host uses the reply client; public, so the tests can
        // fetch it instead of the container dropping the unused service.
        if ($container->hasDefinition(GitlabReplyClient::class)) {
            $container->getDefinition(GitlabReplyClient::class)->setPublic(true);
        }
        // The engine port, the starter (used by the message handler only),
        // the catch-up (used by its command only), the pruner and the
        // transports, so the tests can fetch them.
        if ($container->hasAlias(ProcessEngineInterface::class)) {
            $container->getAlias(ProcessEngineInterface::class)->setPublic(true);
        }
        // The same for the answer worker, where it is registered, and the
        // handler registry of FlowableBundle's runner.
        foreach ([ProcessStarter::class, ProcessStartCatchUp::class, WebhookEventPruner::class, self::TRANSPORT_SERVICE, self::HOST_TRANSPORT_SERVICE, AnswerHandler::class, ErrorAnswerHandler::class, AnswerJobSteps::class, GitlabAnswerReplyPort::class, ExternalWorkerHandlerRegistry::class, EventClassifier::class, ClassificationCatchUp::class, AgentPublisher::class] as $id) {
            if ($container->hasDefinition($id)) {
                $container->getDefinition($id)->setPublic(true);
            }
        }

        // As in a host without symfony/clock: FrameworkBundle registers no
        // `clock` service then. Runs after the bundle's own passes and
        // before the optional references are resolved.
        if (self::ENV_NO_CLOCK === $this->environment) {
            $container->removeDefinition('clock');
            foreach ([ClockInterface::class, PsrClockInterface::class, 'clock'] as $alias) {
                if ($container->hasAlias($alias)) {
                    $container->removeAlias($alias);
                }
            }
        }
    }

    private static function tmpDir(): string
    {
        return sys_get_temp_dir().'/dmstr-webhook-bundle-tests';
    }

    /**
     * Not the repository's `config/` (the bundle's service definitions): in
     * debug mode FrameworkBundle dumps `reference.php` into an existing
     * config directory. This one does not exist, so nothing is written.
     */
    private function getConfigDir(): string
    {
        return self::tmpDir().'/'.$this->environment.'/config';
    }

    private function configureContainer(ContainerConfigurator $container): void
    {
        $container->parameters()
            ->set(self::PERMISSION_MAP_PARAMETER, TestRoles::PERMISSIONS)
            // Required by dmstr/api-configuration-bundle (OAuth callback of
            // its connection types); no test follows it.
            ->set('app.oauth.redirect_uri', 'http://localhost/api/oauth/callback');

        $container->extension('framework', [
            'test' => true,
            'secret' => 'test-secret',
            'http_method_override' => false,
            'handle_all_throwables' => true,
            'php_errors' => ['log' => true],
            'router' => ['default_uri' => 'http://localhost'],
            'trusted_proxies' => '127.0.0.1',
            'trusted_headers' => ['x-forwarded-for'],
            'property_info' => ['with_constructor_extractor' => true],
            'validation' => ['not_compromised_password' => false],
            // The bundle uses neither the component's webhook controller
            // nor its consumers (README, FrameworkBundle integration).
            'webhook' => ['enabled' => false],
            'remote_event' => ['enabled' => false],
            'lock' => self::ENV_MINIMAL === $this->environment ? false : 'flock',
            'http_client' => ['enabled' => self::ENV_MINIMAL !== $this->environment],
            'messenger' => self::ENV_DEFAULT_TRANSPORT === $this->environment
                ? [
                    'transports' => [self::HOST_TRANSPORT => self::MESSENGER_TRANSPORT_DSN],
                    'routing' => [HostTestMessage::class => self::HOST_TRANSPORT],
                ]
                : [
                    'transports' => [self::MESSENGER_TRANSPORT => self::MESSENGER_TRANSPORT_DSN],
                ],
            'cache' => [
                'app' => 'cache.adapter.array',
                'pools' => [
                    // Not an array pool, see the class comment.
                    'cache.rate_limiter' => ['adapter' => 'cache.adapter.filesystem'],
                ],
            ],
        ]);

        $firewalls = [
            // The intake authenticates the sender with the endpoint's
            // secret, not with a user token.
            'webhook' => [
                'pattern' => '^/webhook/',
                'stateless' => true,
            ],
            'api' => [
                'pattern' => '^'.self::API_PREFIX,
                'stateless' => true,
                'provider' => 'test_users',
                'custom_authenticators' => [TestHeaderAuthenticator::class],
                'entry_point' => TestHeaderAuthenticator::class,
            ],
        ];
        // Only whether a login is needed; the operations and tools check
        // their permissions themselves.
        $accessControl = [
            ['path' => '^/webhook/', 'methods' => ['POST'], 'roles' => 'PUBLIC_ACCESS'],
            ['path' => '^'.self::API_PREFIX, 'roles' => 'IS_AUTHENTICATED_FULLY'],
        ];
        if ($this->hasMcp()) {
            // The MCP endpoint, authenticated like the admin API.
            $firewalls['mcp'] = ['pattern' => '^'.self::MCP_PATH] + $firewalls['api'];
            $accessControl[] = ['path' => '^'.self::MCP_PATH, 'roles' => 'IS_AUTHENTICATED_FULLY'];
        }
        $firewalls['main'] = ['lazy' => true];

        $container->extension('security', [
            'providers' => [
                'test_users' => ['memory' => ['users' => []]],
            ],
            'role_hierarchy' => TestRoles::HIERARCHY,
            'firewalls' => $firewalls,
            'access_control' => $accessControl,
        ]);

        $container->extension('doctrine', [
            'dbal' => [
                'url' => '%env(resolve:DATABASE_URL)%',
                'use_savepoints' => true,
            ],
            'orm' => [
                'enable_native_lazy_objects' => true,
                'naming_strategy' => 'doctrine.orm.naming_strategy.underscore_number_aware',
                // AUTO ids on PostgreSQL with DBAL 3: IDENTITY, as a host
                // configures it. The audit-log table was created with a
                // SERIAL column under another name, so SEQUENCE would ask
                // for a sequence that does not exist.
                'identity_generation_preferences' => [
                    PostgreSQLPlatform::class => 'identity',
                ],
                // The entities of the platform bundles, as a host maps them;
                // this bundle prepends its own.
                'mappings' => [
                    'DmstrApiConfiguration' => self::attributeMapping(ApiConfiguration::class, 'Dmstr\\ApiConfiguration\\Entity'),
                    'DmstrDoctrineAuditLog' => self::attributeMapping(LogEntry::class, 'Dmstr\\DoctrineAuditLog\\Entity'),
                    'GedmoLoggable' => self::attributeMapping(AbstractLogEntry::class, 'Gedmo\\Loggable\\Entity\\MappedSuperclass'),
                ],
            ],
        ]);

        $container->extension('doctrine_migrations', [
            'storage' => [
                'table_storage' => ['table_name' => 'doctrine_migration_versions'],
            ],
        ]);

        $container->extension('api_platform', [
            'title' => 'webhook-bundle tests',
            'docs_formats' => [
                'jsonld' => ['application/ld+json'],
                'jsonopenapi' => ['application/vnd.openapi+json'],
            ],
            'defaults' => [
                'stateless' => true,
            ],
            'serializer' => ['hydra_prefix' => true],
            'enable_swagger_ui' => false,
            'enable_re_doc' => false,
        ]);

        if ($this->hasMcp()) {
            $container->extension('mcp', [
                'servers' => [
                    self::MCP_SERVER => [
                        'registry' => ['tools' => ['*']],
                        'http' => ['path' => self::MCP_PATH],
                    ],
                ],
            ]);
        }

        $container->extension('dmstr_api_platform_utils', [
            'credential_encryption' => [
                'key' => self::INSECURE_TEST_KEY,
            ],
            'relation_labels' => ['enabled' => true],
        ]);

        $webhook = [
            'adapters' => \in_array($this->environment, [self::ENV_GITLAB_OFF, self::ENV_ANSWER_GITLAB_OFF], true)
                ? array_replace(self::ADAPTERS, [GitlabParser::SOURCE => false])
                : self::ADAPTERS,
        ];
        if (self::ENV_CATCH_UP === $this->environment) {
            $webhook['catch_up'] = ['min_age' => self::CATCH_UP_MIN_AGE, 'max_age' => self::CATCH_UP_MAX_AGE];
        }
        if ($this->hasAnswerSettings()) {
            $webhook['answer'] = [
                'claim_lease' => self::ANSWER_CLAIM_LEASE,
                'max_attempts' => self::ANSWER_MAX_ATTEMPTS,
                'retry_delay' => self::ANSWER_RETRY_DELAY,
                'tool_project_arguments' => self::ANSWER_TOOLS,
            ];
            if ($this->hasFakeAgent()) {
                $webhook['answer']['write_tools'] = self::ANSWER_WRITE_TOOLS;
            }
        }
        $container->extension('dmstr_webhook', $webhook);

        if ($this->hasMonolog()) {
            $container->extension('monolog', [
                'handlers' => [
                    // Every line of `webhook` and `request`, unbuffered.
                    'webhook' => [
                        'type' => 'stream',
                        'path' => '%kernel.logs_dir%/%kernel.environment%.log',
                        'level' => 'debug',
                        'channels' => ['webhook', 'request'],
                    ],
                ],
            ]);
        }

        $services = $container->services()
            ->defaults()
            ->autowire()
            ->autoconfigure();

        // The frozen clock; public, so tests read the time they sign with.
        $services->set('clock', MockClock::class)
            ->args([self::FROZEN_NOW])
            ->public();

        // The application's input-schema resolver, part of the resolver
        // chain of dmstr/openapi-json-schema-bundle; it knows no schema
        // directory of its own.
        $services->set(OperationInputSchemaResolver::class)
            ->arg('$schemaBasePaths', [])
            ->tag('dmstr_openapi_json_schema.input_resolver', ['priority' => 0]);

        $services->set(TestHeaderAuthenticator::class);
        $services->set(TestActorProvider::class);
        // Tagged `dmstr_webhook.adapter` through its #[AsWebhookAdapter].
        $services->set(FilterAttributesTestAdapter::class);
        $services->set(ContextTestAdapter::class);
        $services->set(ActorlessTestAdapter::class);
        // Records the hand-over of endpoints in the mode `handler` (static
        // state, reset by the tests that read it); tagged
        // `dmstr_webhook.delivery_handler` through autoconfiguration.
        $services->set(RecordingDeliveryHandler::class);

        if (self::ENV_REPLY_TRANSPORT === $this->environment) {
            // The host's own reply transport, as its end-to-end tests set it.
            $services->set(WebhookBundle::REPLY_HTTP_CLIENT, MockHttpClient::class);
        }

        if ($this->hasFakeAgent()) {
            // The host's own answer agent; its alias wins over the bundle's.
            $services->set(FakeAnswerAgent::class)->public();
            $services->alias(AnswerAgentInterface::class, FakeAnswerAgent::class)->public();
        }
        if (\in_array($this->environment, [self::ENV_ANSWER, self::ENV_NEURON], true)) {
            // The host's reply transport, recording every request to GitLab.
            $services->set(RecordingGitlabHttpClient::class)->public();
            $services->set(WebhookBundle::REPLY_HTTP_CLIENT, MockHttpClient::class)
                ->factory([service(RecordingGitlabHttpClient::class), 'client']);
        }

        if ($this->hasNeuron()) {
            $this->configureNeuron($container, $services);
        }

        if ($this->hasFakeClassifier()) {
            // The host's own classifier agent.
            $services->set(FakeClassifierAgent::class)->public();
            $services->alias(ClassifierAgentInterface::class, FakeClassifierAgent::class)->public();
        }

        if ($this->hasFakeEngine()) {
            // The host's own engine port; its definitions win over the
            // bundle's alias.
            $services->set(FakeProcessEngine::class)->public();
            $services->alias(ProcessEngineInterface::class, FakeProcessEngine::class)->public();
        }

        if ($this->hasPermissionVoter()) {
            // Autoconfiguration adds the `security.voter` tag; public so that
            // tests can tell the variants apart.
            $services->set(TestPermissionVoter::class)
                ->args([
                    service('security.role_hierarchy'),
                    param(self::PERMISSIONS_REGISTERED_PARAMETER),
                    param(self::PERMISSION_MAP_PARAMETER),
                ])
                ->public();
        }
    }

    /**
     * The host side of dmstr/neuron-ai-bundle in {@see self::ENV_NEURON}, as
     * its own test kernel wires it: the entities of
     * dmstr/symfony-job-queue-bundle, the bundle's settings, its in-memory
     * transports and the test seams of `src/Testing` of the package
     * ({@see FakeProviderFactory} as {@see ProviderFactory}, so no model
     * provider is contacted, and the fakes of MCP, JWT and model lists).
     */
    private function configureNeuron(ContainerConfigurator $container, DefaultsConfigurator $services): void
    {
        $container->extension('doctrine', [
            'orm' => [
                'mappings' => [
                    'DmstrSymfonyJobQueue' => self::attributeMapping(Job::class, 'Dmstr\\SymfonyJobQueue\\Entity'),
                ],
            ],
        ]);
        $container->extension('framework', [
            'messenger' => [
                'transports' => [
                    'async' => 'in-memory://',
                    'maintenance' => 'in-memory://',
                ],
                'routing' => [
                    JobMessage::class => 'async',
                ],
            ],
        ]);
        $container->extension('dmstr_neuron_ai', [
            'artifacts' => ['root' => self::tmpDir().'/'.$this->environment.'/artifacts'],
            'anonymous' => ['address_hash_key' => 'test-address-hash-key'],
        ]);

        $services->set(FakeProviderFactory::class)->public();
        $services->alias(ProviderFactory::class, FakeProviderFactory::class)->public();
        $services->set(FakeMcpTransportFactory::class);
        $services->alias(McpTransportFactoryInterface::class, FakeMcpTransportFactory::class);
        $services->set(FakeCurrentJwtProvider::class);
        $services->alias(CurrentJwtProviderInterface::class, FakeCurrentJwtProvider::class);
        $services->set(FakeModelLister::class);
        $services->alias(ModelListerInterface::class, FakeModelLister::class);
        $services->set(FakeModelDescriber::class);
        $services->alias(ModelDescriberInterface::class, FakeModelDescriber::class);
    }

    private function configureRoutes(RoutingConfigurator $routes): void
    {
        $routes->import('.', 'api_platform')->prefix(self::API_PREFIX);
        $routes->import('@WebhookBundle/config/routes.yaml');
        $routes->import('@ApiConfigurationBundle/config/routes.yaml');
        if ($this->hasMcp()) {
            $routes->import('.', 'mcp');
        }
    }

    /**
     * Attribute mapping of the directory that holds $class.
     *
     * @param class-string $class
     *
     * @return array{type: string, is_bundle: bool, dir: string, prefix: string}
     */
    private static function attributeMapping(string $class, string $prefix): array
    {
        return [
            'type' => 'attribute',
            'is_bundle' => false,
            'dir' => \dirname((string) new \ReflectionClass($class)->getFileName()),
            'prefix' => $prefix,
        ];
    }
}

// - revised 2026-12-01 (project dir outside the bundle, API Platform discovers the bundle's resources)
// - revised 2026-12-03 (test-only adapter with filter attributes for the route rules)
// - revised 2026-12-03 (test-only adapters test_context and test_actorless for the intake modes)
// - revised 2026-12-03 (GitLab adapter enabled)
// - revised 2026-12-03 (Basecamp 4 adapter enabled)
// - revised 2026-12-04 (GitLab reply client: variants without library, with the adapter off, with the host's transport, minimal without http_client)
// - revised 2026-12-05 (process engine port: variants with FlowableBundle and with the fake engine, Messenger with an in-memory transport)
// - revised 2026-12-05 (process start: variant with the bundle's default transport, public starter and transports)
// - revised 2026-12-06 (process start catch-up: variant with a non-default window, public catch-up service)
// - revised 2026-12-07 (answer worker: variants with the host's agent, with the adapter off and without the GitLab library; public answer services)
// - revised 2026-12-08 (public pruner)
// - revised 2026-12-08 (classifier worker: variant with the host's classifier agent, public classifier services)
