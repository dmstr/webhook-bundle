<?php

// file generated with AI assistance: Claude Code - 2026-12-03 18:24:37 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\Entity;

use ApiPlatform\Doctrine\Orm\Filter\BooleanFilter;
use ApiPlatform\Doctrine\Orm\Filter\SearchFilter;
use ApiPlatform\Metadata\ApiFilter;
use ApiPlatform\Metadata\ApiProperty;
use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Delete;
use ApiPlatform\Metadata\Get;
use ApiPlatform\Metadata\GetCollection;
use ApiPlatform\Metadata\Patch;
use ApiPlatform\Metadata\Post;
use ApiPlatform\OpenApi\Model\Operation as OpenApiOperation;
use Dmstr\Webhook\Model\AttributeKind;
use Dmstr\Webhook\Model\FilterAttributes;
use Dmstr\Webhook\OpenApi\OpenApiTag;
use Dmstr\Webhook\Security\WebhookPermissions;
use Dmstr\Webhook\Validator\DeclaredRouteFilters;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Gedmo\Mapping\Annotation as Gedmo;
use Symfony\Bridge\Doctrine\Validator\Constraints\UniqueEntity;
use Symfony\Component\Serializer\Attribute\Groups;
use Symfony\Component\Uid\Uuid;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Context\ExecutionContextInterface;

/**
 * A routing rule of an endpoint in the mode `process`: an event that passed
 * the filters and matches the rule goes to a process.
 *
 * - endpoint: the endpoint the rule belongs to; deleted with it.
 * - name: unique per endpoint.
 * - eventType: exact match on the event type the adapter reports; null
 *   matches any type.
 * - filters: adapter attribute name => required value (string, integer or
 *   boolean); every entry must be equal to the event's attribute; an empty
 *   map adds no condition. Names are lower snake_case
 *   ({@see FilterAttributes::NAME_PATTERN}); whether they are declared by the
 *   endpoint's adapter is checked where routes are written: the admin API
 *   and the `webhook:route:*` console twins validate the group
 *   {@see DeclaredRouteFilters::GROUP} with `Default`.
 * - processDefinitionKey, variables, agent: the process to start, its
 *   variables (name => string, integer or boolean) and the optional agent.
 *   Variables are static values an admin configures; nothing of an event
 *   (payload, note text) is ever written into them.
 * - priority: lower runs first; ties are ordered by `createdAt`, then id.
 * - active: an inactive route never matches.
 *
 * The id of the matching route is stored on the event
 * ({@see WebhookEvent::getRoute()}) as a string, without a foreign key.
 * Every field is audited (Gedmo loggable), like the endpoint.
 *
 * Admin API `/admin/webhook_routes` (below the host's API prefix), all
 * operations behind the permission `webhook:route:manage`. The endpoint is
 * given as IRI on create and cannot be changed afterwards (a PATCH ignores
 * it): a rule is checked against the adapter of its endpoint.
 */
#[ORM\Entity]
#[ORM\Table(name: self::TABLE)]
#[ORM\UniqueConstraint(name: self::UNIQUE_NAME_INDEX, columns: ['endpoint_id', 'name'])]
#[ORM\HasLifecycleCallbacks]
#[Gedmo\Loggable]
#[UniqueEntity(fields: ['endpoint', 'name'], message: 'The endpoint already has a route with this name.', errorPath: 'name')]
#[DeclaredRouteFilters(groups: [DeclaredRouteFilters::GROUP])]
#[ApiResource(
    operations: [
        new GetCollection(),
        new Get(),
        new Post(
            status: 201,
            denormalizationContext: ['groups' => [self::GROUP_WRITE, self::GROUP_CREATE]],
            validationContext: ['groups' => self::VALIDATION_GROUPS],
        ),
        new Patch(validationContext: ['groups' => self::VALIDATION_GROUPS]),
        new Delete(),
    ],
    routePrefix: '/admin',
    description: <<<'MD'
        A webhook route is a routing rule of a **WebhookEndpoint** in the mode `process`: an event that passed the endpoint's filters and matches the rule (event type and filters on the attributes the endpoint's adapter declares) goes to the process the route names, with the route's static variables and optional agent.

        Routes of an endpoint are tried by `priority` (lower first), then by creation time; inactive routes never match. The endpoint is set on create and cannot be changed. A filter on an attribute the adapter does not declare, or with a value of another kind, is rejected (422).

        Related: a routed **WebhookEvent** names its route by id.
        MD,
    normalizationContext: ['groups' => [self::GROUP_READ]],
    denormalizationContext: ['groups' => [self::GROUP_WRITE]],
    security: "is_granted('".WebhookPermissions::ROUTE_MANAGE."')",
    order: ['priority' => 'ASC', 'createdAt' => 'ASC', 'id' => 'ASC'],
    paginationEnabled: true,
    paginationItemsPerPage: 30,
    openapi: new OpenApiOperation(tags: [OpenApiTag::WEBHOOKS]),
)]
#[ApiFilter(SearchFilter::class, properties: ['endpoint' => 'exact', 'name' => 'exact', 'eventType' => 'exact'])]
#[ApiFilter(BooleanFilter::class, properties: ['active'])]
class WebhookRoute
{
    public const string TABLE = 'webhook_route';
    public const string GROUP_READ = 'webhook_route:read';
    public const string GROUP_WRITE = 'webhook_route:write';
    /** Fields that are written on create only (the endpoint). */
    public const string GROUP_CREATE = 'webhook_route:create';
    /** What the API and the console twins validate on every write. */
    public const array VALIDATION_GROUPS = ['Default', DeclaredRouteFilters::GROUP];
    public const string UNIQUE_NAME_INDEX = 'uniq_webhook_route_endpoint_name';

    private const string FILTERS_DESCRIPTION = 'Adapter attribute name => required value (string, integer or boolean); every entry must equal the event\'s attribute, an empty map adds no condition. Only attributes the adapter of the endpoint declares, with a value of the declared kind (422 otherwise, listing the declared names). Replaced as a whole on PATCH.';
    private const string VARIABLES_DESCRIPTION = 'Process variable name => value (string, integer or boolean), passed to the process when the route matches. Static values configured by an admin: nothing from an event\'s payload or note text ever flows into them. Names: letters, digits and underscores, not starting with a digit. Replaced as a whole on PATCH.';

    public const int MAX_NAME_LENGTH = 100;
    public const int MAX_EVENT_TYPE_LENGTH = WebhookEvent::MAX_TYPE_LENGTH;
    public const int MAX_REFERENCE_LENGTH = 255;
    public const int MAX_ENTRIES = 50;
    public const int MAX_VARIABLE_NAME_LENGTH = 64;
    public const string VARIABLE_NAME_PATTERN = '/^[A-Za-z_][A-Za-z0-9_]*\z/';
    public const int MAX_VALUE_LENGTH = 1000;
    public const int MAX_PRIORITY = 1000000;

    #[ORM\Id]
    #[ORM\Column(type: 'uuid')]
    #[ApiProperty(identifier: true, writable: false)]
    #[Groups([self::GROUP_READ])]
    private Uuid $id;

    #[ORM\ManyToOne(targetEntity: WebhookEndpoint::class)]
    #[ORM\JoinColumn(name: 'endpoint_id', referencedColumnName: 'id', nullable: false, onDelete: 'CASCADE')]
    #[Assert\NotNull(message: 'A route belongs to an endpoint.')]
    #[ApiProperty(
        description: 'The endpoint the route belongs to (IRI). Required on create, cannot be changed afterwards.',
        openapiContext: ['format' => 'iri-reference', 'x-label-property' => 'slug', 'x-search-property' => 'slug', 'x-collection' => '/api/admin/webhook_endpoints'],
    )]
    #[Groups([self::GROUP_READ, self::GROUP_CREATE])]
    #[Gedmo\Versioned]
    private ?WebhookEndpoint $endpoint = null;

    #[ORM\Column(type: Types::STRING, length: self::MAX_NAME_LENGTH)]
    #[Assert\NotBlank]
    #[Assert\Length(max: self::MAX_NAME_LENGTH)]
    #[ApiProperty(description: 'Name of the route, unique per endpoint.')]
    #[Groups([self::GROUP_READ, self::GROUP_WRITE])]
    #[Gedmo\Versioned]
    private string $name = '';

    #[ORM\Column(name: 'event_type', type: Types::STRING, length: self::MAX_EVENT_TYPE_LENGTH, nullable: true)]
    #[Assert\Length(max: self::MAX_EVENT_TYPE_LENGTH)]
    #[ApiProperty(description: 'The event type (CloudEvents `type` as the adapter reports it) the route matches exactly; null or empty matches any type.')]
    #[Groups([self::GROUP_READ, self::GROUP_WRITE])]
    #[Gedmo\Versioned]
    private ?string $eventType = null;

    /** @var array<string, string|int|bool> */
    #[ORM\Column(type: Types::JSON)]
    #[ApiProperty(
        description: self::FILTERS_DESCRIPTION,
        schema: ['type' => 'object', 'additionalProperties' => ['type' => ['string', 'integer', 'boolean']], 'description' => self::FILTERS_DESCRIPTION],
    )]
    #[Groups([self::GROUP_READ, self::GROUP_WRITE])]
    #[Gedmo\Versioned]
    private array $filters = [];

    #[ORM\Column(name: 'process_definition_key', type: Types::STRING, length: self::MAX_REFERENCE_LENGTH)]
    #[Assert\NotBlank]
    #[Assert\Length(max: self::MAX_REFERENCE_LENGTH)]
    #[ApiProperty(description: 'Key of the process definition started for a matching event.')]
    #[Groups([self::GROUP_READ, self::GROUP_WRITE])]
    #[Gedmo\Versioned]
    private string $processDefinitionKey = '';

    /** @var array<string, string|int|bool> */
    #[ORM\Column(type: Types::JSON)]
    #[ApiProperty(
        description: self::VARIABLES_DESCRIPTION,
        schema: ['type' => 'object', 'additionalProperties' => ['type' => ['string', 'integer', 'boolean']], 'description' => self::VARIABLES_DESCRIPTION],
    )]
    #[Groups([self::GROUP_READ, self::GROUP_WRITE])]
    #[Gedmo\Versioned]
    private array $variables = [];

    #[ORM\Column(type: Types::STRING, length: self::MAX_REFERENCE_LENGTH, nullable: true)]
    #[Assert\Length(max: self::MAX_REFERENCE_LENGTH)]
    #[ApiProperty(description: 'Optional agent the process uses, as id or IRI; null or empty for none.')]
    #[Groups([self::GROUP_READ, self::GROUP_WRITE])]
    #[Gedmo\Versioned]
    private ?string $agent = null;

    #[ORM\Column(type: Types::INTEGER, options: ['default' => 0])]
    #[Assert\Range(min: -self::MAX_PRIORITY, max: self::MAX_PRIORITY)]
    #[ApiProperty(description: 'Order among the routes of the endpoint: lower is tried first; ties go by creation time. Default 0.')]
    #[Groups([self::GROUP_READ, self::GROUP_WRITE])]
    #[Gedmo\Versioned]
    private int $priority = 0;

    #[ORM\Column(type: Types::BOOLEAN, options: ['default' => true])]
    #[ApiProperty(description: 'An inactive route never matches.')]
    #[Groups([self::GROUP_READ, self::GROUP_WRITE])]
    #[Gedmo\Versioned]
    private bool $active = true;

    #[ORM\Column(name: 'created_at', type: Types::DATETIMETZ_IMMUTABLE)]
    #[ApiProperty(writable: false)]
    #[Groups([self::GROUP_READ])]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column(name: 'updated_at', type: Types::DATETIMETZ_IMMUTABLE)]
    #[ApiProperty(writable: false)]
    #[Groups([self::GROUP_READ])]
    private \DateTimeImmutable $updatedAt;

    public function __construct()
    {
        $this->id = Uuid::v4();
        $this->createdAt = new \DateTimeImmutable();
        $this->updatedAt = new \DateTimeImmutable();
    }

    #[ORM\PreUpdate]
    public function onPreUpdate(): void
    {
        $this->updatedAt = new \DateTimeImmutable();
    }

    /**
     * Filters: lower snake_case attribute names with string, integer or
     * boolean values. Variables: names of letters, digits and underscores
     * (not starting with a digit) with string, integer or boolean values.
     */
    #[Assert\Callback]
    public function validateMaps(ExecutionContextInterface $context): void
    {
        self::validateMap($context, 'filters', $this->filters, static fn (string $name): bool => \strlen($name) <= FilterAttributes::MAX_NAME_LENGTH && 1 === preg_match(FilterAttributes::NAME_PATTERN, $name), 'A filter name is a lower snake_case attribute name of at most '.FilterAttributes::MAX_NAME_LENGTH.' characters.');
        self::validateMap($context, 'variables', $this->variables, static fn (string $name): bool => \strlen($name) <= self::MAX_VARIABLE_NAME_LENGTH && 1 === preg_match(self::VARIABLE_NAME_PATTERN, $name), 'A variable name consists of at most '.self::MAX_VARIABLE_NAME_LENGTH.' letters, digits and underscores and does not start with a digit.');
    }

    public function getId(): Uuid
    {
        return $this->id;
    }

    public function getEndpoint(): ?WebhookEndpoint
    {
        return $this->endpoint;
    }

    public function setEndpoint(?WebhookEndpoint $endpoint): self
    {
        $this->endpoint = $endpoint;

        return $this;
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function setName(string $name): self
    {
        $this->name = $name;

        return $this;
    }

    /** The event type the route matches; null matches any. */
    public function getEventType(): ?string
    {
        return $this->eventType;
    }

    /** An empty string is null (any event type). */
    public function setEventType(?string $eventType): self
    {
        $this->eventType = '' === $eventType ? null : $eventType;

        return $this;
    }

    /**
     * @return array<string, string|int|bool> required value by adapter attribute name
     */
    public function getFilters(): array
    {
        return $this->filters;
    }

    /**
     * Stored as sent, the validator reports invalid entries. An equal map
     * (same entries in any order) keeps the stored one, so an unchanged
     * route is not rewritten.
     *
     * @param array<mixed> $filters
     */
    public function setFilters(array $filters): self
    {
        if (!self::sameMap($this->filters, $filters)) {
            /** @var array<string, string|int|bool> $filters */
            $this->filters = $filters;
        }

        return $this;
    }

    public function getProcessDefinitionKey(): string
    {
        return $this->processDefinitionKey;
    }

    public function setProcessDefinitionKey(string $processDefinitionKey): self
    {
        $this->processDefinitionKey = $processDefinitionKey;

        return $this;
    }

    /**
     * @return array<string, string|int|bool> value by process variable name
     */
    public function getVariables(): array
    {
        return $this->variables;
    }

    /**
     * Stored as sent, the validator reports invalid entries. An equal map
     * (same entries in any order) keeps the stored one.
     *
     * @param array<mixed> $variables
     */
    public function setVariables(array $variables): self
    {
        if (!self::sameMap($this->variables, $variables)) {
            /** @var array<string, string|int|bool> $variables */
            $this->variables = $variables;
        }

        return $this;
    }

    public function getAgent(): ?string
    {
        return $this->agent;
    }

    /** An empty string is null (no agent). */
    public function setAgent(?string $agent): self
    {
        $this->agent = '' === $agent ? null : $agent;

        return $this;
    }

    public function getPriority(): int
    {
        return $this->priority;
    }

    public function setPriority(int $priority): self
    {
        $this->priority = $priority;

        return $this;
    }

    public function isActive(): bool
    {
        return $this->active;
    }

    public function setActive(bool $active): self
    {
        $this->active = $active;

        return $this;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function getUpdatedAt(): \DateTimeImmutable
    {
        return $this->updatedAt;
    }

    /**
     * Whether both maps hold the same keys with identical values (strict:
     * `"1"` and `1` differ), in any order.
     *
     * @param array<mixed> $stored
     * @param array<mixed> $new
     */
    private static function sameMap(array $stored, array $new): bool
    {
        if (\count($stored) !== \count($new)) {
            return false;
        }
        foreach ($new as $key => $value) {
            if (!\array_key_exists($key, $stored) || $stored[$key] !== $value) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param array<mixed>             $map
     * @param \Closure(string): bool $validName
     */
    private static function validateMap(ExecutionContextInterface $context, string $path, array $map, \Closure $validName, string $nameMessage): void
    {
        if (\count($map) > self::MAX_ENTRIES) {
            $context->buildViolation(\sprintf('At most %d entries are allowed.', self::MAX_ENTRIES))->atPath($path)->addViolation();
        }
        foreach ($map as $name => $value) {
            // A JSON list decodes to integer keys: not a map of names.
            if (!\is_string($name) || !$validName($name)) {
                $context->buildViolation($nameMessage)->atPath($path)->addViolation();

                continue;
            }
            if (null === AttributeKind::of($value)) {
                $context->buildViolation(\sprintf('The value of "%s" must be a string, an integer or a boolean.', $name))->atPath($path.'['.$name.']')->addViolation();
            } elseif (\is_string($value) && mb_strlen($value) > self::MAX_VALUE_LENGTH) {
                $context->buildViolation(\sprintf('The value of "%s" is longer than %d characters.', $name, self::MAX_VALUE_LENGTH))->atPath($path.'['.$name.']')->addViolation();
            }
        }
    }
}

// - revised 2026-12-03 (admin API: resource, groups, descriptions, filter check against the adapter)
