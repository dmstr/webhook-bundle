<?php

// file generated with AI assistance: Claude Code - 2026-12-08 09:32:22 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\State;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProviderInterface;
use Dmstr\Webhook\Dto\WebhookEventPayload;
use Dmstr\Webhook\Entity\WebhookEvent;
use Doctrine\DBAL\Connection;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Uid\Uuid;

/**
 * The payload of one event for `GET /api/admin/webhook_events/{id}/payload`
 * (operation `webhook_event_payload`): reads the column `payload` of the
 * event through DBAL, the id bound as type `uuid`.
 *
 * The operation's own `security` (`webhook:event:read_payload`) is checked
 * before this provider runs, so a caller without that permission never
 * makes it read. An unknown or invalid id is a 404 with a fixed message;
 * no error carries payload text.
 *
 * @implements ProviderInterface<WebhookEventPayload>
 */
final readonly class WebhookEventPayloadProvider implements ProviderInterface
{
    public const string NOT_FOUND_MESSAGE = 'Webhook event not found.';

    public function __construct(private Connection $connection)
    {
    }

    public function provide(Operation $operation, array $uriVariables = [], array $context = []): WebhookEventPayload
    {
        $id = self::id($uriVariables['id'] ?? null);
        if (null === $id) {
            throw new NotFoundHttpException(self::NOT_FOUND_MESSAGE);
        }

        $payload = $this->connection->fetchOne(
            'SELECT payload FROM '.WebhookEvent::TABLE.' WHERE id = :id',
            ['id' => $id],
            ['id' => 'uuid'],
        );
        if (false === $payload || null === $payload) {
            throw new NotFoundHttpException(self::NOT_FOUND_MESSAGE);
        }

        return new WebhookEventPayload($id->toRfc4122(), (string) $payload);
    }

    private static function id(mixed $value): ?Uuid
    {
        if ($value instanceof Uuid) {
            return $value;
        }

        return \is_string($value) && Uuid::isValid($value) ? Uuid::fromString($value) : null;
    }
}
