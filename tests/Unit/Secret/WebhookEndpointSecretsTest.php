<?php

// file generated with AI assistance: Claude Code - 2026-11-30 21:46:11 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\Tests\Unit\Secret;

use Dmstr\ApiPlatformUtils\Service\CredentialEncryption;
use Dmstr\Webhook\Entity\WebhookEndpoint;
use Dmstr\Webhook\Secret\WebhookEndpointSecrets;
use PHPUnit\Framework\TestCase;

/**
 * The write-only secret of an endpoint without kernel and database: the
 * mask instead of the secret, keep-on-mask, the request to remove it, the
 * encryption with CredentialEncryption, the rotation time and the
 * comparison of a presented token.
 */
final class WebhookEndpointSecretsTest extends TestCase
{
    private const string SECRET = 'test-secret-0123456789abcdefghijklmnop';
    private const string ROTATED = 'rotated-secret-0123456789abcdefghijklmn';

    private WebhookEndpointSecrets $secrets;

    protected function setUp(): void
    {
        $this->secrets = new WebhookEndpointSecrets(new CredentialEncryption(random_bytes(\SODIUM_CRYPTO_SECRETBOX_KEYBYTES)));
    }

    public function testANewEndpointHasNoSecretAndNoMask(): void
    {
        $endpoint = new WebhookEndpoint();

        self::assertNull($endpoint->getSecret());
        self::assertFalse($endpoint->hasSecret());
        self::assertNull($endpoint->getSecretChangedAt());
        self::assertNull($this->secrets->secret($endpoint));
        self::assertFalse($this->secrets->matches($endpoint, ''));
    }

    public function testStoreEncryptsStampsAndForgetsThePlainSecret(): void
    {
        $endpoint = new WebhookEndpoint()->setSecret(self::SECRET);
        self::assertSame(WebhookEndpoint::MASK, $endpoint->getSecret());

        $now = new \DateTimeImmutable('2026-11-27 12:00:00');
        self::assertTrue($this->secrets->storeNewSecret($endpoint, $now));

        self::assertSame(WebhookEndpoint::MASK, $endpoint->getSecret());
        self::assertNull($endpoint->peekNewSecret());
        self::assertSame($now, $endpoint->getSecretChangedAt());
        self::assertNotNull($endpoint->getSecretCiphertext());
        self::assertStringNotContainsString(self::SECRET, (string) $endpoint->getSecretCiphertext());
        self::assertSame(self::SECRET, $this->secrets->secret($endpoint));
        self::assertTrue($this->secrets->matches($endpoint, self::SECRET));
        self::assertFalse($this->secrets->matches($endpoint, self::ROTATED));

        // Nothing pending: a second store changes nothing.
        self::assertFalse($this->secrets->storeNewSecret($endpoint, new \DateTimeImmutable('2026-11-28')));
        self::assertSame($now, $endpoint->getSecretChangedAt());
    }

    public function testTheMaskKeepsTheStoredSecret(): void
    {
        $endpoint = self::stored($this->secrets, self::SECRET);
        $ciphertext = $endpoint->getSecretCiphertext();
        $changedAt = $endpoint->getSecretChangedAt();

        $endpoint->setSecret(WebhookEndpoint::MASK);

        self::assertNull($endpoint->peekNewSecret());
        self::assertFalse($endpoint->isSecretRemovalRequested());
        self::assertFalse($this->secrets->storeNewSecret($endpoint));
        self::assertSame($ciphertext, $endpoint->getSecretCiphertext());
        self::assertSame($changedAt, $endpoint->getSecretChangedAt());
        self::assertSame(self::SECRET, $this->secrets->secret($endpoint));
    }

    public function testRotationReplacesSecretAndTime(): void
    {
        $endpoint = self::stored($this->secrets, self::SECRET);
        $before = $endpoint->getSecretChangedAt();

        $endpoint->setSecret(self::ROTATED);
        $this->secrets->storeNewSecret($endpoint, new \DateTimeImmutable('2030-01-01'));

        self::assertNotEquals($before, $endpoint->getSecretChangedAt());
        self::assertSame(self::ROTATED, $this->secrets->secret($endpoint));
        self::assertFalse($this->secrets->matches($endpoint, self::SECRET));
    }

    public function testNullRequestsRemovalButKeepsTheStoredSecret(): void
    {
        $endpoint = self::stored($this->secrets, self::SECRET);

        $endpoint->setSecret(null);

        self::assertTrue($endpoint->isSecretRemovalRequested());
        self::assertTrue($endpoint->hasSecret());
        self::assertSame(WebhookEndpoint::MASK, $endpoint->getSecret());
        self::assertSame(self::SECRET, $this->secrets->secret($endpoint));
    }

    public function testEffectiveLimitsFallBackToTheBundleDefaults(): void
    {
        $endpoint = new WebhookEndpoint();
        self::assertSame(1048576, $endpoint->effectiveBodyCap(1048576));
        self::assertSame(60, $endpoint->effectiveRateLimit(60));

        $endpoint->setBodyCap(1024)->setRateLimit(5);
        self::assertSame(1024, $endpoint->effectiveBodyCap(1048576));
        self::assertSame(5, $endpoint->effectiveRateLimit(60));
    }

    private static function stored(WebhookEndpointSecrets $secrets, string $secret): WebhookEndpoint
    {
        $endpoint = new WebhookEndpoint()->setSecret($secret);
        $secrets->storeNewSecret($endpoint, new \DateTimeImmutable('2026-11-27 12:00:00'));

        return $endpoint;
    }
}
