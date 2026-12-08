<?php

// file generated with AI assistance: Claude Code - 2026-12-08 09:35:07 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\Tests\Unit\Entity;

use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Get;
use ApiPlatform\Metadata\GetCollection;
use Dmstr\Webhook\Dto\WebhookEventPayload;
use Dmstr\Webhook\Entity\WebhookEndpoint;
use Dmstr\Webhook\Entity\WebhookEvent;
use Dmstr\Webhook\Retention\WebhookEventPruneResult;
use Dmstr\Webhook\Tests\Support\InMemoryWebhookStore;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping\Column;
use Gedmo\Mapping\Annotation\Versioned;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Serializer\Attribute\Groups;
use Symfony\Component\Validator\Constraints\Range;

/**
 * The entity side of the classifier fallback without kernel and database:
 * the status `classifying`, the route origins, the new event columns and
 * their serialization groups (`routeOrigin` in list and item, `attributes`
 * only in the item, the classification claim like the start claim, the
 * payload in none), and the classifier rate limit of the endpoint, modelled
 * like the rate limit per actor. The mapping is compared with the columns
 * the migration `Version20261208093500` adds; the database tests compare
 * the schema itself.
 */
final class WebhookEventClassifierTest extends TestCase
{
    public function testClassifyingIsAStatusThatFitsTheColumn(): void
    {
        self::assertSame('classifying', WebhookEvent::STATUS_CLASSIFYING);
        self::assertContains(WebhookEvent::STATUS_CLASSIFYING, WebhookEvent::STATUSES);
        self::assertSame(array_values(array_unique(WebhookEvent::STATUSES)), WebhookEvent::STATUSES);
        foreach (WebhookEvent::STATUSES as $status) {
            self::assertLessThanOrEqual(self::column(WebhookEvent::class, 'status')->length, \strlen($status), $status);
        }

        $event = self::event();
        $event->setStatus(WebhookEvent::STATUS_CLASSIFYING);
        self::assertSame(WebhookEvent::STATUS_CLASSIFYING, $event->getStatus());
        self::assertNull($event->getReason());
    }

    public function testTheRouteOrigins(): void
    {
        self::assertSame(['rule', 'classifier'], WebhookEvent::ROUTE_ORIGINS);
        self::assertSame('rule', WebhookEvent::ROUTE_ORIGIN_RULE);
        self::assertSame('classifier', WebhookEvent::ROUTE_ORIGIN_CLASSIFIER);
        foreach (WebhookEvent::ROUTE_ORIGINS as $origin) {
            self::assertLessThanOrEqual(WebhookEvent::MAX_ROUTE_ORIGIN_LENGTH, \strlen($origin));
        }
    }

    public function testANewEventHasNoOriginNoAttributesAndNoClassificationClaim(): void
    {
        $event = self::event();

        self::assertNull($event->getRouteOrigin());
        self::assertNull($event->getAttributes());
        self::assertNull($event->getClassifyClaimedAt());
    }

    /**
     * @return iterable<string, array{string, string, string, ?int, bool}>
     */
    public static function eventColumns(): iterable
    {
        yield 'routeOrigin' => ['routeOrigin', 'route_origin', Types::STRING, 20, true];
        yield 'attributes' => ['attributes', 'attributes', Types::JSON, null, true];
        yield 'classifyClaimedAt' => ['classifyClaimedAt', 'classify_claimed_at', Types::DATETIMETZ_IMMUTABLE, null, true];
    }

    #[DataProvider('eventColumns')]
    public function testTheEventColumnsMatchTheMigration(string $property, string $name, string $type, ?int $length, bool $nullable): void
    {
        $column = self::column(WebhookEvent::class, $property);

        self::assertSame($name, $column->name ?? $property);
        self::assertSame($type, $column->type);
        self::assertSame($length, $column->length);
        self::assertSame($nullable, $column->nullable);
        self::assertSame([], $column->options);
    }

    public function testTheSerializationGroupsOfTheNewEventFields(): void
    {
        self::assertSame([WebhookEvent::GROUP_LIST], self::groupsOf(WebhookEvent::class, 'routeOrigin'));
        self::assertSame([WebhookEvent::GROUP_ITEM], self::groupsOf(WebhookEvent::class, 'attributes'));
        self::assertSame(self::groupsOf(WebhookEvent::class, 'startClaimedAt'), self::groupsOf(WebhookEvent::class, 'classifyClaimedAt'));
        self::assertNull(self::groupsOf(WebhookEvent::class, 'payload'), 'the payload stays in no group');
        self::assertNotSame(WebhookEvent::GROUP_LIST, WebhookEvent::GROUP_ITEM);
    }

    /**
     * The list uses the resource's groups (list only), the item adds the
     * item group: `attributes` appears in the item response only. The
     * payload and the prune operation keep their own groups, without the
     * item group.
     */
    public function testOnlyTheItemOperationAddsTheItemGroup(): void
    {
        $attributes = new \ReflectionClass(WebhookEvent::class)->getAttributes(ApiResource::class);
        self::assertCount(1, $attributes);
        $resource = $attributes[0]->newInstance();
        self::assertSame(['groups' => [WebhookEvent::GROUP_LIST]], $resource->getNormalizationContext());

        $contexts = [];
        foreach ($resource->getOperations() ?? [] as $operation) {
            $key = $operation instanceof GetCollection ? 'list' : ($operation->getName() ?? ($operation instanceof Get ? 'item' : get_debug_type($operation)));
            $contexts[$key] = $operation->getNormalizationContext();
        }
        self::assertSame([
            'list' => null,
            'item' => ['groups' => [WebhookEvent::GROUP_LIST, WebhookEvent::GROUP_ITEM]],
            'webhook_event_payload' => ['groups' => [WebhookEventPayload::GROUP]],
            'webhook_event_prune' => ['groups' => [WebhookEventPruneResult::GROUP]],
        ], $contexts, 'the list keeps the resource groups, only the item adds the item group');
    }

    public function testTheClassifierRateLimitIsModelledLikeTheActorRateLimit(): void
    {
        $endpoint = new WebhookEndpoint();
        self::assertSame(20, WebhookEndpoint::DEFAULT_CLASSIFIER_RATE_LIMIT);
        self::assertSame(20, $endpoint->getClassifierRateLimit());
        self::assertSame(7, $endpoint->setClassifierRateLimit(7)->getClassifierRateLimit());

        $column = self::column(WebhookEndpoint::class, 'classifierRateLimit');
        $actor = self::column(WebhookEndpoint::class, 'actorRateLimit');
        self::assertSame('classifier_rate_limit', $column->name);
        self::assertSame(Types::INTEGER, $column->type);
        self::assertSame($actor->nullable, $column->nullable);
        self::assertFalse($column->nullable);
        self::assertSame(['default' => 20], $column->options);

        self::assertSame(self::groupsOf(WebhookEndpoint::class, 'actorRateLimit'), self::groupsOf(WebhookEndpoint::class, 'classifierRateLimit'));
        self::assertSame([WebhookEndpoint::GROUP_READ, WebhookEndpoint::GROUP_WRITE], self::groupsOf(WebhookEndpoint::class, 'classifierRateLimit'));
        $property = new \ReflectionProperty(WebhookEndpoint::class, 'classifierRateLimit');
        self::assertCount(1, $property->getAttributes(Versioned::class), 'audited like every configuration field');
        $range = $property->getAttributes(Range::class)[0]->newInstance();
        self::assertSame(1, $range->min);
        self::assertSame(WebhookEndpoint::MAX_RATE_LIMIT, $range->max);
    }

    /**
     * @return iterable<string, array{int, bool}>
     */
    public static function rateLimits(): iterable
    {
        yield 'zero' => [0, false];
        yield 'one' => [1, true];
        yield 'default' => [20, true];
        yield 'maximum' => [WebhookEndpoint::MAX_RATE_LIMIT, true];
        yield 'above the maximum' => [WebhookEndpoint::MAX_RATE_LIMIT + 1, false];
        yield 'negative' => [-1, false];
    }

    #[DataProvider('rateLimits')]
    public function testTheClassifierRateLimitIsValidated(int $limit, bool $valid): void
    {
        $violations = new InMemoryWebhookStore()->validator->validateProperty(new WebhookEndpoint()->setClassifierRateLimit($limit), 'classifierRateLimit');

        self::assertSame($valid, 0 === \count($violations));
    }

    private static function event(): WebhookEvent
    {
        return new WebhookEvent(new WebhookEndpoint()->setMode('process'), 'key', '{}', '/webhook/x', 'webhook.passthrough');
    }

    /** @param class-string $class */
    private static function column(string $class, string $property): Column
    {
        $attributes = new \ReflectionProperty($class, $property)->getAttributes(Column::class);
        self::assertCount(1, $attributes, $property);

        return $attributes[0]->newInstance();
    }

    /**
     * @param class-string $class
     *
     * @return list<string>|null null without a Groups attribute
     */
    private static function groupsOf(string $class, string $property): ?array
    {
        $attributes = new \ReflectionProperty($class, $property)->getAttributes(Groups::class);

        return [] === $attributes ? null : $attributes[0]->newInstance()->groups;
    }
}

// - revised 2026-12-08 (the payload and prune operations of 0.6.0 keep their own groups)
