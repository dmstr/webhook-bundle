<?php

// file generated with AI assistance: Claude Code - 2026-12-03 20:20:45 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\Tests\Kernel;

use Dmstr\Webhook\Adapter\AbstractWebhookParser;
use Dmstr\Webhook\Adapter\AsWebhookAdapter;
use Dmstr\Webhook\Adapter\VerificationStrategy;
use Dmstr\Webhook\Adapter\WebhookRemoteEvent;
use Dmstr\Webhook\Model\Actor;
use Dmstr\Webhook\Model\EventContext;
use Dmstr\Webhook\Model\EventFacts;
use Dmstr\Webhook\Model\Fact;
use Dmstr\Webhook\Model\FilterAttributes;
use Dmstr\Webhook\Model\Reference;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\RemoteEvent\RemoteEvent;
use Symfony\Component\Webhook\Exception\RejectWebhookException;

/**
 * Test-only adapter of the source {@see self::SOURCE} whose event context
 * comes from the JSON body of the delivery, so tests drive every filter and
 * route case of the intake without a real source. Verification: header
 * {@see self::TOKEN_HEADER} equals the endpoint secret. Enabled in
 * {@see TestKernel::ADAPTERS}.
 *
 * Body (every key optional; build it with {@see self::body()}):
 *
 *     {
 *       "type": "note",                        // CloudEvents type, default {@see self::DEFAULT_TYPE}
 *       "dedupe": "key-1",                     // dedupe key, default SHA-256 of the body
 *       "actor": {"id": "42", "name": "Ann"},  // absent or null: no actor
 *       "facts": {"systemGenerated": true, "edit": false,
 *                 "confidential": null, "mentionsEndpoint": true},  // absent or null: unknown
 *       "attributes": {"noteable_type": "Issue", "project_id": 7, "confidential": false},
 *       "project": "7", "target": ["issue", "12"], "note": "99", "discussion": "d1",
 *       "text": "..."                          // anything else stays in the payload only
 *     }
 *
 * The decoded body is the payload of the remote event, unchanged. Declares
 * the filter attributes of {@see FilterAttributesTestAdapter::ATTRIBUTES},
 * so routes on them can be created through the admin API.
 */
#[AsWebhookAdapter(self::SOURCE)]
final class ContextTestAdapter extends AbstractWebhookParser
{
    public const string SOURCE = 'test_context';
    public const string TOKEN_HEADER = 'X-Webhook-Token';
    public const string DEFAULT_TYPE = 'test.context';

    public function verificationStrategy(): VerificationStrategy
    {
        return VerificationStrategy::HeaderToken;
    }

    public function filterAttributes(): FilterAttributes
    {
        return new FilterAttributes(FilterAttributesTestAdapter::ATTRIBUTES);
    }

    /**
     * A body for this adapter.
     *
     * @param array{id: string, name?: string|null}|null $actor
     * @param array<string, bool|null>                   $facts      by property name of {@see EventFacts}
     * @param array<string, string|int|bool>             $attributes
     * @param array<string, mixed>                       $extra      further payload keys
     */
    public static function body(?string $dedupe = null, ?array $actor = null, array $facts = [], array $attributes = [], ?string $type = null, array $extra = []): string
    {
        $body = $extra;
        if (null !== $type) {
            $body['type'] = $type;
        }
        if (null !== $dedupe) {
            $body['dedupe'] = $dedupe;
        }
        $body['actor'] = $actor;
        if ([] !== $facts) {
            $body['facts'] = $facts;
        }
        if ([] !== $attributes) {
            $body['attributes'] = $attributes;
        }

        return json_encode($body, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_SLASHES);
    }

    protected function doParse(Request $request, #[\SensitiveParameter] string $secret): RemoteEvent
    {
        $token = $request->headers->get(self::TOKEN_HEADER);
        if (null === $token || '' === $secret || !hash_equals($secret, $token)) {
            throw new RejectWebhookException(401, 'Invalid token.');
        }

        $payload = self::jsonPayload($request);
        $type = \is_string($payload['type'] ?? null) && '' !== $payload['type'] ? $payload['type'] : self::DEFAULT_TYPE;
        $dedupe = \is_string($payload['dedupe'] ?? null) && '' !== $payload['dedupe'] ? $payload['dedupe'] : self::bodyHash($request);

        return new WebhookRemoteEvent($type, $dedupe, $payload, null, self::context($payload));
    }

    /**
     * @param array<mixed> $payload
     */
    private static function context(array $payload): EventContext
    {
        $actor = $payload['actor'] ?? null;
        $facts = \is_array($payload['facts'] ?? null) ? $payload['facts'] : [];
        $fact = static fn (string $name): Fact => Fact::fromBool(\is_bool($facts[$name] ?? null) ? $facts[$name] : null);
        $attributes = array_filter(
            \is_array($payload['attributes'] ?? null) ? $payload['attributes'] : [],
            static fn (mixed $value): bool => \is_string($value) || \is_int($value) || \is_bool($value),
        );
        $target = $payload['target'] ?? null;

        return new EventContext(
            actor: \is_array($actor) && \is_string($actor['id'] ?? null) ? new Actor($actor['id'], \is_string($actor['name'] ?? null) ? $actor['name'] : null) : null,
            project: self::reference(Reference::PROJECT, $payload['project'] ?? null),
            target: \is_array($target) && 2 === \count($target) ? self::reference((string) $target[0], $target[1]) : null,
            note: self::reference(Reference::NOTE, $payload['note'] ?? null),
            discussion: self::reference(Reference::DISCUSSION, $payload['discussion'] ?? null),
            facts: new EventFacts(
                systemGenerated: $fact('systemGenerated'),
                edit: $fact('edit'),
                confidential: $fact('confidential'),
                mentionsEndpoint: $fact('mentionsEndpoint'),
            ),
            attributes: $attributes,
        );
    }

    private static function reference(string $kind, mixed $id): ?Reference
    {
        return \is_string($id) || \is_int($id) ? new Reference($kind, (string) $id) : null;
    }
}
