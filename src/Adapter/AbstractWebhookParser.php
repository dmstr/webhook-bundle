<?php

// file generated with AI assistance: Claude Code - 2026-11-27 22:08:51 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\Adapter;

use Dmstr\Webhook\Intake\WebhookIntake;
use Dmstr\Webhook\Model\FilterAttributes;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestMatcher\MethodRequestMatcher;
use Symfony\Component\HttpFoundation\RequestMatcherInterface;
use Symfony\Component\Webhook\Client\AbstractRequestParser;
use Symfony\Component\Webhook\Exception\RejectWebhookException;

/**
 * Base of the bundle's adapters: POST only, no filter attributes, helpers
 * for the dedupe key, the payload of the remote event, the endpoint handle
 * and the path secret check.
 */
abstract class AbstractWebhookParser extends AbstractRequestParser implements WebhookAdapterInterface
{
    /** None by default; an adapter with route rule attributes overrides this. */
    public function filterAttributes(): FilterAttributes
    {
        return FilterAttributes::none();
    }

    protected function getRequestMatcher(): RequestMatcherInterface
    {
        return new MethodRequestMatcher('POST');
    }

    /** The endpoint's own handle as the intake passes it to the adapter; null without one. */
    protected static function endpointHandle(Request $request): ?string
    {
        $handle = $request->attributes->get(WebhookIntake::ENDPOINT_HANDLE_ATTRIBUTE);

        return \is_string($handle) && '' !== $handle ? $handle : null;
    }

    /**
     * The check of {@see VerificationStrategy::PathSecret}: the secret path
     * segment, as the intake passes it to the adapter, must equal the
     * endpoint secret (compared in constant time); an empty endpoint secret
     * never matches.
     *
     * @throws RejectWebhookException 401 otherwise
     */
    protected static function verifyPathSecret(Request $request, #[\SensitiveParameter] string $secret): void
    {
        $presented = $request->attributes->get(WebhookIntake::PATH_SECRET_ATTRIBUTE);
        if (!\is_string($presented) || '' === $secret || !hash_equals($secret, $presented)) {
            throw new RejectWebhookException(401, 'Invalid path secret.');
        }
    }

    /** SHA-256 hex of the raw body: the dedupe key of sources without a message id. */
    protected static function bodyHash(Request $request): string
    {
        return hash('sha256', $request->getContent());
    }

    /**
     * The body decoded as a JSON object or array; an empty array for any
     * other body (the raw body is stored as the event payload either way).
     *
     * @return array<mixed>
     */
    protected static function jsonPayload(Request $request): array
    {
        try {
            $decoded = json_decode($request->getContent(), true, 512, \JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return [];
        }

        return \is_array($decoded) ? $decoded : [];
    }
}

// - revised 2026-12-03 (default filter attributes, endpoint handle helper)
// - revised 2026-12-03 (path secret check shared by the path secret adapters)
