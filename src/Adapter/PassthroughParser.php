<?php

// file generated with AI assistance: Claude Code - 2026-11-27 22:08:51 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\Adapter;

use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\RemoteEvent\RemoteEvent;
use Symfony\Component\Webhook\Exception\RejectWebhookException;

/**
 * Source `passthrough` (enabled by default): any sender that can set a
 * header. The header `X-Webhook-Token` carries the endpoint secret; the
 * dedupe key is the SHA-256 hex of the raw body, so a resent identical body
 * is a duplicate. Type `webhook.passthrough`, no event time.
 */
#[AsWebhookAdapter(self::SOURCE)]
final class PassthroughParser extends AbstractWebhookParser
{
    public const string SOURCE = 'passthrough';
    public const string TOKEN_HEADER = 'X-Webhook-Token';
    public const string TYPE = 'webhook.passthrough';

    public function verificationStrategy(): VerificationStrategy
    {
        return VerificationStrategy::HeaderToken;
    }

    protected function doParse(Request $request, #[\SensitiveParameter] string $secret): RemoteEvent
    {
        $token = $request->headers->get(self::TOKEN_HEADER);
        if (null === $token || '' === $secret || !hash_equals($secret, $token)) {
            throw new RejectWebhookException(401, 'Invalid token.');
        }

        return new WebhookRemoteEvent(self::TYPE, self::bodyHash($request), self::jsonPayload($request));
    }
}
