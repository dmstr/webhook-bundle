<?php

// file generated with AI assistance: Claude Code - 2026-11-27 22:08:51 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\Adapter;

use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestMatcher\MethodRequestMatcher;
use Symfony\Component\HttpFoundation\RequestMatcherInterface;
use Symfony\Component\Webhook\Client\AbstractRequestParser;

/**
 * Base of the bundle's adapters: POST only, helpers for the dedupe key and
 * the payload of the remote event.
 */
abstract class AbstractWebhookParser extends AbstractRequestParser implements WebhookAdapterInterface
{
    protected function getRequestMatcher(): RequestMatcherInterface
    {
        return new MethodRequestMatcher('POST');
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
