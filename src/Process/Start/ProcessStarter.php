<?php

// file generated with AI assistance: Claude Code - 2026-12-05 23:45:29 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\Process\Start;

use Dmstr\Webhook\Entity\WebhookEndpoint;
use Dmstr\Webhook\Entity\WebhookEvent;
use Dmstr\Webhook\Entity\WebhookRoute;
use Dmstr\Webhook\Intake\EventStore;
use Dmstr\Webhook\Process\ProcessEngineException;
use Dmstr\Webhook\Process\ProcessEngineInterface;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Uid\Uuid;

/**
 * Starts the process of one routed event: claim, second check against the
 * engine, start, record. Run by {@see StartProcessHandler} for each
 * {@see StartProcess} message, and usable without the transport by anything
 * that knows an event id ({@see self::start()}).
 *
 *  1. Read the event ({@see EventStore::startCandidate()}, never the
 *     payload). An event that does not exist, is not `routed` or has a
 *     process instance ends here: nothing to do, which makes late and
 *     duplicate messages harmless.
 *  2. Claim it ({@see EventStore::claimStart()}) with a lease of
 *     {@see self::LEASE_SECONDS}: one conditional update; whoever does not
 *     get the claim ends here, another attempt holds it. The status stays
 *     `routed`.
 *  3. Load the endpoint and the matched route (its process definition key,
 *     agent and static variables). The route was deleted →
 *     `route_missing`; the endpoint left the mode `process` →
 *     `endpoint_not_process`.
 *  4. Second check: the instances of the route's definition key with the
 *     event's dedupe key as business key, running and finished
 *     ({@see ProcessEngineInterface::findInstances()}); one whose variable
 *     {@see ProcessStartVariables::ENDPOINT_ID} is this endpoint is the
 *     instance of an earlier attempt that died after the engine started it:
 *     it is recorded, nothing is started. Instances of other endpoints with
 *     the same business key (the same note at another endpoint) do not
 *     count.
 *  5. Otherwise start the definition on the endpoint's Flowable connection
 *     with the business key and {@see ProcessStartVariables::of()}.
 *  6. Record the instance ({@see EventStore::recordStart()}): `routed` →
 *     `started` with the instance id.
 *
 * A failure in steps 3 to 6 releases the claim ({@see EventStore::releaseStart()}),
 * so a retry claims the event at once, and throws one
 * {@see ProcessStartFailedException} with the category only: the category of
 * a {@see ProcessEngineException}, the start's own one, or `start_failed`
 * for anything else; never the original exception or its text.
 * Unrecoverable categories ({@see ProcessStartFailure::UNRECOVERABLE}) are
 * not retried by Messenger; setting the event to `failed` is the job of
 * {@see ProcessStartFailureListener} (worker) or of the caller
 * ({@see EventStore::failStart()}). An attempt that dies without reaching
 * the release (the process is killed) leaves its claim, which expires after
 * the lease: then the event is claimed again and started exactly once.
 *
 * Log lines on the channel `webhook` (event id, endpoint slug, instance id,
 * category, class of a failure; never the payload, a note text, a secret or
 * the text of the engine): `info` started and found, `debug` nothing to do
 * and claim lost, `warning` a failed attempt and an instance that could not
 * be recorded.
 */
final readonly class ProcessStarter
{
    /**
     * How long the claim of one start attempt blocks other attempts, in
     * seconds: longer than a start takes (one lookup and one start request
     * against the engine, each within the HTTP client's timeout), shorter
     * than the wait of an operator for a crashed attempt.
     */
    public const int LEASE_SECONDS = 600;

    public const string STARTED_MESSAGE = 'Webhook process started.';
    public const string FOUND_MESSAGE = 'Webhook process found and recorded.';
    public const string NOTHING_TO_DO_MESSAGE = 'Webhook process start skipped: nothing to do.';
    public const string CLAIM_LOST_MESSAGE = 'Webhook process start skipped: claimed by another attempt.';
    public const string FAILED_MESSAGE = 'Webhook process start failed: {category}.';
    public const string NOT_RECORDED_MESSAGE = 'Webhook process instance not recorded: the event changed.';

    public function __construct(
        private EntityManagerInterface $entityManager,
        private EventStore $events,
        private ProcessEngineInterface $engine,
        private LoggerInterface $webhookLogger,
        private ?ClockInterface $clock = null,
        private int $leaseSeconds = self::LEASE_SECONDS,
    ) {
    }

    /**
     * Claim, check, start and record the process of one event (see the class
     * comment).
     *
     * @param Uuid|string $eventId the event id, or its string form (an invalid one is nothing to do)
     *
     * @throws ProcessStartFailedException with the category only; an {@see UnrecoverableProcessStartException} when a retry cannot help
     */
    public function start(Uuid|string $eventId): ProcessStartOutcome
    {
        $id = $eventId instanceof Uuid ? $eventId : (Uuid::isValid($eventId) ? Uuid::fromString($eventId) : null);
        if (null === $id) {
            $this->webhookLogger->debug(self::NOTHING_TO_DO_MESSAGE, ['event_id' => null]);

            return ProcessStartOutcome::NothingToDo;
        }
        $context = ['event_id' => $id->toRfc4122()];

        $event = $this->events->startCandidate($id);
        if (null === $event || WebhookEvent::STATUS_ROUTED !== $event['status'] || null !== $event['process_instance_id']) {
            $this->webhookLogger->debug(self::NOTHING_TO_DO_MESSAGE, $context + ['status' => $event['status'] ?? null]);

            return ProcessStartOutcome::NothingToDo;
        }

        $claimedAt = $this->clock?->now() ?? new \DateTimeImmutable();
        if (!$this->events->claimStart($id, $claimedAt, $this->leaseSeconds)) {
            $this->webhookLogger->debug(self::CLAIM_LOST_MESSAGE, $context);

            return ProcessStartOutcome::ClaimLost;
        }

        try {
            return $this->startClaimed($id, $event, $context);
        } catch (\Throwable $e) {
            $failure = match (true) {
                $e instanceof ProcessStartFailedException => $e,
                $e instanceof ProcessEngineException => ProcessStartFailedException::of($e->reason->value),
                default => ProcessStartFailedException::of(ProcessStartFailure::START_FAILED),
            };
            try {
                $this->events->releaseStart($id, $claimedAt);
            } catch (\Throwable) {
                // The claim expires after the lease.
            }
            $this->webhookLogger->warning(self::FAILED_MESSAGE, $context + [
                'category' => $failure->category,
                'retryable' => $failure->isRetryable(),
                'exception_class' => get_debug_type($e),
            ]);

            throw $failure;
        }
    }

    /**
     * Steps 3 to 6 of the class comment, for a claimed event.
     *
     * @param array<string, mixed>               $event   the columns of {@see EventStore::startCandidate()}
     * @param array{event_id: string, slug?: string} $context the log context
     */
    private function startClaimed(Uuid $id, array $event, array $context): ProcessStartOutcome
    {
        $endpoint = $event['endpoint_id'] instanceof Uuid ? $this->entityManager->find(WebhookEndpoint::class, $event['endpoint_id']) : null;
        if (!$endpoint instanceof WebhookEndpoint) {
            // Deleted with its events since the read.
            $this->webhookLogger->debug(self::NOTHING_TO_DO_MESSAGE, $context);

            return ProcessStartOutcome::NothingToDo;
        }
        $context['slug'] = $endpoint->getSlug();
        if (!$endpoint->isProcessMode()) {
            throw ProcessStartFailedException::of(ProcessStartFailure::ENDPOINT_NOT_PROCESS);
        }
        $route = $this->route($event['route'] ?? null, $endpoint);

        $connection = $endpoint->getFlowableConnection();
        $key = $route->getProcessDefinitionKey();
        $businessKey = (string) $event['dedupe_key'];
        $endpointId = $endpoint->getId()->toRfc4122();

        $instanceId = null;
        foreach ($this->engine->findInstances($connection, $key, $businessKey) as $instance) {
            if ($endpointId === $instance->variable(ProcessStartVariables::ENDPOINT_ID)) {
                $instanceId = $instance->id;
                break;
            }
        }
        $found = null !== $instanceId;
        $instanceId ??= $this->engine->start(
            $connection,
            $key,
            $businessKey,
            ProcessStartVariables::of($id->toRfc4122(), $endpointId, $event, $route->getAgent(), $route->getVariables()),
        );

        $context['instance_id'] = $instanceId;
        if (!$this->events->recordStart($id, $instanceId)) {
            $this->webhookLogger->warning(self::NOT_RECORDED_MESSAGE, $context);

            return ProcessStartOutcome::NotRecorded;
        }

        $this->webhookLogger->info($found ? self::FOUND_MESSAGE : self::STARTED_MESSAGE, $context);

        return $found ? ProcessStartOutcome::FoundExisting : ProcessStartOutcome::Started;
    }

    /**
     * The route the intake matched, of this endpoint.
     *
     * @throws ProcessStartFailedException route_missing
     */
    private function route(mixed $routeId, WebhookEndpoint $endpoint): WebhookRoute
    {
        $route = \is_string($routeId) && Uuid::isValid($routeId) ? $this->entityManager->find(WebhookRoute::class, Uuid::fromString($routeId)) : null;
        if (!$route instanceof WebhookRoute || !$route->getEndpoint()?->getId()->equals($endpoint->getId())) {
            throw ProcessStartFailedException::of(ProcessStartFailure::ROUTE_MISSING);
        }

        return $route;
    }
}
