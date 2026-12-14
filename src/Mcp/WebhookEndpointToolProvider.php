<?php

// file generated with AI assistance: Claude Code - 2026-12-14 11:38:39 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\Mcp;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProviderInterface;
use Dmstr\Webhook\Entity\WebhookEndpoint;
use Dmstr\Webhook\Mcp\Input\EndpointGetInput;
use Dmstr\Webhook\Mcp\Input\EndpointListInput;
use Dmstr\Webhook\Mcp\Output\EndpointList;
use Dmstr\Webhook\Mcp\Output\EndpointView;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\QueryBuilder;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Uid\Uuid;

/**
 * The provider of the MCP tools `webhook_endpoint_list` and
 * `webhook_endpoint_get` ({@see WebhookMcpTools}).
 *
 * Reads with one DQL query of scalar fields, never whole entities: the
 * secret ciphertext, the IP allowlist and the allowed actor ids are not
 * selected, the two connections only by their id, and no entity becomes
 * managed. The list takes the filters of the REST list (slug and source type
 * exact, active), sorted by slug, and returns at most
 * {@see WebhookMcpTools::ENDPOINT_LIST_CAP} rows per page. An unknown id is
 * an error with a fixed message; argument errors never repeat a value
 * ({@see ToolArguments}).
 *
 * @implements ProviderInterface<EndpointList|EndpointView>
 */
final readonly class WebhookEndpointToolProvider implements ProviderInterface
{
    public const string NOT_FOUND_MESSAGE = 'Webhook endpoint not found.';

    public function __construct(private EntityManagerInterface $entityManager)
    {
    }

    public function provide(Operation $operation, array $uriVariables = [], array $context = []): EndpointList|EndpointView
    {
        return match ($operation->getName()) {
            WebhookMcpTools::ENDPOINT_LIST => $this->list(ToolArguments::fromContext($context, EndpointListInput::ARGUMENTS)),
            WebhookMcpTools::ENDPOINT_GET => $this->get(ToolArguments::fromContext($context, EndpointGetInput::ARGUMENTS)),
            default => throw new \LogicException(\sprintf('%s provides only the tools %s and %s.', self::class, WebhookMcpTools::ENDPOINT_LIST, WebhookMcpTools::ENDPOINT_GET)),
        };
    }

    private function list(ToolArguments $arguments): EndpointList
    {
        $slug = $arguments->string('slug', WebhookEndpoint::MAX_SLUG_LENGTH);
        $sourceType = $arguments->string('sourceType', WebhookEndpoint::MAX_SOURCE_TYPE_LENGTH);
        $active = $arguments->bool('active');
        $page = $arguments->page('page');

        $query = $this->select()
            ->orderBy('ep.slug', 'ASC')
            ->setFirstResult(($page - 1) * WebhookMcpTools::ENDPOINT_LIST_CAP)
            // One more than the cap: tells whether there is a next page.
            ->setMaxResults(WebhookMcpTools::ENDPOINT_LIST_CAP + 1);
        if (null !== $slug) {
            $query->andWhere('ep.slug = :slug')->setParameter('slug', $slug);
        }
        if (null !== $sourceType) {
            $query->andWhere('ep.sourceType = :sourceType')->setParameter('sourceType', $sourceType);
        }
        if (null !== $active) {
            $query->andWhere('ep.active = :active')->setParameter('active', $active, 'boolean');
        }

        /** @var list<array<string, mixed>> $rows */
        $rows = $query->getQuery()->getArrayResult();
        $hasMore = \count($rows) > WebhookMcpTools::ENDPOINT_LIST_CAP;

        return new EndpointList(
            array_map(self::view(...), \array_slice($rows, 0, WebhookMcpTools::ENDPOINT_LIST_CAP)),
            $page,
            WebhookMcpTools::ENDPOINT_LIST_CAP,
            $hasMore,
        );
    }

    private function get(ToolArguments $arguments): EndpointView
    {
        $id = $arguments->requiredUuid('id');

        /** @var list<array<string, mixed>> $rows */
        $rows = $this->select()
            ->andWhere('ep.id = :id')
            ->setParameter('id', $id, 'uuid')
            ->getQuery()
            ->getArrayResult();
        if ([] === $rows) {
            throw new NotFoundHttpException(self::NOT_FOUND_MESSAGE);
        }

        return self::view($rows[0]);
    }

    /** The published fields; never the secret, its ciphertext, `ipAllowlist` or `allowedActorIds`. */
    private function select(): QueryBuilder
    {
        return $this->entityManager->createQueryBuilder()
            ->select(
                'ep.id AS id',
                'ep.slug AS slug',
                'ep.sourceType AS sourceType',
                'ep.mode AS mode',
                'ep.active AS active',
                'ep.actorId AS actorId',
                'ep.actorHandle AS actorHandle',
                'ep.actorRateLimit AS actorRateLimit',
                'fc.id AS flowableConnectionId',
                'rc.id AS replyConnectionId',
                'ep.classifierAgent AS classifierAgent',
                'ep.classifierRateLimit AS classifierRateLimit',
                'ep.bodyCap AS bodyCap',
                'ep.rateLimit AS rateLimit',
                'ep.secretChangedAt AS secretChangedAt',
                'ep.createdAt AS createdAt',
                'ep.updatedAt AS updatedAt',
            )
            ->from(WebhookEndpoint::class, 'ep')
            ->leftJoin('ep.flowableConnection', 'fc')
            ->leftJoin('ep.replyConnection', 'rc');
    }

    /**
     * @param array<string, mixed> $row
     */
    private static function view(array $row): EndpointView
    {
        return new EndpointView(
            id: (string) self::uuid($row['id']),
            slug: (string) $row['slug'],
            sourceType: (string) $row['sourceType'],
            mode: null === $row['mode'] ? null : (string) $row['mode'],
            active: (bool) $row['active'],
            actorId: null === $row['actorId'] ? null : (string) $row['actorId'],
            actorHandle: null === $row['actorHandle'] ? null : (string) $row['actorHandle'],
            actorRateLimit: (int) $row['actorRateLimit'],
            flowableConnectionId: self::uuid($row['flowableConnectionId']),
            replyConnectionId: self::uuid($row['replyConnectionId']),
            classifierAgent: null === $row['classifierAgent'] ? null : (string) $row['classifierAgent'],
            classifierRateLimit: (int) $row['classifierRateLimit'],
            bodyCap: null === $row['bodyCap'] ? null : (int) $row['bodyCap'],
            rateLimit: null === $row['rateLimit'] ? null : (int) $row['rateLimit'],
            secretChangedAt: self::time($row['secretChangedAt']),
            createdAt: (string) self::time($row['createdAt']),
            updatedAt: (string) self::time($row['updatedAt']),
        );
    }

    private static function uuid(mixed $value): ?string
    {
        if (null === $value) {
            return null;
        }
        if (!$value instanceof Uuid) {
            throw new \UnexpectedValueException('An id is not a UUID.');
        }

        return $value->toRfc4122();
    }

    private static function time(mixed $value): ?string
    {
        return $value instanceof \DateTimeInterface ? $value->format(\DATE_RFC3339) : null;
    }
}
