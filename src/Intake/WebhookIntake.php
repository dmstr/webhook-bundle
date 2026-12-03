<?php

// file generated with AI assistance: Claude Code - 2026-11-27 22:08:51 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\Intake;

use Dmstr\Webhook\Adapter\VerificationStrategy;
use Dmstr\Webhook\Adapter\WebhookAdapterInterface;
use Dmstr\Webhook\Adapter\WebhookAdapterRegistry;
use Dmstr\Webhook\Entity\WebhookEndpoint;
use Dmstr\Webhook\Secret\WebhookEndpointSecrets;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\RemoteEvent\RemoteEvent;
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
 *  6. store one event row per remote event (DBAL insert; a duplicate of
 *     (endpoint, dedupe key) is accepted without a second row)
 *  7. accepted (202); the caller hands the new events to
 *     {@see DeliveryHandOff} after the response.
 *
 * The request path does the lookup, the verification and one insert per
 * event, nothing else.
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

    private const int MAX_LOGGED_LENGTH = 255;

    public function __construct(
        private EntityManagerInterface $entityManager,
        private WebhookAdapterRegistry $adapters,
        private WebhookEndpointSecrets $secrets,
        private IpAllowlistMatcher $ipAllowlist,
        private EndpointRateLimiter $rateLimiter,
        private EventStore $events,
        private LoggerInterface $webhookLogger,
        #[Autowire(param: 'dmstr_webhook.body_cap')]
        private int $defaultBodyCap,
        #[Autowire(param: 'dmstr_webhook.rate_limit')]
        private int $defaultRateLimit,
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

        // 6. Store; a duplicate is accepted without a new row.
        $source = '/webhook/'.$endpoint->getSlug();
        $stored = [];
        foreach ($events as $event) {
            $eventId = $this->events->insert($endpoint, $event, $source, $request->getContent());
            if (null !== $eventId) {
                $stored[] = new AcceptedDelivery($eventId, $endpoint, $event, $source);
            }
        }

        // 7. Accepted.
        return IntakeOutcome::accepted($stored);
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
