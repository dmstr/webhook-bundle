<?php

// file generated with AI assistance: Claude Code - 2026-12-08 10:00:35 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\Classifier;

use Dmstr\Webhook\Adapter\TriggeringNoteTextInterface;
use Dmstr\Webhook\Adapter\WebhookAdapterRegistry;
use Dmstr\Webhook\Classifier\Agent\ClassifierAgentInterface;
use Dmstr\Webhook\Classifier\Agent\ClassifierAgentOutcome;
use Dmstr\Webhook\Classifier\Agent\ClassifierAgentRequest;
use Dmstr\Webhook\Classifier\Agent\ClassifierAgentResult;
use Dmstr\Webhook\Entity\WebhookEndpoint;
use Dmstr\Webhook\Entity\WebhookEvent;
use Dmstr\Webhook\Entity\WebhookRoute;
use Dmstr\Webhook\Intake\EventStore;
use Dmstr\Webhook\Model\IgnoreReason;
use Dmstr\Webhook\Process\Start\StartProcess;
use Dmstr\Webhook\Routing\EventRouter;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Uid\Uuid;

/**
 * Classifies one `classifying` event: claim, ask the endpoint's classifier
 * agent once, route or ignore. Run by {@see ClassifyEventHandler} for each
 * {@see ClassifyEvent} message, in the worker that consumes the transport
 * {@see \Dmstr\Webhook\WebhookBundle::TRANSPORT}, never in the request.
 *
 *  1. Read the event ({@see EventStore::classificationCandidate()}). An
 *     event that does not exist or is not `classifying` ends here: nothing
 *     to do, which makes late and duplicate messages harmless.
 *  2. Claim it ({@see EventStore::claimClassification()}) with the lease
 *     `dmstr_webhook.classifier.claim_lease`: whoever does not get the claim
 *     ends here, so a duplicate message or a re-dispatch of the catch-up
 *     while an attempt runs makes no second model call.
 *  3. The endpoint is gone, inactive, no longer in the mode `process` or
 *     names no classifier agent any more → `ignored`
 *     (`classifier_unavailable`), no model call.
 *  4. The selectable routes are the active routes of this endpoint
 *     ({@see EventRouter::activeRoutes()}), by name (unique per endpoint).
 *     Without any → `ignored` (`classifier_no_route`), no model call.
 *  5. One call of {@see ClassifierAgentInterface::classify()} with the user
 *     message of {@see ClassifierMessageBuilder} (metadata, reference
 *     kinds, attributes, route names and, where the endpoint's adapter
 *     implements {@see TriggeringNoteTextInterface} and the stored payload
 *     yields one, the fenced note text).
 *  6. One conditional write, guarded by the claim:
 *     - `chosen` with the exact name of one of the selectable routes →
 *       `routed` with that route and the origin `classifier`
 *       ({@see EventStore::routeClassified()}), then one {@see StartProcess}
 *       message as the intake dispatches it for a rule-routed event; a
 *       failed dispatch is logged with the exception class and left to the
 *       catch-up of the process start;
 *     - `chosen` with any other name (unknown, of another endpoint,
 *       inactive, empty) → `ignored` (`classifier_unknown_route`);
 *     - `no_route` → `classifier_no_route`; `invalid_answer` →
 *       `classifier_invalid_answer`; `unavailable` →
 *       `classifier_unavailable` at once (no retry);
 *     - `failed`, or a throwable of the port (which must not throw) →
 *       {@see ClassificationFailedException} (`agent_failed`).
 *
 * Any failure after the claim releases it
 * ({@see EventStore::releaseClassification()}), so a retry claims the
 * event at once, and throws one {@see ClassificationFailedException} with
 * a category only, never the original exception or its text; Messenger
 * retries it with the transport's retry strategy, and
 * {@see ClassificationFailureListener} ends the event after the last
 * attempt. An attempt that dies without reaching the release leaves its
 * claim, which expires after the lease.
 *
 * The note text is read here from the stored payload and goes only into
 * the user message of the request to the port: no log line, no attribute,
 * no process variable, no message on the transport, no exception.
 *
 * Log lines on the channel `webhook` (event id, endpoint slug, outcome
 * category, the route's name and id for a routed event, the class of a
 * failure; never the note text, the user message, the model's answer,
 * attribute values or the payload): `info` routed and ignored, `debug`
 * nothing to do and claim lost, `warning` a failed attempt, a final write
 * that found the event changed and a start message that could not be
 * dispatched.
 */
final readonly class EventClassifier
{
    /**
     * Default lease of a classification claim, in seconds: longer than one
     * model call, shorter than the wait for a crashed attempt.
     */
    public const int DEFAULT_CLAIM_LEASE = 300;

    public const string ROUTED_MESSAGE = 'Webhook event classified: routed.';
    public const string IGNORED_MESSAGE = 'Webhook event classified: ignored ({reason}).';
    public const string NOTHING_TO_DO_MESSAGE = 'Webhook classification skipped: nothing to do.';
    public const string CLAIM_LOST_MESSAGE = 'Webhook classification skipped: claimed by another attempt.';
    public const string FAILED_MESSAGE = 'Webhook classification failed: {category}.';
    public const string AGENT_THREW_MESSAGE = 'Webhook classifier agent threw, treated as failed.';
    public const string NOT_RECORDED_MESSAGE = 'Webhook classification not recorded: the event changed.';
    public const string START_NOT_QUEUED_MESSAGE = 'Webhook event classified and routed, its process start not queued.';

    /**
     * @param int $claimLease setting `dmstr_webhook.classifier.claim_lease`: seconds a claim blocks other attempts (at least 1)
     */
    public function __construct(
        private EntityManagerInterface $entityManager,
        private EventStore $events,
        private EventRouter $router,
        private WebhookAdapterRegistry $adapters,
        private ClassifierAgentInterface $agent,
        private ClassifierMessageBuilder $messages,
        private MessageBusInterface $bus,
        private LoggerInterface $webhookLogger,
        private ?ClockInterface $clock = null,
        private int $claimLease = self::DEFAULT_CLAIM_LEASE,
    ) {
        if ($claimLease < 1) {
            throw new \InvalidArgumentException('The lease of a classification claim must be at least one second.');
        }
    }

    /**
     * Claim, ask and decide for one event (see the class comment).
     *
     * @param Uuid|string $eventId the event id, or its string form (an invalid one is nothing to do)
     *
     * @throws ClassificationFailedException with a category only, when a retry may help
     */
    public function classify(Uuid|string $eventId): ClassificationOutcome
    {
        $id = $eventId instanceof Uuid ? $eventId : (Uuid::isValid($eventId) ? Uuid::fromString($eventId) : null);
        if (null === $id) {
            $this->webhookLogger->debug(self::NOTHING_TO_DO_MESSAGE, ['event_id' => null]);

            return ClassificationOutcome::NothingToDo;
        }
        $context = ['event_id' => $id->toRfc4122()];

        $event = $this->events->classificationCandidate($id);
        if (null === $event || WebhookEvent::STATUS_CLASSIFYING !== $event['status']) {
            $this->webhookLogger->debug(self::NOTHING_TO_DO_MESSAGE, $context + ['status' => $event['status'] ?? null]);

            return ClassificationOutcome::NothingToDo;
        }

        $claimedAt = $this->clock?->now() ?? new \DateTimeImmutable();
        if (!$this->events->claimClassification($id, $claimedAt, $this->claimLease)) {
            $this->webhookLogger->debug(self::CLAIM_LOST_MESSAGE, $context);

            return ClassificationOutcome::ClaimLost;
        }

        try {
            return $this->classifyClaimed($id, $event, $claimedAt, $context);
        } catch (\Throwable $e) {
            $failure = $e instanceof ClassificationFailedException ? $e : new ClassificationFailedException(ClassificationFailedException::CLASSIFICATION_FAILED);
            try {
                $this->events->releaseClassification($id, $claimedAt);
            } catch (\Throwable) {
                // The claim expires after the lease.
            }
            $this->webhookLogger->warning(self::FAILED_MESSAGE, $context + [
                'category' => $failure->category,
                'exception_class' => get_debug_type($e),
            ]);

            throw $failure;
        }
    }

    /**
     * Steps 3 to 6 of the class comment, for a claimed event.
     *
     * @param array<string, mixed>  $event   the columns of {@see EventStore::classificationCandidate()}
     * @param array<string, string> $context the log context; gets the slug of the endpoint, also for the failure line of the caller
     */
    private function classifyClaimed(Uuid $id, array $event, \DateTimeImmutable $claimedAt, array &$context): ClassificationOutcome
    {
        $endpoint = $event['endpoint_id'] instanceof Uuid ? $this->entityManager->find(WebhookEndpoint::class, $event['endpoint_id']) : null;
        if (!$endpoint instanceof WebhookEndpoint) {
            return $this->ignore($id, IgnoreReason::ClassifierUnavailable, $claimedAt, $context);
        }
        $context['slug'] = $endpoint->getSlug();
        $agent = trim((string) $endpoint->getClassifierAgent());
        if (!$endpoint->isActive() || !$endpoint->isProcessMode() || '' === $agent) {
            return $this->ignore($id, IgnoreReason::ClassifierUnavailable, $claimedAt, $context);
        }

        /** @var array<string, WebhookRoute> $routes the selectable routes by name */
        $routes = [];
        foreach ($this->router->activeRoutes($endpoint) as $route) {
            $routes[$route->getName()] ??= $route;
        }
        if ([] === $routes) {
            return $this->ignore($id, IgnoreReason::ClassifierNoRoute, $claimedAt, $context);
        }
        $names = array_map('strval', array_keys($routes));

        $request = new ClassifierAgentRequest($agent, $this->messages->build(
            $endpoint->getSourceType(),
            (string) $event['type'],
            self::referenceKinds($event),
            self::attributes($event['attributes'] ?? null),
            $names,
            $this->noteText($endpoint, $event['payload'] ?? null),
        ), $names);

        try {
            $result = $this->agent->classify($request);
        } catch (\Throwable $e) {
            $this->webhookLogger->warning(self::AGENT_THREW_MESSAGE, $context + ['exception_class' => get_debug_type($e)]);
            $result = ClassifierAgentResult::failed();
        }

        return match ($result->outcome) {
            ClassifierAgentOutcome::Chosen => null !== $result->routeName && isset($routes[$result->routeName])
                ? $this->route($id, $routes[$result->routeName], $claimedAt, $context)
                : $this->ignore($id, IgnoreReason::ClassifierUnknownRoute, $claimedAt, $context),
            ClassifierAgentOutcome::NoRoute => $this->ignore($id, IgnoreReason::ClassifierNoRoute, $claimedAt, $context),
            ClassifierAgentOutcome::InvalidAnswer => $this->ignore($id, IgnoreReason::ClassifierInvalidAnswer, $claimedAt, $context),
            ClassifierAgentOutcome::Unavailable => $this->ignore($id, IgnoreReason::ClassifierUnavailable, $claimedAt, $context),
            ClassifierAgentOutcome::Failed => throw new ClassificationFailedException(ClassificationFailedException::AGENT_FAILED),
        };
    }

    /**
     * `classifying` → `routed` with the route (origin `classifier`), then
     * the start message as the intake sends it.
     *
     * @param array<string, string> $context
     */
    private function route(Uuid $id, WebhookRoute $route, \DateTimeImmutable $claimedAt, array $context): ClassificationOutcome
    {
        $context += ['outcome' => ClassificationOutcome::Routed->value, 'route' => $route->getId()->toRfc4122(), 'route_name' => $route->getName()];
        if (!$this->events->routeClassified($id, $route->getId()->toRfc4122(), $claimedAt)) {
            $this->webhookLogger->warning(self::NOT_RECORDED_MESSAGE, $context);

            return ClassificationOutcome::NotRecorded;
        }
        $this->webhookLogger->info(self::ROUTED_MESSAGE, $context);

        try {
            $this->bus->dispatch(new StartProcess($id->toRfc4122()));
        } catch (\Throwable $e) {
            $this->webhookLogger->warning(self::START_NOT_QUEUED_MESSAGE, $context + ['exception_class' => get_debug_type($e)]);
        }

        return ClassificationOutcome::Routed;
    }

    /**
     * `classifying` → `ignored` with the reason.
     *
     * @param array<string, string> $context
     */
    private function ignore(Uuid $id, IgnoreReason $reason, \DateTimeImmutable $claimedAt, array $context): ClassificationOutcome
    {
        $context += ['outcome' => ClassificationOutcome::Ignored->value, 'reason' => $reason->value];
        if (!$this->events->ignoreClassified($id, $reason, $claimedAt)) {
            $this->webhookLogger->warning(self::NOT_RECORDED_MESSAGE, $context);

            return ClassificationOutcome::NotRecorded;
        }
        $this->webhookLogger->info(self::IGNORED_MESSAGE, $context);

        return ClassificationOutcome::Ignored;
    }

    /** The text of the triggering note from the stored payload, where the adapter can read one. */
    private function noteText(WebhookEndpoint $endpoint, mixed $payload): ?string
    {
        $adapter = $this->adapters->get($endpoint->getSourceType());
        if (!$adapter instanceof TriggeringNoteTextInterface || !\is_string($payload)) {
            return null;
        }

        return $adapter->triggeringNoteText($payload);
    }

    /**
     * The kinds of the event's references by role, only the roles it has.
     *
     * @param array<string, mixed> $event
     *
     * @return array<string, string>
     */
    private static function referenceKinds(array $event): array
    {
        $kinds = [];
        foreach (['project', 'target', 'note', 'discussion'] as $role) {
            $kind = $event[$role.'_kind'] ?? null;
            if (\is_string($kind) && '' !== $kind) {
                $kinds[$role] = $kind;
            }
        }

        return $kinds;
    }

    /**
     * The stored attributes with scalar values only.
     *
     * @return array<string, string|int|bool>|null
     */
    private static function attributes(mixed $attributes): ?array
    {
        if (!\is_array($attributes)) {
            return null;
        }
        $scalar = [];
        foreach ($attributes as $name => $value) {
            if (\is_string($value) || \is_int($value) || \is_bool($value)) {
                $scalar[(string) $name] = $value;
            }
        }

        return $scalar;
    }
}
