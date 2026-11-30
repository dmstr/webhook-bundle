<?php

// file generated with AI assistance: Claude Code - 2026-11-27 22:08:51 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\Intake;

use Dmstr\Webhook\Adapter\WebhookRemoteEvent;
use Dmstr\Webhook\Entity\WebhookEndpoint;
use Dmstr\Webhook\Entity\WebhookEvent;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\RemoteEvent\RemoteEvent;
use Symfony\Component\Uid\Uuid;

/**
 * Stores accepted deliveries in `webhook_event` with one DBAL insert each,
 * not through the ORM: a unique violation on (`endpoint_id`, `dedupe_key`)
 * is the duplicate of an earlier (or concurrent) delivery, and a failed
 * ORM flush would close the EntityManager. The insert runs outside a
 * transaction, so the violation leaves the connection usable.
 */
final readonly class EventStore
{
    public function __construct(private EntityManagerInterface $entityManager)
    {
    }

    /**
     * @param string $payload the raw request body
     *
     * @return Uuid|null the id of the new event row; null for a duplicate
     */
    public function insert(WebhookEndpoint $endpoint, RemoteEvent $event, string $source, string $payload): ?Uuid
    {
        $id = Uuid::v7();

        try {
            $this->entityManager->getConnection()->insert(WebhookEvent::TABLE, [
                'id' => $id,
                'endpoint_id' => $endpoint->getId(),
                'source' => mb_substr($source, 0, WebhookEvent::MAX_SOURCE_LENGTH),
                'type' => mb_substr($event->getName(), 0, WebhookEvent::MAX_TYPE_LENGTH),
                'event_time' => $event instanceof WebhookRemoteEvent ? $event->getTime() : null,
                'status' => WebhookEvent::STATUS_RECEIVED,
                'dedupe_key' => self::dedupeKey($event->getId()),
                'payload' => $payload,
                'received_at' => new \DateTimeImmutable(),
            ], [
                'id' => 'uuid',
                'endpoint_id' => 'uuid',
                'event_time' => Types::DATETIMETZ_IMMUTABLE,
                'received_at' => Types::DATETIMETZ_IMMUTABLE,
            ]);
        } catch (UniqueConstraintViolationException) {
            return null;
        }

        return $id;
    }

    /** The adapter's id, or its SHA-256 hex when it exceeds the column. */
    public static function dedupeKey(string $id): string
    {
        return \strlen($id) > WebhookEvent::MAX_DEDUPE_KEY_LENGTH ? hash('sha256', $id) : $id;
    }
}
