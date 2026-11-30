<?php

// file generated with AI assistance: Claude Code - 2026-11-27 21:41:27 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\Secret;

use Dmstr\ApiPlatformUtils\Service\CredentialEncryption;
use Dmstr\Webhook\Entity\WebhookEndpoint;

/**
 * The secret of a webhook endpoint, encrypted with the key of the connection
 * secrets (`CREDENTIALS_ENCRYPTION_KEY`) through {@see CredentialEncryption}.
 * The plain secret exists only between the write (API, console) and
 * {@see storeNewSecret()}, and between {@see secret()} and the comparison of
 * the verification strategy.
 */
final readonly class WebhookEndpointSecrets
{
    private const string KEY = 'secret';

    public function __construct(private CredentialEncryption $encryption)
    {
    }

    /**
     * Encrypts a secret set through the API or the console, if there is one,
     * and stamps `secretChangedAt` (the audited trace of the rotation).
     *
     * @return bool whether a new secret was stored
     */
    public function storeNewSecret(WebhookEndpoint $endpoint, ?\DateTimeImmutable $now = null): bool
    {
        $secret = $endpoint->takeNewSecret();
        if (null === $secret) {
            return false;
        }

        $endpoint->replaceSecretCiphertext($this->encryption->encrypt([self::KEY => $secret]), $now ?? new \DateTimeImmutable());

        return true;
    }

    /** The plain secret for the verification strategy; null without a stored secret. */
    public function secret(WebhookEndpoint $endpoint): ?string
    {
        $ciphertext = $endpoint->getSecretCiphertext();
        if (null === $ciphertext) {
            return null;
        }

        $secret = $this->encryption->decrypt($ciphertext)[self::KEY] ?? null;

        return \is_string($secret) && '' !== $secret ? $secret : null;
    }

    /**
     * Constant-time comparison of a presented token (header token, secret
     * path segment) with the stored secret; false without a stored secret.
     */
    public function matches(WebhookEndpoint $endpoint, string $presented): bool
    {
        $secret = $this->secret($endpoint);

        return null !== $secret && hash_equals($secret, $presented);
    }
}
