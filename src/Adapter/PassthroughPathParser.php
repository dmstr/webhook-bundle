<?php

// file generated with AI assistance: Claude Code - 2026-11-27 22:08:51 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\Adapter;

use Dmstr\Webhook\Intake\WebhookIntake;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\RemoteEvent\RemoteEvent;
use Symfony\Component\Webhook\Exception\RejectWebhookException;

/**
 * Source `passthrough_path` (disabled by default): senders that cannot set
 * a header post to `/webhook/{slug}/{secret}`. The secret path segment must
 * equal the endpoint secret; the dedupe key is the SHA-256 hex of the raw
 * body. Type `webhook.passthrough_path`, no event time.
 *
 * The URL then contains the secret: the application log (redaction
 * processor) and the Caddy access log (log filter) mask it.
 */
#[AsWebhookAdapter(self::SOURCE)]
final class PassthroughPathParser extends AbstractWebhookParser
{
    public const string SOURCE = 'passthrough_path';
    public const string TYPE = 'webhook.passthrough_path';

    public function verificationStrategy(): VerificationStrategy
    {
        return VerificationStrategy::PathSecret;
    }

    protected function doParse(Request $request, #[\SensitiveParameter] string $secret): RemoteEvent
    {
        $presented = $request->attributes->get(WebhookIntake::PATH_SECRET_ATTRIBUTE);
        if (!\is_string($presented) || '' === $secret || !hash_equals($secret, $presented)) {
            throw new RejectWebhookException(401, 'Invalid path secret.');
        }

        return new WebhookRemoteEvent(self::TYPE, self::bodyHash($request), self::jsonPayload($request));
    }
}
