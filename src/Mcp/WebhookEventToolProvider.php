<?php

// file generated with AI assistance: Claude Code - 2026-12-14 11:38:39 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\Mcp;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProviderInterface;
use Dmstr\Webhook\Entity\WebhookEvent;
use Dmstr\Webhook\Mcp\Input\EventGetInput;
use Dmstr\Webhook\Mcp\Input\EventListInput;
use Dmstr\Webhook\Mcp\Output\EventList;
use Dmstr\Webhook\Mcp\Output\EventView;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\QueryBuilder;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Uid\Uuid;

/**
 * The provider of the MCP tools `webhook_event_list` and
 * `webhook_event_get` ({@see WebhookMcpTools}).
 *
 * Reads with one DQL query of scalar fields, never whole entities: the
 * column `payload` is not selected, so it is not even loaded, and no entity
 * becomes managed. The list takes the filters of the REST list (endpoint,
 * status, type, dedupe key, each exact), newest first, and returns at most
 * {@see WebhookMcpTools::EVENT_LIST_CAP} rows per page. Only the detail
 * returns the filter attributes. An unknown id is an error with a fixed
 * message; argument errors never repeat a value ({@see ToolArguments}).
 *
 * @implements ProviderInterface<EventList|EventView>
 */
final readonly class WebhookEventToolProvider implements ProviderInterface
{
    public const string NOT_FOUND_MESSAGE = 'Webhook event not found.';

    public function __construct(private EntityManagerInterface $entityManager)
    {
    }

    public function provide(Operation $operation, array $uriVariables = [], array $context = []): EventList|EventView
    {
        return match ($operation->getName()) {
            WebhookMcpTools::EVENT_LIST => $this->list(ToolArguments::fromContext($context, EventListInput::ARGUMENTS)),
            WebhookMcpTools::EVENT_GET => $this->get(ToolArguments::fromContext($context, EventGetInput::ARGUMENTS)),
            default => throw new \LogicException(\sprintf('%s provides only the tools %s and %s.', self::class, WebhookMcpTools::EVENT_LIST, WebhookMcpTools::EVENT_GET)),
        };
    }

    private function list(ToolArguments $arguments): EventList
    {
        $endpoint = $arguments->uuid('endpoint');
        $status = $arguments->choice('status', WebhookEvent::STATUSES);
        $type = $arguments->string('type', WebhookEvent::MAX_TYPE_LENGTH);
        $dedupeKey = $arguments->string('dedupeKey', WebhookEvent::MAX_DEDUPE_KEY_LENGTH);
        $page = $arguments->page('page');

        $query = $this->select()
            ->orderBy('e.receivedAt', 'DESC')
            ->addOrderBy('e.id', 'DESC')
            ->setFirstResult(($page - 1) * WebhookMcpTools::EVENT_LIST_CAP)
            // One more than the cap: tells whether there is a next page.
            ->setMaxResults(WebhookMcpTools::EVENT_LIST_CAP + 1);
        if (null !== $endpoint) {
            $query->andWhere('ep.id = :endpoint')->setParameter('endpoint', $endpoint, 'uuid');
        }
        if (null !== $status) {
            $query->andWhere('e.status = :status')->setParameter('status', $status);
        }
        if (null !== $type) {
            $query->andWhere('e.type = :type')->setParameter('type', $type);
        }
        if (null !== $dedupeKey) {
            $query->andWhere('e.dedupeKey = :dedupeKey')->setParameter('dedupeKey', $dedupeKey);
        }

        /** @var list<array<string, mixed>> $rows */
        $rows = $query->getQuery()->getArrayResult();
        $hasMore = \count($rows) > WebhookMcpTools::EVENT_LIST_CAP;

        return new EventList(
            array_map(static fn (array $row): EventView => self::view($row, false), \array_slice($rows, 0, WebhookMcpTools::EVENT_LIST_CAP)),
            $page,
            WebhookMcpTools::EVENT_LIST_CAP,
            $hasMore,
        );
    }

    private function get(ToolArguments $arguments): EventView
    {
        $id = $arguments->requiredUuid('id');

        /** @var list<array<string, mixed>> $rows */
        $rows = $this->select()
            ->addSelect('e.attributes AS attributes')
            ->andWhere('e.id = :id')
            ->setParameter('id', $id, 'uuid')
            ->getQuery()
            ->getArrayResult();
        if ([] === $rows) {
            throw new NotFoundHttpException(self::NOT_FOUND_MESSAGE);
        }

        return self::view($rows[0], true);
    }

    /** The read fields of the event and its endpoint; never `payload`, never `attributes` (the detail adds it). */
    private function select(): QueryBuilder
    {
        return $this->entityManager->createQueryBuilder()
            ->select(
                'e.id AS id',
                'ep.id AS endpointId',
                'ep.slug AS endpointSlug',
                'e.source AS source',
                'e.type AS type',
                'e.time AS time',
                'e.status AS status',
                'e.reason AS reason',
                'e.dedupeKey AS dedupeKey',
                'e.route AS route',
                'e.routeOrigin AS routeOrigin',
                'e.processInstanceId AS processInstanceId',
                'e.replyReference AS replyReference',
                'e.startClaimedAt AS startClaimedAt',
                'e.classifyClaimedAt AS classifyClaimedAt',
                'e.answerClaimedAt AS answerClaimedAt',
                'e.answerAttempts AS answerAttempts',
                'e.projectKind AS projectKind',
                'e.projectId AS projectId',
                'e.targetKind AS targetKind',
                'e.targetId AS targetId',
                'e.noteKind AS noteKind',
                'e.noteId AS noteId',
                'e.discussionKind AS discussionKind',
                'e.discussionId AS discussionId',
                'e.error AS error',
                'e.receivedAt AS receivedAt',
            )
            ->from(WebhookEvent::class, 'e')
            ->innerJoin('e.endpoint', 'ep');
    }

    /**
     * @param array<string, mixed> $row
     */
    private static function view(array $row, bool $detail): EventView
    {
        /** @var array<string, string|int|bool>|null $attributes */
        $attributes = $detail && \is_array($row['attributes'] ?? null) ? $row['attributes'] : null;

        return new EventView(
            id: self::uuid($row['id']),
            endpointId: self::uuid($row['endpointId']),
            endpointSlug: (string) $row['endpointSlug'],
            source: (string) $row['source'],
            type: (string) $row['type'],
            time: self::time($row['time']),
            status: (string) $row['status'],
            reason: self::nullableString($row['reason']),
            dedupeKey: (string) $row['dedupeKey'],
            route: self::nullableString($row['route']),
            routeOrigin: self::nullableString($row['routeOrigin']),
            processInstanceId: self::nullableString($row['processInstanceId']),
            replyReference: self::nullableString($row['replyReference']),
            startClaimedAt: self::time($row['startClaimedAt']),
            classifyClaimedAt: self::time($row['classifyClaimedAt']),
            answerClaimedAt: self::time($row['answerClaimedAt']),
            answerAttempts: (int) $row['answerAttempts'],
            projectKind: self::nullableString($row['projectKind']),
            projectId: self::nullableString($row['projectId']),
            targetKind: self::nullableString($row['targetKind']),
            targetId: self::nullableString($row['targetId']),
            noteKind: self::nullableString($row['noteKind']),
            noteId: self::nullableString($row['noteId']),
            discussionKind: self::nullableString($row['discussionKind']),
            discussionId: self::nullableString($row['discussionId']),
            error: self::nullableString($row['error']),
            receivedAt: (string) self::time($row['receivedAt']),
            attributes: $attributes,
        );
    }

    private static function uuid(mixed $value): string
    {
        if (!$value instanceof Uuid) {
            throw new \UnexpectedValueException('A webhook event id is not a UUID.');
        }

        return $value->toRfc4122();
    }

    private static function time(mixed $value): ?string
    {
        return $value instanceof \DateTimeInterface ? $value->format(\DATE_RFC3339) : null;
    }

    private static function nullableString(mixed $value): ?string
    {
        return null === $value ? null : (string) $value;
    }
}
