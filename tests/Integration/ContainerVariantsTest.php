<?php

// file generated with AI assistance: Claude Code - 2026-11-30 21:46:11 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\Tests\Integration;

use Dmstr\Flowable\FlowableBundle;
use Dmstr\Flowable\Worker\ExternalWorkerHandlerRegistry;
use Dmstr\Webhook\Adapter\Basecamp4Parser;
use Dmstr\Webhook\Adapter\GitlabParser;
use Dmstr\Webhook\Adapter\StandardWebhooksParser;
use Dmstr\Webhook\Adapter\WebhookAdapterRegistry;
use Dmstr\Webhook\Answer\Agent\AnswerAgentInterface;
use Dmstr\Webhook\Answer\Agent\Neuron\NeuronAnswerAgent;
use Dmstr\Webhook\Answer\AnswerEventsInterface;
use Dmstr\Webhook\Answer\AnswerHandler;
use Dmstr\Webhook\Answer\AnswerJobSteps;
use Dmstr\Webhook\Answer\AnswerSanitizer;
use Dmstr\Webhook\Answer\DoctrineAnswerEvents;
use Dmstr\Webhook\Answer\ErrorAnswerHandler;
use Dmstr\Webhook\Answer\Reply\Gitlab\GitlabAnswerReplyPort;
use Dmstr\Webhook\Classifier\Agent\ClassifierAgentInterface;
use Dmstr\Webhook\Classifier\Agent\Neuron\NeuronClassifierAgent;
use Dmstr\Webhook\Classifier\EventClassifier;
use Dmstr\Webhook\DependencyInjection\Compiler\ResolveAnswerWorkerPass;
use Dmstr\Webhook\Intake\EndpointRateLimiter;
use Dmstr\Webhook\Intake\SlidingWindowLimiter;
use Dmstr\Webhook\Intake\WebhookIntake;
use Dmstr\Webhook\Entity\WebhookEndpoint;
use Dmstr\Webhook\Entity\WebhookEvent;
use Dmstr\Webhook\Log\WebhookSecretRedactionProcessor;
use Dmstr\Webhook\Mcp\WebhookMcpTools;
use Dmstr\Webhook\Process\Flowable\FlowableProcessEngine;
use Dmstr\Webhook\Process\MissingProcessEngine;
use Dmstr\Webhook\Process\AnswerProcess;
use Dmstr\Webhook\Process\ProcessEngineInterface;
use Dmstr\Webhook\Process\Start\ProcessStarter;
use Dmstr\Webhook\Process\Start\ProcessStartFailureListener;
use Dmstr\Webhook\Process\Start\StartProcess;
use Dmstr\Webhook\Process\Start\StartProcessHandler;
use Dmstr\Webhook\Reply\Gitlab\GitlabReplyClient;
use Dmstr\Webhook\Tests\Kernel\TestKernel;
use Dmstr\Webhook\Tests\Support\FakeAnswerAgent;
use Dmstr\Webhook\Tests\Support\FakeProcessEngine;
use Dmstr\Webhook\Tests\Support\HostTestMessage;
use Dmstr\Webhook\Tests\Support\NeuronAiBundleForm;
use Dmstr\Webhook\Tests\Support\TransportDrain;
use Dmstr\Webhook\WebhookBundle;
use Monolog\Logger;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Psr\Clock\ClockInterface;
use Symfony\AI\McpBundle\McpBundle;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Messenger\Event\WorkerMessageFailedEvent;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;
use Symfony\Component\Messenger\Stamp\ReceivedStamp;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;
use Symfony\Component\Messenger\Transport\Sync\SyncTransport;
use Symfony\Component\Webhook\Exception\RejectWebhookException;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * The container of a host application with and without the optional
 * services the bundle uses, without database:
 *
 * - with the `clock` service, the Standard Webhooks adapter takes it for
 *   its replay window (the test kernel's clock is frozen);
 * - without a `clock` service (a host without symfony/clock) the container
 *   builds and the adapter falls back to the system time;
 * - without a lock factory, without MonologBundle and without `http_client`
 *   (all suggested only) the container builds and the intake services are
 *   complete, the GitLab and Basecamp 4 adapters included; the GitLab reply
 *   client, which has no transport then, is not registered; FlowableBundle
 *   (installed with dmstr/flowable-bundle, a hard requirement) is not
 *   registered either, so the process engine port is the missing
 *   implementation;
 * - the GitLab reply client is registered only with
 *   m4tthumphrey/php-gitlab-api installed and the adapter `gitlab` enabled,
 *   over the application's `http_client` or the host's own reply transport;
 * - the process engine port is the Flowable implementation only with
 *   FlowableBundle registered, the missing implementation without it although
 *   dmstr/flowable-bundle is installed, and the host's own engine where the
 *   host defines one;
 * - the start message of a routed event goes to the transport `webhook`
 *   and is not handled in the request; a received one is handled by the
 *   bundle's handler, the failure listener and the starter's log channel
 *   are wired; where the host defines no transport `webhook`, the bundle's
 *   default (in memory) takes the start message while the host's routing of
 *   its own messages holds; in no variant is the transport synchronous;
 * - the answer worker (both handlers and their collaborators) is registered
 *   and known to FlowableBundle's runner by its two topics only with an
 *   agent (here the host's own) and a reply port (the GitLab one, over the
 *   host's reply transport), with the settings of `dmstr_webhook.answer`;
 *   without an agent (no bundle of dmstr/neuron-ai-bundle registered and
 *   no host agent: every other variant), without the adapter `gitlab` or
 *   without its library none of it is there, and the container builds;
 * - the four MCP tools are declared in every variant, but served only where
 *   symfony/mcp-bundle is registered ({@see TestKernel::ENV_MCP}): every
 *   other variant has it installed but not registered, has no MCP route and
 *   builds unchanged.
 *
 * The class runs in both forms of the test run ({@see NeuronAiBundleForm}):
 * with dmstr/neuron-ai-bundle removed it proves the container without the
 * package, with it installed that an installed but unregistered bundle
 * changes nothing.
 */
final class ContainerVariantsTest extends KernelTestCase
{
    private const string WHSEC = 'whsec_MfKQ9r8GKYqrTwjUPD8ILPZIo2LaLaSw';
    private const string BODY = '{"type":"invoice.paid"}';

    public function testTheAdapterUsesTheClockService(): void
    {
        self::bootKernel();
        $container = self::getContainer();
        self::assertInstanceOf(MockClock::class, $container->get('clock'));
        $parser = self::standardWebhooks();
        self::assertSame($container->get('clock'), self::clockOf($parser));

        // The frozen time is days away from the run time: only the clock
        // makes this delivery current.
        self::assertSame('msg_frozen', $parser->parse(self::signed('msg_frozen', TestKernel::frozenNow()), self::WHSEC)?->getId());

        $this->expectException(RejectWebhookException::class);
        $parser->parse(self::signed('msg_now', time()), self::WHSEC);
    }

    public function testTheContainerBuildsWithoutAClockService(): void
    {
        self::bootKernel(['environment' => TestKernel::ENV_NO_CLOCK]);
        $container = self::getContainer();
        self::assertFalse($container->has('clock'));
        self::assertFalse($container->has(ClockInterface::class));

        $parser = self::standardWebhooks();
        self::assertNull(self::clockOf($parser));
        self::assertSame('msg_now', $parser->parse(self::signed('msg_now', time()), self::WHSEC)?->getId());

        $this->expectException(RejectWebhookException::class);
        $parser->parse(self::signed('msg_frozen', TestKernel::frozenNow()), self::WHSEC);
    }

    public function testTheContainerBuildsWithoutLockFactoryAndMonologBundle(): void
    {
        $kernel = self::bootKernel(['environment' => TestKernel::ENV_MINIMAL]);
        self::assertArrayNotHasKey('MonologBundle', $kernel->getBundles());
        $container = self::getContainer();

        self::assertFalse($container->has('lock.factory'));
        self::assertFalse($container->has('monolog.logger.'.WebhookBundle::LOG_CHANNEL));
        self::assertInstanceOf(EndpointRateLimiter::class, $container->get(EndpointRateLimiter::class));
        self::assertNull(new \ReflectionProperty(SlidingWindowLimiter::class, 'lockFactory')->getValue(new \ReflectionProperty(EndpointRateLimiter::class, 'limiter')->getValue($container->get(EndpointRateLimiter::class))));
        self::assertInstanceOf(WebhookIntake::class, $container->get(WebhookIntake::class));
        self::assertTrue($container->get(WebhookAdapterRegistry::class)->has('passthrough'));
        // The GitLab and Basecamp 4 adapters need none of the optional services.
        self::assertInstanceOf(GitlabParser::class, $container->get(WebhookAdapterRegistry::class)->get(GitlabParser::SOURCE));
        self::assertInstanceOf(Basecamp4Parser::class, $container->get(WebhookAdapterRegistry::class)->get(Basecamp4Parser::SOURCE));
        // Without MonologBundle nothing uses the redaction processor, so the
        // container drops the unused private service.
        self::assertFalse($container->has(WebhookSecretRedactionProcessor::class));
        // Library and adapter are there, the transport is not.
        self::assertFalse($container->has('http_client'));
        self::assertFalse($container->has(GitlabReplyClient::class));
        // FlowableBundle needs MonologBundle; the port stays injectable.
        self::assertArrayNotHasKey('FlowableBundle', $kernel->getBundles());
        self::assertInstanceOf(MissingProcessEngine::class, $container->get(ProcessEngineInterface::class));
    }

    public function testTheProcessEngineIsMissingWithoutFlowableBundle(): void
    {
        $kernel = self::bootKernel();

        self::assertTrue(class_exists(FlowableBundle::class));
        self::assertArrayNotHasKey('FlowableBundle', $kernel->getBundles());
        self::assertInstanceOf(MissingProcessEngine::class, self::getContainer()->get(ProcessEngineInterface::class));
        self::assertFalse(self::getContainer()->has(FlowableProcessEngine::class));
    }

    public function testTheProcessEngineIsFlowableWithFlowableBundle(): void
    {
        $kernel = self::bootKernel(['environment' => TestKernel::ENV_FLOWABLE]);
        self::assertArrayHasKey('FlowableBundle', $kernel->getBundles());
        self::assertArrayHasKey('MonologBundle', $kernel->getBundles());
        $container = self::getContainer();

        $engine = $container->get(ProcessEngineInterface::class);
        self::assertInstanceOf(FlowableProcessEngine::class, $engine);
        // The locator's resolve() as a closure; resolving needs a database.
        self::assertInstanceOf(\Closure::class, new \ReflectionProperty(FlowableProcessEngine::class, 'resolveClient')->getValue($engine));
    }

    public function testTheHostReplacesTheProcessEngine(): void
    {
        $kernel = self::bootKernel(['environment' => TestKernel::ENV_FAKE_ENGINE]);
        self::assertArrayNotHasKey('FlowableBundle', $kernel->getBundles());
        $container = self::getContainer();

        self::assertInstanceOf(FakeProcessEngine::class, $container->get(ProcessEngineInterface::class));
        self::assertSame($container->get(FakeProcessEngine::class), $container->get(ProcessEngineInterface::class));
    }

    public function testTheGitlabReplyClientIsUnknownWithoutTheLibrary(): void
    {
        self::bootKernel(['environment' => TestKernel::ENV_NO_GITLAB_LIBRARY]);
        $container = self::getContainer();

        self::assertContains(GitlabParser::SOURCE, $container->getParameter('dmstr_webhook.enabled_adapters'));
        self::assertTrue($container->has('http_client'));
        self::assertFalse($container->has(GitlabReplyClient::class));
        // The adapter itself needs no library.
        self::assertInstanceOf(GitlabParser::class, $container->get(WebhookAdapterRegistry::class)->get(GitlabParser::SOURCE));
    }

    public function testTheGitlabReplyClientIsUnknownWithTheAdapterOff(): void
    {
        self::bootKernel(['environment' => TestKernel::ENV_GITLAB_OFF]);
        $container = self::getContainer();

        self::assertNotContains(GitlabParser::SOURCE, $container->getParameter('dmstr_webhook.enabled_adapters'));
        self::assertTrue(class_exists(\Gitlab\Client::class));
        self::assertFalse($container->has(GitlabReplyClient::class));
        self::assertFalse($container->get(WebhookAdapterRegistry::class)->has(GitlabParser::SOURCE));
    }

    public function testTheGitlabReplyClientUsesTheApplicationsHttpClient(): void
    {
        self::bootKernel();
        $container = self::getContainer();

        self::assertTrue($container->has(GitlabReplyClient::class));
        $transport = self::transportOf($container->get(GitlabReplyClient::class));
        self::assertNotInstanceOf(MockHttpClient::class, $transport);
        // The log channel `webhook`, like every service of the bundle.
        $logger = new \ReflectionProperty(GitlabReplyClient::class, 'webhookLogger')->getValue($container->get(GitlabReplyClient::class));
        self::assertInstanceOf(Logger::class, $logger);
        self::assertSame(WebhookBundle::LOG_CHANNEL, $logger->getName());
    }

    public function testTheHostReplacesTheReplyTransport(): void
    {
        self::bootKernel(['environment' => TestKernel::ENV_REPLY_TRANSPORT]);
        $container = self::getContainer();

        self::assertSame('dmstr_webhook.reply_http_client', WebhookBundle::REPLY_HTTP_CLIENT);
        // The client keeps a copy of the transport without redirects.
        self::assertInstanceOf(MockHttpClient::class, self::transportOf($container->get(GitlabReplyClient::class)));
    }

    public function testTheStartMessageIsSentToTheTransportWebhookAndNotHandled(): void
    {
        self::bootKernel();
        $container = self::getContainer();
        $transport = self::inMemory($container->get(TestKernel::TRANSPORT_SERVICE));

        $eventId = '0193a5b0-0000-7000-8000-0000000000aa';
        $envelope = self::bus()->dispatch(new StartProcess($eventId));

        self::assertSame([], $envelope->all(HandledStamp::class), 'not handled in the request');
        self::assertSame([$eventId], TransportDrain::eventIds($transport->getSent()));
        self::assertSame([], $transport->getAcknowledged());
    }

    public function testTheWorkerSideIsWired(): void
    {
        self::bootKernel();
        $container = self::getContainer();

        // A received message is handled: the handler of the bundle runs the
        // starter, which has nothing to do for an invalid id (no database).
        $envelope = self::bus()->dispatch(new StartProcess('not-a-uuid'), [new ReceivedStamp(TestKernel::MESSENGER_TRANSPORT)]);
        $handled = $envelope->all(HandledStamp::class);
        self::assertCount(1, $handled);
        self::assertInstanceOf(HandledStamp::class, $handled[0]);
        self::assertStringStartsWith(StartProcessHandler::class, $handled[0]->getHandlerName());

        // The failure listener, after Messenger's retry listener.
        $dispatcher = $container->get('event_dispatcher');
        self::assertInstanceOf(EventDispatcherInterface::class, $dispatcher);
        $listeners = array_filter($dispatcher->getListeners(WorkerMessageFailedEvent::class), static fn (mixed $listener): bool => \is_array($listener) && $listener[0] instanceof ProcessStartFailureListener);
        self::assertCount(1, $listeners);
        self::assertSame(0, $dispatcher->getListenerPriority(WorkerMessageFailedEvent::class, array_values($listeners)[0]));

        // The starter logs on the channel `webhook`.
        $logger = new \ReflectionProperty(ProcessStarter::class, 'webhookLogger')->getValue($container->get(ProcessStarter::class));
        self::assertInstanceOf(Logger::class, $logger);
        self::assertSame(WebhookBundle::LOG_CHANNEL, $logger->getName());
    }

    public function testTheBundlesDefaultTransportWhereTheHostDefinesNone(): void
    {
        self::bootKernel(['environment' => TestKernel::ENV_DEFAULT_TRANSPORT]);
        $container = self::getContainer();
        $transport = self::inMemory($container->get(TestKernel::TRANSPORT_SERVICE));
        $host = self::inMemory($container->get(TestKernel::HOST_TRANSPORT_SERVICE));
        self::assertNotSame($transport, $host);
        self::assertSame('in-memory://', WebhookBundle::DEFAULT_TRANSPORT_DSN);

        self::bus()->dispatch(new HostTestMessage());
        self::bus()->dispatch(new StartProcess('0193a5b0-0000-7000-8000-0000000000bb'));

        // The host's routing of its own message and the bundle's routing
        // of the start message both hold.
        self::assertCount(1, $host->getSent());
        self::assertInstanceOf(HostTestMessage::class, $host->getSent()[0]->getMessage());
        self::assertSame(['0193a5b0-0000-7000-8000-0000000000bb'], TransportDrain::eventIds($transport->getSent()));
        self::assertCount(1, $transport->getSent());
    }

    public function testTheAnswerWorkerWithTheHostsAgentAndTheGitlabReplyPort(): void
    {
        $kernel = self::bootKernel(['environment' => TestKernel::ENV_ANSWER]);
        self::assertArrayHasKey('FlowableBundle', $kernel->getBundles());
        $container = self::getContainer();

        $agent = $container->get(AnswerAgentInterface::class);
        self::assertInstanceOf(FakeAnswerAgent::class, $agent);
        self::assertFalse($container->has(NeuronAnswerAgent::class));

        $handler = $container->get(AnswerHandler::class);
        $errorHandler = $container->get(ErrorAnswerHandler::class);
        self::assertInstanceOf(AnswerHandler::class, $handler);
        self::assertInstanceOf(ErrorAnswerHandler::class, $errorHandler);

        // Tagged `flowable.external_worker_handler`: the runner's registry
        // collects exactly the tagged handlers.
        $registry = $container->get(ExternalWorkerHandlerRegistry::class);
        self::assertInstanceOf(ExternalWorkerHandlerRegistry::class, $registry);
        self::assertContains(AnswerProcess::ANSWER_TOPIC, $registry->topics());
        self::assertContains(AnswerProcess::ERROR_ANSWER_TOPIC, $registry->topics());
        self::assertSame($handler, $registry->get(AnswerProcess::ANSWER_TOPIC));
        self::assertSame($errorHandler, $registry->get(AnswerProcess::ERROR_ANSWER_TOPIC));

        // The settings of `dmstr_webhook.answer`, the tool names verbatim.
        self::assertSame(TestKernel::ANSWER_CLAIM_LEASE, self::property($handler, 'claimLease'));
        self::assertSame(TestKernel::ANSWER_MAX_ATTEMPTS, self::property($handler, 'maxAttempts'));
        self::assertSame(TestKernel::ANSWER_RETRY_DELAY, self::property($handler, 'retryDelay'));
        self::assertSame(TestKernel::ANSWER_TOOLS, self::property($handler, 'toolProjectArguments'));
        self::assertArrayHasKey('gitlab-mcp.get_issue', self::property($handler, 'toolProjectArguments'));
        self::assertSame(TestKernel::ANSWER_CLAIM_LEASE, self::property($errorHandler, 'claimLease'));
        self::assertSame($agent, self::property($handler, 'agent'));

        // The shared steps: the Doctrine events, the GitLab reply port as
        // the only reply port, the frozen clock and the channel `webhook`.
        $steps = $container->get(AnswerJobSteps::class);
        self::assertInstanceOf(AnswerJobSteps::class, $steps);
        self::assertSame($steps, self::property($handler, 'steps'));
        self::assertSame($steps, self::property($errorHandler, 'steps'));
        self::assertInstanceOf(DoctrineAnswerEvents::class, $steps->events());
        $ports = self::property($steps, 'replyPorts');
        self::assertIsIterable($ports);
        $ports = iterator_to_array($ports, false);
        self::assertCount(1, $ports);
        self::assertSame($container->get(GitlabAnswerReplyPort::class), $ports[0]);
        self::assertSame($container->get('clock'), self::property($steps, 'clock'));
        $logger = $steps->logger();
        self::assertInstanceOf(Logger::class, $logger);
        self::assertSame(WebhookBundle::LOG_CHANNEL, $logger->getName());

        // The port posts through the GitLab reply client over the host's transport.
        $client = self::property($ports[0], 'client');
        self::assertInstanceOf(GitlabReplyClient::class, $client);
        self::assertInstanceOf(MockHttpClient::class, self::transportOf($client));
    }

    /** @return iterable<string, array{string}> */
    public static function variantsWithoutAgent(): iterable
    {
        foreach ([TestKernel::ENV_WITH_VOTER, TestKernel::ENV_MINIMAL, TestKernel::ENV_FLOWABLE, TestKernel::ENV_REPLY_TRANSPORT] as $environment) {
            yield $environment => [$environment];
        }
    }

    #[DataProvider('variantsWithoutAgent')]
    public function testNoAnswerWorkerWithoutAnAgent(string $environment): void
    {
        // dmstr/neuron-ai-bundle is installed in one form of the test run
        // and removed in the other; no variant registers its bundle.
        $kernel = self::bootKernel(['environment' => $environment]);
        $container = self::getContainer();

        self::assertFalse($container->has(AnswerAgentInterface::class));
        self::assertFalse($container->has(NeuronAnswerAgent::class));
        self::assertNoAnswerWorker($kernel->getBundles());
        // The reply port is there wherever the reply client is.
        self::assertSame($container->has(GitlabReplyClient::class), $container->has(GitlabAnswerReplyPort::class));
    }

    /** @return iterable<string, array{string}> */
    public static function variantsWithoutReplyPort(): iterable
    {
        foreach ([TestKernel::ENV_ANSWER_GITLAB_OFF, TestKernel::ENV_ANSWER_NO_GITLAB_LIBRARY] as $environment) {
            yield $environment => [$environment];
        }
    }

    #[DataProvider('variantsWithoutReplyPort')]
    public function testNoAnswerWorkerWithoutAReplyPort(string $environment): void
    {
        $kernel = self::bootKernel(['environment' => $environment]);
        self::assertArrayHasKey('FlowableBundle', $kernel->getBundles());
        $container = self::getContainer();

        self::assertInstanceOf(FakeAnswerAgent::class, $container->get(AnswerAgentInterface::class));
        self::assertTrue($container->has('http_client'));
        self::assertFalse($container->has(GitlabReplyClient::class));
        self::assertFalse($container->has(GitlabAnswerReplyPort::class));
        self::assertNoAnswerWorker($kernel->getBundles());
    }

    /** @return iterable<string, array{string}> */
    public static function variants(): iterable
    {
        foreach ([TestKernel::ENV_WITH_VOTER, TestKernel::ENV_NO_CLOCK, TestKernel::ENV_MINIMAL, TestKernel::ENV_FLOWABLE, TestKernel::ENV_FAKE_ENGINE, TestKernel::ENV_DEFAULT_TRANSPORT, TestKernel::ENV_ANSWER, TestKernel::ENV_CLASSIFIER, TestKernel::ENV_MCP] as $environment) {
            yield $environment => [$environment];
        }
    }

    #[DataProvider('variants')]
    public function testTheNeuronClassifierIsNeverRegisteredWithoutItsBundle(string $environment): void
    {
        // No variant registers the bundle of dmstr/neuron-ai-bundle, whether
        // the package is installed or removed: the classifier is the host's
        // own agent or none.
        $kernel = self::bootKernel(['environment' => $environment]);
        self::assertInstanceOf(TestKernel::class, $kernel);
        $container = self::getContainer();

        self::assertFalse($container->has(NeuronClassifierAgent::class));
        self::assertSame($kernel->hasFakeClassifier(), $container->has(ClassifierAgentInterface::class));
        self::assertSame($kernel->hasFakeClassifier(), $container->has(EventClassifier::class));
    }

    /**
     * Form "removed": the package is not installed, so every variant of
     * this class proves the container without it.
     */
    #[Group(NeuronAiBundleForm::REMOVED)]
    public function testNeuronAiBundleIsNotInstalled(): void
    {
        self::assertFalse(NeuronAiBundleForm::installed());
        self::assertFalse(class_exists(ResolveAnswerWorkerPass::NEURON_AGENT_RUNNER));
    }

    /**
     * Form "installed": the package is installed, but no variant of this
     * class registers its bundle, so neither Neuron agent is registered.
     */
    #[Group(NeuronAiBundleForm::INSTALLED)]
    #[DataProvider('variants')]
    public function testNeuronAiBundleIsInstalledButNotRegistered(string $environment): void
    {
        self::assertTrue(NeuronAiBundleForm::installed());
        $kernel = self::bootKernel(['environment' => $environment]);

        self::assertNotContains(WebhookBundle::NEURON_BUNDLE, array_map(static fn (object $bundle): string => $bundle::class, $kernel->getBundles()));
        self::assertFalse(self::getContainer()->has(NeuronAnswerAgent::class));
        self::assertFalse(self::getContainer()->has(NeuronClassifierAgent::class));
    }

    #[DataProvider('variants')]
    public function testTheMcpToolsAreDeclaredEverywhereAndServedOnlyWithTheMcpBundle(string $environment): void
    {
        $kernel = self::bootKernel(['environment' => $environment]);
        self::assertInstanceOf(TestKernel::class, $kernel);
        $container = self::getContainer();

        $tools = [];
        $factory = $container->get('api_platform.metadata.resource.metadata_collection_factory');
        foreach ([WebhookEndpoint::class, WebhookEvent::class] as $class) {
            foreach ($factory->create($class) as $resource) {
                $tools = [...$tools, ...array_keys($resource->getMcp() ?? [])];
            }
        }
        sort($tools);
        $expected = WebhookMcpTools::ALL;
        sort($expected);
        self::assertSame($expected, $tools);

        $bundles = array_map(static fn (object $bundle): string => $bundle::class, $kernel->getBundles());
        self::assertSame($kernel->hasMcp(), \in_array(McpBundle::class, $bundles, true));
        $paths = array_map(static fn ($route): string => $route->getPath(), $container->get('router')->getRouteCollection()->all());
        self::assertSame($kernel->hasMcp(), \in_array(TestKernel::MCP_PATH, $paths, true));
    }

    #[DataProvider('variants')]
    public function testTheTransportWebhookIsNeverSynchronous(string $environment): void
    {
        self::bootKernel(['environment' => $environment]);

        $transport = self::getContainer()->get(TestKernel::TRANSPORT_SERVICE);
        self::assertNotInstanceOf(SyncTransport::class, $transport);
        self::assertInstanceOf(InMemoryTransport::class, $transport);
        self::assertInstanceOf(ProcessStarter::class, self::getContainer()->get(ProcessStarter::class));
    }

    /**
     * None of the answer worker's services is in the container, and the
     * runner of FlowableBundle (where registered) knows neither topic.
     *
     * @param array<string, mixed> $bundles
     */
    private static function assertNoAnswerWorker(array $bundles): void
    {
        $container = self::getContainer();
        foreach ([AnswerHandler::class, ErrorAnswerHandler::class, AnswerJobSteps::class, DoctrineAnswerEvents::class, AnswerSanitizer::class, AnswerEventsInterface::class] as $id) {
            self::assertFalse($container->has($id), $id);
        }
        if (\array_key_exists('FlowableBundle', $bundles)) {
            $registry = $container->get(ExternalWorkerHandlerRegistry::class);
            self::assertInstanceOf(ExternalWorkerHandlerRegistry::class, $registry);
            self::assertNotContains(AnswerProcess::ANSWER_TOPIC, $registry->topics());
            self::assertNotContains(AnswerProcess::ERROR_ANSWER_TOPIC, $registry->topics());
        }
    }

    /** A private property of a service, read through reflection. */
    private static function property(object $service, string $name): mixed
    {
        return new \ReflectionProperty($service, $name)->getValue($service);
    }

    private static function bus(): MessageBusInterface
    {
        $bus = self::getContainer()->get('messenger.default_bus');
        self::assertInstanceOf(MessageBusInterface::class, $bus);

        return $bus;
    }

    private static function inMemory(mixed $transport): InMemoryTransport
    {
        self::assertInstanceOf(InMemoryTransport::class, $transport);

        return $transport;
    }

    private static function transportOf(mixed $client): HttpClientInterface
    {
        self::assertInstanceOf(GitlabReplyClient::class, $client);
        $transport = new \ReflectionProperty(GitlabReplyClient::class, 'httpClient')->getValue($client);
        self::assertInstanceOf(HttpClientInterface::class, $transport);

        return $transport;
    }

    private static function standardWebhooks(): StandardWebhooksParser
    {
        $parser = self::getContainer()->get(WebhookAdapterRegistry::class)->get(StandardWebhooksParser::SOURCE);
        self::assertInstanceOf(StandardWebhooksParser::class, $parser);

        return $parser;
    }

    private static function clockOf(StandardWebhooksParser $parser): ?ClockInterface
    {
        $clock = new \ReflectionProperty(StandardWebhooksParser::class, 'clock')->getValue($parser);
        self::assertTrue(null === $clock || $clock instanceof ClockInterface);

        return $clock;
    }

    private static function signed(string $id, int $timestamp): Request
    {
        $request = Request::create('/webhook/x', 'POST', content: self::BODY);
        $request->headers->set(StandardWebhooksParser::ID_HEADER, $id);
        $request->headers->set(StandardWebhooksParser::TIMESTAMP_HEADER, (string) $timestamp);
        $request->headers->set(StandardWebhooksParser::SIGNATURE_HEADER, StandardWebhooksParser::sign(self::WHSEC, $id, $timestamp, self::BODY));

        return $request;
    }
}

// - revised 2026-12-03 (GitLab adapter in the minimal variant)
// - revised 2026-12-03 (Basecamp 4 adapter in the minimal variant)
// - revised 2026-12-04 (GitLab reply client: library absent, adapter off, default and host transport, minimal without http_client)
// - revised 2026-12-05 (process engine port: Flowable with FlowableBundle, missing without it and in the minimal variant, the host's fake)
// - revised 2026-12-06 (process start: routing to the transport webhook, handler and failure listener wired, the bundle's default transport, never synchronous)
// - revised 2026-12-07 (answer worker: registered with the host's agent and the GitLab reply port, absent without agent or reply port)
// - revised 2026-12-08 (classifier variant: the transport webhook is never synchronous)
// - revised 2026-12-08 (no Neuron classifier agent without dmstr/neuron-ai-bundle, classifier state per variant)
