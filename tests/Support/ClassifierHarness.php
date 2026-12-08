<?php

// file generated with AI assistance: Claude Code - 2026-12-08 10:00:35 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\Tests\Support;

use Dmstr\Webhook\Adapter\GitlabParser;
use Dmstr\Webhook\Adapter\WebhookAdapterRegistry;
use Dmstr\Webhook\Classifier\ClassificationCatchUp;
use Dmstr\Webhook\Classifier\ClassifierMessageBuilder;
use Dmstr\Webhook\Classifier\EventClassifier;
use Dmstr\Webhook\Entity\WebhookEndpoint;
use Dmstr\Webhook\Entity\WebhookEvent;
use Dmstr\Webhook\Model\EndpointMode;
use Dmstr\Webhook\Process\Start\ProcessStartCatchUp;
use Dmstr\Webhook\Process\Start\ProcessStarter;
use Dmstr\Webhook\Routing\EventRouter;
use Dmstr\Webhook\Routing\RouteMatcher;
use Monolog\Logger;
use Monolog\LogRecord;
use PHPUnit\Framework\Assert;
use PHPUnit\Framework\TestCase;
use Psr\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\ServiceLocator;
use Symfony\Component\Uid\Uuid;

/**
 * The classifier worker without kernel and database: the real intake with
 * a classifier available ({@see IntakeHarness} over the in-memory rows),
 * the real {@see EventClassifier} over the same rows with the
 * {@see FakeClassifierAgent}, the real {@see ProcessStarter} with the
 * {@see FakeProcessEngine} (no connection check), the real catch-up
 * ({@see ProcessStartCatchUp} with {@see ClassificationCatchUp}) and one log
 * channel `webhook` for all of them ({@see IntakeHarness::$log}).
 *
 * {@see self::classifying()} delivers a note through the intake to a fresh
 * endpoint in the mode `process` with the classifier agent
 * {@see self::AGENT} and two active routes that no rule matches
 * ({@see self::ROUTES}, event type `push`), so the event becomes
 * `classifying`; {@see self::gitlabClassifying()} does the same with a
 * GitLab note whose text a test chooses.
 */
final class ClassifierHarness
{
    public const string AGENT = 'classifier-agent';
    /** The selectable routes of {@see self::classifying()}, in routing order. */
    public const array ROUTES = ['bugs', 'questions'];
    public const int LEASE = 300;

    public readonly IntakeHarness $intake;
    public readonly FakeClassifierAgent $agent;
    public readonly FakeProcessEngine $engine;
    public readonly Logger $logger;
    public readonly EventClassifier $classifier;
    public readonly ProcessStarter $starter;
    public readonly WebhookAdapterRegistry $adapters;
    public readonly EventRouter $router;

    public function __construct(TestCase $test)
    {
        $this->intake = new IntakeHarness($test, classifierAvailable: true);
        $this->agent = new FakeClassifierAgent();
        $this->engine = new FakeProcessEngine(checkConnection: false);
        $this->logger = new Logger('webhook', [$this->intake->log]);
        $this->adapters = new WebhookAdapterRegistry(new ServiceLocator(IntakeHarness::adapters($this->intake->clock)));
        $this->router = new EventRouter($this->intake->entityManager, new RouteMatcher());
        $this->classifier = $this->classifier();
        $this->starter = new ProcessStarter($this->intake->entityManager, $this->intake->events, $this->engine, $this->logger, $this->intake->clock);
    }

    /** An {@see EventClassifier} over the harness, with another clock if given. */
    public function classifier(?ClockInterface $clock = null): EventClassifier
    {
        return new EventClassifier(
            $this->intake->entityManager,
            $this->intake->events,
            $this->router,
            $this->adapters,
            $this->agent,
            new ClassifierMessageBuilder(),
            $this->intake->bus,
            $this->logger,
            $clock ?? $this->intake->clock,
            self::LEASE,
        );
    }

    /** The catch-up of the process start with the classification part, on $clock. */
    public function catchUp(ClockInterface $clock, bool $classifierAvailable = true, int $minAge = ProcessStartCatchUp::DEFAULT_MIN_AGE, int $maxAge = ProcessStartCatchUp::DEFAULT_MAX_AGE): ProcessStartCatchUp
    {
        $starter = new ProcessStarter($this->intake->entityManager, $this->intake->events, $this->engine, $this->logger, $clock);
        $classifications = new ClassificationCatchUp($this->intake->events, $this->intake->bus, $this->logger, $clock, $minAge, $maxAge, self::LEASE, $classifierAvailable);

        return new ProcessStartCatchUp($this->intake->events, $starter, $this->logger, $clock, $minAge, $maxAge, ProcessStarter::LEASE_SECONDS, $classifications);
    }

    /**
     * A context-adapter endpoint in the mode `process` with the classifier
     * agent, the routes {@see self::ROUTES} (active, event type `push`, so no
     * rule matches a note) and the allowlist of the intake matrix.
     *
     * @param array<string, mixed> $config further fields by setter name
     */
    public function endpoint(string $slug, array $config = []): WebhookEndpoint
    {
        $endpoint = $this->intake->endpoint($slug, mode: EndpointMode::Process, config: $config + [
            'actorId' => IntakeMatrix::BOT_ID,
            'actorHandle' => IntakeMatrix::BOT_HANDLE,
            'allowedActorIds' => [IntakeMatrix::ANN['id']],
            'classifierAgent' => self::AGENT,
        ]);
        foreach (self::ROUTES as $priority => $name) {
            $this->intake->store->route($endpoint, $name, 'push', priority: $priority);
        }

        return $endpoint;
    }

    /**
     * A note delivered to a fresh {@see self::endpoint()}: its `classifying`
     * event (RFC 4122).
     *
     * @param array<string, mixed> $config
     */
    public function classifying(string $slug, array $config = []): string
    {
        $this->endpoint($slug, $config);

        return $this->deliver($slug, IntakeCase::headers(), IntakeMatrix::note(attributes: IntakeMatrix::CLASSIFIER_ATTRIBUTES));
    }

    /**
     * A GitLab note with $text (which must mention the endpoint) delivered
     * to a fresh GitLab endpoint with the classifier agent and the routes
     * {@see self::ROUTES}: its `classifying` event (RFC 4122).
     */
    public function gitlabClassifying(string $slug, string $text): string
    {
        $endpoint = $this->intake->endpoint($slug, GitlabParser::SOURCE, GitlabFixtures::TOKEN, EndpointMode::Process, [
            'actorId' => GitlabFixtures::BOT_ID,
            'actorHandle' => GitlabFixtures::BOT_HANDLE,
            'allowedActorIds' => [GitlabFixtures::ANN_ID],
            'classifierAgent' => self::AGENT,
        ]);
        foreach (self::ROUTES as $priority => $name) {
            $this->intake->store->route($endpoint, $name, 'push', priority: $priority);
        }
        $payload = GitlabFixtures::payload('note-merge-request-mention');
        $payload['object_attributes']['note'] = $text;

        return $this->deliver($slug, GitlabFixtures::headers('note-merge-request-mention'), json_encode($payload, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE));
    }

    /** The id (RFC 4122) of a route by endpoint slug and name. */
    public function routeId(string $slug, string $name): string
    {
        foreach ($this->intake->store->routes as $route) {
            if ($route->getName() === $name && $route->getEndpoint()?->getSlug() === $slug) {
                return $route->getId()->toRfc4122();
            }
        }
        Assert::fail(\sprintf('No route "%s" of "%s".', $name, $slug));
    }

    /** The endpoint of a slug. */
    public function endpointOf(string $slug): WebhookEndpoint
    {
        foreach ($this->intake->store->endpoints as $endpoint) {
            if ($endpoint->getSlug() === $slug) {
                return $endpoint;
            }
        }
        Assert::fail(\sprintf('No endpoint "%s".', $slug));
    }

    /**
     * The row of an event.
     *
     * @return array<string, mixed>
     */
    public function row(string $eventId): array
    {
        return $this->intake->row($eventId);
    }

    /**
     * Every log record so far, rendered as text (message and context).
     */
    public function logText(): string
    {
        $text = '';
        foreach ($this->intake->log->getRecords() as $record) {
            $text .= $record->message.' '.json_encode($record->context, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES)."\n";
        }

        return $text;
    }

    /**
     * The log records with the message.
     *
     * @return list<LogRecord>
     */
    public function records(string $message): array
    {
        return array_values(array_filter($this->intake->log->getRecords(), static fn (LogRecord $record): bool => $record->message === $message));
    }

    /**
     * One delivery through the intake; its one `classifying` event.
     *
     * @param array<string, string> $headers
     */
    private function deliver(string $slug, array $headers, string $body): string
    {
        $outcome = $this->intake->receive($slug, $headers, $body);
        Assert::assertSame(202, $outcome->statusCode());
        Assert::assertCount(1, $outcome->events);
        $eventId = $outcome->events[0]->eventId;
        Assert::assertInstanceOf(Uuid::class, $eventId);
        Assert::assertSame(WebhookEvent::STATUS_CLASSIFYING, $this->row($eventId->toRfc4122())['status']);

        return $eventId->toRfc4122();
    }
}
