<?php

// file generated with AI assistance: Claude Code - 2026-11-27 22:08:51 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\Adapter;

use Dmstr\Webhook\Entity\WebhookEvent;
use Dmstr\Webhook\Secret\WebhookSecretFormat;
use Psr\Clock\ClockInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\RemoteEvent\RemoteEvent;
use Symfony\Component\Webhook\Exception\RejectWebhookException;

/**
 * Source `standard_webhooks` (disabled by default): signed deliveries per
 * the Standard Webhooks specification (https://www.standardwebhooks.com/).
 *
 *  - Headers `webhook-id` (message id), `webhook-timestamp` (Unix seconds)
 *    and `webhook-signature` (space-separated list of `v1,<base64>`; other
 *    versions are ignored).
 *  - Signature: base64 of HMAC-SHA256 over `<id>.<timestamp>.<raw body>`,
 *    keyed with the base64-decoded part of the endpoint secret
 *    `whsec_<base64>`. Any one matching `v1` signature verifies.
 *  - Replay window: the timestamp may differ from the server time by at
 *    most {@see self::TOLERANCE_SECONDS} in either direction (inclusive);
 *    a timestamp that is not an integer fails verification. The server
 *    time comes from the PSR-20 clock passed to the constructor (the
 *    bundle wires the host's `clock` service when there is one), else from
 *    the system time.
 *  - Dedupe key: `webhook-id`. Type: the payload's `type` if it is a string,
 *    else `webhook.standard_webhooks`. Event time: the payload's
 *    `timestamp` if it is an RFC 3339 date-time.
 */
#[AsWebhookAdapter(self::SOURCE)]
final class StandardWebhooksParser extends AbstractWebhookParser
{
    public const string SOURCE = 'standard_webhooks';
    public const string ID_HEADER = 'webhook-id';
    public const string TIMESTAMP_HEADER = 'webhook-timestamp';
    public const string SIGNATURE_HEADER = 'webhook-signature';
    public const int TOLERANCE_SECONDS = 300;
    public const string TYPE = 'webhook.standard_webhooks';

    private const string RFC3339 = '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(\.\d{1,9})?(Z|[+-]\d{2}:\d{2})\z/i';

    /**
     * @param ClockInterface|null $clock source of the server time of the
     *                                   replay window; null uses the
     *                                   system time
     */
    public function __construct(
        private readonly ?ClockInterface $clock = null,
    ) {
    }

    public function verificationStrategy(): VerificationStrategy
    {
        return VerificationStrategy::StandardWebhooks;
    }

    /**
     * The `webhook-signature` header value for a message (senders, tests).
     */
    public static function sign(#[\SensitiveParameter] string $secret, string $id, int $timestamp, string $body): string
    {
        $key = self::key($secret);
        if (null === $key) {
            throw new \InvalidArgumentException('A Standard Webhooks secret is "whsec_" followed by base64.');
        }

        return 'v1,'.base64_encode(hash_hmac('sha256', $id.'.'.$timestamp.'.'.$body, $key, true));
    }

    protected function doParse(Request $request, #[\SensitiveParameter] string $secret): RemoteEvent
    {
        $id = (string) $request->headers->get(self::ID_HEADER, '');
        $timestamp = (string) $request->headers->get(self::TIMESTAMP_HEADER, '');
        $signatures = (string) $request->headers->get(self::SIGNATURE_HEADER, '');

        if ('' === $id || \strlen($id) > WebhookEvent::MAX_DEDUPE_KEY_LENGTH || '' === $signatures) {
            throw new RejectWebhookException(401, 'Missing Standard Webhooks headers.');
        }
        if (1 !== preg_match('/^[0-9]{1,12}\z/', $timestamp)) {
            throw new RejectWebhookException(401, 'Malformed webhook timestamp.');
        }
        if (abs($this->now() - (int) $timestamp) > self::TOLERANCE_SECONDS) {
            throw new RejectWebhookException(401, 'Webhook timestamp outside the replay window.');
        }

        $key = self::key($secret);
        if (null === $key) {
            throw new RejectWebhookException(401, 'The endpoint secret is not a Standard Webhooks secret.');
        }

        $expected = base64_encode(hash_hmac('sha256', $id.'.'.$timestamp.'.'.$request->getContent(), $key, true));
        $verified = false;
        foreach (explode(' ', $signatures) as $candidate) {
            [$version, $signature] = array_pad(explode(',', $candidate, 2), 2, '');
            // No early exit: every v1 candidate is compared.
            if ('v1' === $version && hash_equals($expected, $signature)) {
                $verified = true;
            }
        }
        if (!$verified) {
            throw new RejectWebhookException(401, 'Invalid webhook signature.');
        }

        $payload = self::jsonPayload($request);

        return new WebhookRemoteEvent(self::type($payload), $id, $payload, self::time($payload));
    }

    /** The server time in Unix seconds: the clock's, else the system time. */
    private function now(): int
    {
        return null !== $this->clock ? $this->clock->now()->getTimestamp() : time();
    }

    /** The HMAC key: the base64-decoded part of `whsec_<base64>`; null for any other secret. */
    private static function key(#[\SensitiveParameter] string $secret): ?string
    {
        if (!str_starts_with($secret, WebhookSecretFormat::STANDARD_WEBHOOKS_PREFIX)) {
            return null;
        }
        $key = base64_decode(substr($secret, \strlen(WebhookSecretFormat::STANDARD_WEBHOOKS_PREFIX)), true);

        return false === $key || '' === $key ? null : $key;
    }

    /**
     * @param array<mixed> $payload
     */
    private static function type(array $payload): string
    {
        $type = $payload['type'] ?? null;

        return \is_string($type) && '' !== trim($type) ? mb_substr($type, 0, WebhookEvent::MAX_TYPE_LENGTH) : self::TYPE;
    }

    /**
     * @param array<mixed> $payload
     */
    private static function time(array $payload): ?\DateTimeImmutable
    {
        $time = $payload['timestamp'] ?? null;
        if (!\is_string($time) || 1 !== preg_match(self::RFC3339, $time)) {
            return null;
        }

        try {
            return new \DateTimeImmutable($time);
        } catch (\Exception) {
            return null;
        }
    }
}

// - revised 2026-11-30 (optional PSR-20 clock for the replay window)
