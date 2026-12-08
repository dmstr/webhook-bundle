<?php

// file generated with AI assistance: Claude Code - 2026-11-27 22:08:51 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\Intake;

use Dmstr\Webhook\Adapter\VerificationStrategy;
use Dmstr\Webhook\Adapter\WebhookRemoteEvent;
use Dmstr\Webhook\Adapter\WebhookAdapterInterface;
use Dmstr\Webhook\Adapter\WebhookAdapterRegistry;
use Dmstr\Webhook\Classifier\ClassifyEvent;
use Dmstr\Webhook\Entity\WebhookEndpoint;
use Dmstr\Webhook\Entity\WebhookEvent;
use Dmstr\Webhook\Model\EventDisposition;
use Dmstr\Webhook\Model\IgnoreReason;
use Dmstr\Webhook\Process\Start\StartProcess;
use Dmstr\Webhook\Routing\EventRouter;
use Dmstr\Webhook\Secret\WebhookEndpointSecrets;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\RemoteEvent\RemoteEvent;
use Symfony\Component\Uid\Uuid;
use Symfony\Component\Webhook\Exception\RejectWebhookException;

/**
 * The intake of one webhook delivery, shared by the HTTP controller
 * (`POST /webhook/{slug}/{secret?}`) and the console twin
 * (`webhook:deliver`).
 *
 * Fixed order of checks; a rejection stores nothing and writes exactly one
 * line on the log channel `webhook` (context `slug`, `ip`, `reason`,
 * `delivery_id`; never the secret, never the payload):
 *
 *  1. unknown or inactive slug, or the source adapter is disabled → 404
 *  2. client address (`Request::getClientIp()`) outside a non-empty IP
 *     allowlist → 403
 *  3. body above the endpoint's effective body cap → 413
 *  4. endpoint's deliveries per minute used up → 429 (only requests that
 *     passed 1 to 3 count; see {@see EndpointRateLimiter} for the trade-off)
 *  5. verification by the adapter's strategy fails → 401
 *  6. per remote event (see below), then accepted (202) for every verified
 *     delivery, whatever happened to its events; the caller hands the
 *     deliveries of {@see IntakeOutcome::$accepted} to
 *     {@see DeliveryHandOff} after the response.
 *
 * Per event, with the source-neutral context of the adapter
 * ({@see WebhookRemoteEvent::contextOf()}):
 *
 *  a. {@see EventFilter::decide()}. A rejected event is inserted directly
 *     as `ignored` with the reason (one write); a duplicate writes nothing.
 *     Every insert carries the references of the context (project, target,
 *     note, discussion; identifiers only).
 *  b. Mode `handler`: inserted as `received` (one write) and, when new,
 *     queued for the delivery handlers with its payload unchanged; the
 *     handlers set the terminal status ({@see EventStatusTransition}).
 *  c. Mode `process` (or no valid mode): inserted as `received`; only a new
 *     event goes on. {@see ActorRateLimiter::consume()}: over the budget it
 *     becomes `ignored` (`actor_rate_limited`); else
 *     {@see EventRouter::route()}: `routed` with the route id, or `ignored`
 *     (`no_route`, the budget is used), unless the classifier takes over
 *     (d). One conditional update after the insert
 *     ({@see EventStore::transition()}, {@see EventStore::markClassifying()}),
 *     so at most two writes. The insert stores the adapter's filter
 *     attributes of the event ({@see \Dmstr\Webhook\Model\EventContext::$attributes},
 *     the values the route rules filter on; never text of a source object;
 *     null without any); mode `handler` stores none.
 *     An event that became `routed` is queued for its process start: one
 *     {@see StartProcess} message (the event id only) on the message bus,
 *     routed to the transport {@see \Dmstr\Webhook\WebhookBundle::TRANSPORT},
 *     which is never synchronous; the process engine is never called here.
 *     Nothing of this mode reaches a delivery handler.
 *  d. Classifier fallback of the mode `process`: when no route rule matched,
 *     the endpoint names a classifier agent
 *     ({@see WebhookEndpoint::getClassifierAgent()}) and a classifier is
 *     available in the container ($classifierAvailable), the event is not
 *     ignored with `no_route`. {@see ClassifierRateLimiter::consume()} first:
 *     over the endpoint's hourly budget it becomes `ignored`
 *     (`classifier_rate_limited`); else it becomes `classifying` and one
 *     {@see ClassifyEvent} message (the event id only) goes on the message
 *     bus, like the start message. No model is called here. Without an
 *     agent or without a classifier the event is ignored with `no_route`
 *     as before.
 *
 * Each `ignored`, `routed` or `classifying` decision writes one `info` line
 * on the channel `webhook` (slug, event id, type, status, reason, route,
 * delivery id; never the payload, never attribute values). The request
 * path does the lookup, the verification, the filter, the limiters and the
 * routing, at most two writes per event and, for a routed or classifying
 * event, the dispatch of one message; no other I/O.
 *
 * A dispatch that fails (e.g. the transport is down) does not fail the
 * delivery: the event stays `routed` without process instance, where the
 * catch-up of routed events picks it up later, and one `warning` line on
 * the channel `webhook` names slug, event id, delivery id and the class of
 * the failure (never its message, which may name the transport's DSN). The
 * same holds for the classify message: the event stays `classifying`, for
 * the catch-up of classifications.
 */
final readonly class WebhookIntake
{
    /** Request attribute carrying the secret path segment to the adapter (null without one). */
    public const string PATH_SECRET_ATTRIBUTE = '_dmstr_webhook_path_secret';

    /**
     * Request attribute carrying the endpoint's own handle in the source
     * (`WebhookEndpoint::actorHandle`) to the adapter, for the fact
     * "mentions the endpoint" (null without one).
     */
    public const string ENDPOINT_HANDLE_ATTRIBUTE = '_dmstr_webhook_endpoint_handle';

    /** Headers that carry the sender's own delivery id, in order of preference. */
    public const array DELIVERY_ID_HEADERS = ['webhook-id', 'X-Gitlab-Event-UUID', 'X-Request-Id'];

    public const string REJECTION_MESSAGE = 'Webhook delivery rejected: {reason}.';

    /** The `info` line of an event the intake ignored or routed. */
    public const string DECISION_MESSAGE = 'Webhook event {status}.';

    /** The `warning` line of a routed event whose start message could not be dispatched. */
    public const string START_NOT_QUEUED_MESSAGE = 'Webhook event routed, its process start not queued.';

    /** The `warning` line of a classifying event whose classify message could not be dispatched. */
    public const string CLASSIFY_NOT_QUEUED_MESSAGE = 'Webhook event classifying, its classification not queued.';

    private const int MAX_LOGGED_LENGTH = 255;

    public function __construct(
        private EntityManagerInterface $entityManager,
        private WebhookAdapterRegistry $adapters,
        private WebhookEndpointSecrets $secrets,
        private IpAllowlistMatcher $ipAllowlist,
        private EndpointRateLimiter $rateLimiter,
        private EventStore $events,
        private EventFilter $filter,
        private ActorRateLimiter $actorRateLimiter,
        private ClassifierRateLimiter $classifierRateLimiter,
        private EventRouter $router,
        private MessageBusInterface $bus,
        private LoggerInterface $webhookLogger,
        #[Autowire(param: 'dmstr_webhook.body_cap')]
        private int $defaultBodyCap,
        #[Autowire(param: 'dmstr_webhook.rate_limit')]
        private int $defaultRateLimit,
        /** Whether a classifier can decide on an event no route rule matched (wired by the bundle). */
        private bool $classifierAvailable = false,
    ) {
    }

    /**
     * @param string      $slug       the `{slug}` path segment
     * @param string|null $pathSecret the `{secret}` path segment, null without one
     */
    public function receive(Request $request, string $slug, #[\SensitiveParameter] ?string $pathSecret = null): IntakeOutcome
    {
        // 1. Endpoint (404).
        $endpoint = $this->findEndpoint($slug);
        $adapter = null !== $endpoint ? $this->adapters->get($endpoint->getSourceType()) : null;
        if (null === $endpoint || null === $adapter) {
            return $this->reject($request, $slug, RejectionReason::UnknownEndpoint);
        }

        // 2. IP allowlist (403), from the trusted proxy chain only.
        if (!$this->ipAllowlist->allows($request->getClientIp(), $endpoint->getIpAllowlist())) {
            return $this->reject($request, $slug, RejectionReason::IpNotAllowed);
        }

        // 3. Body cap (413): the declared length first, then the body read.
        $bodyCap = $endpoint->effectiveBodyCap($this->defaultBodyCap);
        $declared = $request->headers->get('Content-Length');
        if ((null !== $declared && ctype_digit($declared) && (int) $declared > $bodyCap) || \strlen($request->getContent()) > $bodyCap) {
            return $this->reject($request, $slug, RejectionReason::BodyTooLarge);
        }

        // 4. Endpoint rate limit (429), consumed before the verification
        // (decided trade-off, see EndpointRateLimiter).
        $retryAfter = $this->rateLimiter->consume($endpoint, $endpoint->effectiveRateLimit($this->defaultRateLimit));
        if (null !== $retryAfter) {
            return $this->reject($request, $slug, RejectionReason::RateLimited, $retryAfter);
        }

        // 5. Verification (401).
        $events = $this->verify($adapter, $endpoint, $request, $pathSecret);
        if (null === $events) {
            return $this->reject($request, $slug, RejectionReason::VerificationFailed);
        }

        // 6. Filter, store, limit and route each event; accepted.
        $source = '/webhook/'.$endpoint->getSlug();
        $deliveries = [];
        $dispositions = [];
        foreach ($events as $event) {
            $disposition = $this->accept($endpoint, $event, $source, $request);
            if ($disposition->handOff && null !== $disposition->eventId) {
                $deliveries[] = new AcceptedDelivery($disposition->eventId, $endpoint, $event, $source);
            }
            $dispositions[] = $disposition;
        }

        return IntakeOutcome::accepted($deliveries, $dispositions, $endpoint->getMode());
    }

    /** Steps a to d of the class comment for one event. */
    private function accept(WebhookEndpoint $endpoint, RemoteEvent $event, string $source, Request $request): EventDisposition
    {
        $type = $event->getName();
        $dedupeKey = EventStore::dedupeKey($event->getId());
        $context = WebhookRemoteEvent::contextOf($event);
        // The adapter's filter attributes, stored with the event of a
        // `process` endpoint for the classifier; none in mode `handler`, and
        // null for an event without any.
        $attributes = $endpoint->isHandlerMode() || [] === $context->attributes ? null : $context->attributes;

        // a. Filter: an ignored event is written once, with its reason.
        $reason = $this->filter->decide($endpoint, $context);
        if (null !== $reason) {
            $eventId = $this->events->insert($endpoint, $event, $source, $request->getContent(), WebhookEvent::STATUS_IGNORED, $reason->value, $context, $attributes);
            if (null === $eventId) {
                return new EventDisposition($type, $dedupeKey);
            }

            return $this->decided($request, $endpoint, new EventDisposition($type, $dedupeKey, $eventId, WebhookEvent::STATUS_IGNORED, $reason));
        }

        $eventId = $this->events->insert($endpoint, $event, $source, $request->getContent(), context: $context, attributes: $attributes);
        if (null === $eventId) {
            return new EventDisposition($type, $dedupeKey);
        }

        // b. Mode handler: to the delivery handlers, unchanged.
        if ($endpoint->isHandlerMode()) {
            return new EventDisposition($type, $dedupeKey, $eventId, WebhookEvent::STATUS_RECEIVED, handOff: true);
        }

        // c. Mode process: rate limit per actor, then routing; one update.
        // The filter let the event pass, so it has an actor on the allowlist.
        $actorId = $context->actorId();
        $route = null;
        $reason = null === $actorId ? IgnoreReason::ActorNotAllowed : null;
        if (null === $reason && null !== $this->actorRateLimiter->consume($endpoint, $actorId)) {
            $reason = IgnoreReason::ActorRateLimited;
        }
        if (null === $reason) {
            $route = $this->router->route($endpoint, $type, $context);
            $reason = null === $route ? IgnoreReason::NoRoute : null;
        }

        // d. No route rule matched: the classifier, if the endpoint has one.
        if (IgnoreReason::NoRoute === $reason && $this->classifies($endpoint)) {
            return $this->classify($request, $endpoint, $type, $dedupeKey, $eventId);
        }

        if (null !== $reason) {
            $this->events->transition($eventId, WebhookEvent::STATUS_IGNORED, $reason->value);

            return $this->decided($request, $endpoint, new EventDisposition($type, $dedupeKey, $eventId, WebhookEvent::STATUS_IGNORED, $reason));
        }

        $routeId = $route?->getId()->toRfc4122();
        $routed = $this->events->transition($eventId, WebhookEvent::STATUS_ROUTED, null, $routeId);

        $disposition = $this->decided($request, $endpoint, new EventDisposition($type, $dedupeKey, $eventId, WebhookEvent::STATUS_ROUTED, route: $routeId));
        if ($routed) {
            $this->queueStart($request, $endpoint, $eventId);
        }

        return $disposition;
    }

    /** Whether an event no route rule matched goes to the classifier. */
    private function classifies(WebhookEndpoint $endpoint): bool
    {
        $agent = $endpoint->getClassifierAgent();

        return $this->classifierAvailable && null !== $agent && '' !== trim($agent);
    }

    /**
     * Step d for a new `received` event: the classifier budget of the
     * endpoint, then `classifying` and the {@see ClassifyEvent} message, or
     * `ignored` (`classifier_rate_limited`) without message.
     */
    private function classify(Request $request, WebhookEndpoint $endpoint, string $type, string $dedupeKey, Uuid $eventId): EventDisposition
    {
        if (null !== $this->classifierRateLimiter->consume($endpoint)) {
            $reason = IgnoreReason::ClassifierRateLimited;
            $this->events->transition($eventId, WebhookEvent::STATUS_IGNORED, $reason->value);

            return $this->decided($request, $endpoint, new EventDisposition($type, $dedupeKey, $eventId, WebhookEvent::STATUS_IGNORED, $reason));
        }

        $classifying = $this->events->markClassifying($eventId);
        $disposition = $this->decided($request, $endpoint, new EventDisposition($type, $dedupeKey, $eventId, WebhookEvent::STATUS_CLASSIFYING));
        if ($classifying) {
            $this->queueClassification($request, $endpoint, $eventId);
        }

        return $disposition;
    }

    /**
     * Dispatches the {@see ClassifyEvent} message of an event that became
     * `classifying`. A failed dispatch leaves the event `classifying` for the
     * catch-up and writes one `warning` line; the delivery is accepted all
     * the same.
     */
    private function queueClassification(Request $request, WebhookEndpoint $endpoint, Uuid $eventId): void
    {
        try {
            $this->bus->dispatch(new ClassifyEvent($eventId->toRfc4122()));
        } catch (\Throwable $e) {
            $this->webhookLogger->warning(self::CLASSIFY_NOT_QUEUED_MESSAGE, [
                'slug' => $endpoint->getSlug(),
                'event_id' => $eventId->toRfc4122(),
                'delivery_id' => self::deliveryId($request),
                'exception_class' => get_debug_type($e),
            ]);
        }
    }

    /**
     * Dispatches the {@see StartProcess} message of an event that became
     * `routed`. A failed dispatch leaves the event `routed` for the catch-up
     * and writes one `warning` line; the delivery is accepted all the same.
     */
    private function queueStart(Request $request, WebhookEndpoint $endpoint, Uuid $eventId): void
    {
        try {
            $this->bus->dispatch(new StartProcess($eventId->toRfc4122()));
        } catch (\Throwable $e) {
            $this->webhookLogger->warning(self::START_NOT_QUEUED_MESSAGE, [
                'slug' => $endpoint->getSlug(),
                'event_id' => $eventId->toRfc4122(),
                'delivery_id' => self::deliveryId($request),
                'exception_class' => get_debug_type($e),
            ]);
        }
    }

    /** The `info` line of an ignored, routed or classifying event; never the payload. */
    private function decided(Request $request, WebhookEndpoint $endpoint, EventDisposition $disposition): EventDisposition
    {
        $this->webhookLogger->info(self::DECISION_MESSAGE, [
            'slug' => $endpoint->getSlug(),
            'event_id' => $disposition->eventId?->toRfc4122(),
            'type' => self::clip($disposition->type),
            'status' => $disposition->status,
            'reason' => $disposition->reason?->value,
            'route' => $disposition->route,
            'delivery_id' => self::deliveryId($request),
        ]);

        return $disposition;
    }

    private function findEndpoint(string $slug): ?WebhookEndpoint
    {
        if (\strlen($slug) > WebhookEndpoint::MAX_SLUG_LENGTH || 1 !== preg_match(WebhookEndpoint::SLUG_PATTERN, $slug)) {
            return null;
        }

        $endpoint = $this->entityManager->getRepository(WebhookEndpoint::class)->findOneBy(['slug' => $slug]);

        return $endpoint instanceof WebhookEndpoint && $endpoint->isActive() ? $endpoint : null;
    }

    /**
     * @return list<RemoteEvent>|null the events to store; null when verification failed
     */
    private function verify(WebhookAdapterInterface $adapter, WebhookEndpoint $endpoint, Request $request, #[\SensitiveParameter] ?string $pathSecret): ?array
    {
        // The secret path segment belongs to the path strategy only: a
        // segment on another strategy, or none on the path strategy, fails.
        $pathStrategy = VerificationStrategy::PathSecret === $adapter->verificationStrategy();
        if ($pathStrategy !== (null !== $pathSecret && '' !== $pathSecret)) {
            return null;
        }

        $secret = $this->secrets->secret($endpoint);
        if (null === $secret) {
            return null;
        }

        $request->attributes->set(self::PATH_SECRET_ATTRIBUTE, $pathSecret);
        $request->attributes->set(self::ENDPOINT_HANDLE_ATTRIBUTE, $endpoint->getActorHandle());
        try {
            $parsed = $adapter->parse($request, $secret);
        } catch (RejectWebhookException) {
            return null;
        } finally {
            $request->attributes->remove(self::PATH_SECRET_ATTRIBUTE);
            $request->attributes->remove(self::ENDPOINT_HANDLE_ATTRIBUTE);
        }

        if (null === $parsed) {
            return [];
        }
        if ($parsed instanceof RemoteEvent) {
            return [$parsed];
        }

        return array_values(array_filter($parsed, static fn (mixed $event): bool => $event instanceof RemoteEvent));
    }

    private function reject(Request $request, string $slug, RejectionReason $reason, ?int $retryAfter = null): IntakeOutcome
    {
        $this->webhookLogger->warning(self::REJECTION_MESSAGE, [
            'slug' => self::clip($slug),
            'ip' => $request->getClientIp(),
            'reason' => $reason->value,
            'delivery_id' => self::deliveryId($request),
        ]);

        return IntakeOutcome::rejected($reason, $retryAfter);
    }

    /** The sender's own delivery id from the first known header that carries one; null without. */
    public static function deliveryId(Request $request): ?string
    {
        foreach (self::DELIVERY_ID_HEADERS as $header) {
            $value = $request->headers->get($header);
            if (null !== $value && '' !== trim($value)) {
                return self::clip(trim($value));
            }
        }

        return null;
    }

    private static function clip(string $value): string
    {
        return mb_substr($value, 0, self::MAX_LOGGED_LENGTH);
    }
}

// - revised 2026-12-03 (endpoint handle request attribute for adapters)
// - revised 2026-12-03 (endpoint modes: filter, insert with final status, rate limit per actor, routing, hand-off only in mode handler)
// - revised 2026-12-05 (references of the event context passed to the insert)
// - revised 2026-12-05 (process start: one StartProcess message per routed event, a failed dispatch only logged)
// - revised 2026-12-08 (classifier fallback: stored filter attributes, classifier rate limit, classifying with one ClassifyEvent message)
