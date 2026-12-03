<?php

// file generated with AI assistance: Claude Code - 2026-12-03 20:20:45 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\Tests\Kernel;

use Dmstr\Webhook\Adapter\AbstractWebhookParser;
use Dmstr\Webhook\Adapter\AsWebhookAdapter;
use Dmstr\Webhook\Adapter\VerificationStrategy;
use Dmstr\Webhook\Adapter\WebhookRemoteEvent;
use Dmstr\Webhook\Intake\WebhookIntake;
use Dmstr\Webhook\Model\AttributeKind;
use Dmstr\Webhook\Model\EventContext;
use Dmstr\Webhook\Model\FilterAttributes;
use Dmstr\Webhook\Model\Reference;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\RemoteEvent\RemoteEvent;
use Symfony\Component\Webhook\Exception\RejectWebhookException;

/**
 * Test-only sample adapter of a second source, shaped like Basecamp 4: the
 * secret is a path segment, the event names a project and a target, but the
 * source knows no mention, no confidentiality and no discussion, and this
 * adapter reports no actor. Its context leaves all four facts unknown.
 *
 * It proves that the adapter contract carries such a source without any
 * change to intake and routing: in the mode `process` its events end
 * `ignored` with `actor_not_allowed` (no actor is never on the allowlist),
 * in the mode `handler` they are handed over. Enabled in
 * {@see TestKernel::ADAPTERS}.
 *
 * Body: `{"id": 1, "kind": "todo_created", "recording": {"id": 9, "type":
 * "Todo"}, "bucket": {"id": 5}}`; type `sample.<kind>`, dedupe key
 * `sample-<id>` (SHA-256 of the body without an id), attribute
 * `recording_type`.
 */
#[AsWebhookAdapter(self::SOURCE)]
final class ActorlessTestAdapter extends AbstractWebhookParser
{
    public const string SOURCE = 'test_actorless';

    public function verificationStrategy(): VerificationStrategy
    {
        return VerificationStrategy::PathSecret;
    }

    public function filterAttributes(): FilterAttributes
    {
        return new FilterAttributes(['recording_type' => AttributeKind::String]);
    }

    protected function doParse(Request $request, #[\SensitiveParameter] string $secret): RemoteEvent
    {
        $presented = $request->attributes->get(WebhookIntake::PATH_SECRET_ATTRIBUTE);
        if (!\is_string($presented) || '' === $secret || !hash_equals($secret, $presented)) {
            throw new RejectWebhookException(401, 'Invalid path secret.');
        }

        $payload = self::jsonPayload($request);
        $kind = \is_string($payload['kind'] ?? null) && 1 === preg_match('/^[a-z_]{1,50}\z/', $payload['kind']) ? $payload['kind'] : 'event';
        $id = \is_int($payload['id'] ?? null) ? 'sample-'.$payload['id'] : self::bodyHash($request);
        $recording = \is_array($payload['recording'] ?? null) ? $payload['recording'] : [];
        $bucket = \is_array($payload['bucket'] ?? null) ? $payload['bucket'] : [];

        $context = new EventContext(
            project: \is_int($bucket['id'] ?? null) ? new Reference(Reference::PROJECT, (string) $bucket['id']) : null,
            target: \is_int($recording['id'] ?? null) ? new Reference('recording', (string) $recording['id']) : null,
            attributes: \is_string($recording['type'] ?? null) ? ['recording_type' => $recording['type']] : [],
        );

        return new WebhookRemoteEvent('sample.'.$kind, $id, $payload, null, $context);
    }
}
