<?php

// file generated with AI assistance: Claude Code - 2026-12-03 18:24:37 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\Entity;

use Dmstr\Webhook\Model\AttributeKind;
use Dmstr\Webhook\Model\FilterAttributes;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Gedmo\Mapping\Annotation as Gedmo;
use Symfony\Bridge\Doctrine\Validator\Constraints\UniqueEntity;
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
 *   endpoint's adapter is checked where routes are written.
 * - processDefinitionKey, variables, agent: the process to start, its
 *   variables (name => string, integer or boolean) and the optional agent.
 * - priority: lower runs first; ties are ordered by `createdAt`, then id.
 * - active: an inactive route never matches.
 *
 * The id of the matching route is stored on the event
 * ({@see WebhookEvent::getRoute()}) as a string, without a foreign key.
 * Every field is audited (Gedmo loggable), like the endpoint.
 */
#[ORM\Entity]
#[ORM\Table(name: self::TABLE)]
#[ORM\UniqueConstraint(name: self::UNIQUE_NAME_INDEX, columns: ['endpoint_id', 'name'])]
#[ORM\HasLifecycleCallbacks]
#[Gedmo\Loggable]
#[UniqueEntity(fields: ['endpoint', 'name'], message: 'The endpoint already has a route with this name.', errorPath: 'name')]
class WebhookRoute
{
    public const string TABLE = 'webhook_route';
    public const string UNIQUE_NAME_INDEX = 'uniq_webhook_route_endpoint_name';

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
    private Uuid $id;

    #[ORM\ManyToOne(targetEntity: WebhookEndpoint::class)]
    #[ORM\JoinColumn(name: 'endpoint_id', referencedColumnName: 'id', nullable: false, onDelete: 'CASCADE')]
    #[Assert\NotNull(message: 'A route belongs to an endpoint.')]
    #[Gedmo\Versioned]
    private ?WebhookEndpoint $endpoint = null;

    #[ORM\Column(type: Types::STRING, length: self::MAX_NAME_LENGTH)]
    #[Assert\NotBlank]
    #[Assert\Length(max: self::MAX_NAME_LENGTH)]
    #[Gedmo\Versioned]
    private string $name = '';

    #[ORM\Column(name: 'event_type', type: Types::STRING, length: self::MAX_EVENT_TYPE_LENGTH, nullable: true)]
    #[Assert\Length(max: self::MAX_EVENT_TYPE_LENGTH)]
    #[Gedmo\Versioned]
    private ?string $eventType = null;

    /** @var array<string, string|int|bool> */
    #[ORM\Column(type: Types::JSON)]
    #[Gedmo\Versioned]
    private array $filters = [];

    #[ORM\Column(name: 'process_definition_key', type: Types::STRING, length: self::MAX_REFERENCE_LENGTH)]
    #[Assert\NotBlank]
    #[Assert\Length(max: self::MAX_REFERENCE_LENGTH)]
    #[Gedmo\Versioned]
    private string $processDefinitionKey = '';

    /** @var array<string, string|int|bool> */
    #[ORM\Column(type: Types::JSON)]
    #[Gedmo\Versioned]
    private array $variables = [];

    #[ORM\Column(type: Types::STRING, length: self::MAX_REFERENCE_LENGTH, nullable: true)]
    #[Assert\Length(max: self::MAX_REFERENCE_LENGTH)]
    #[Gedmo\Versioned]
    private ?string $agent = null;

    #[ORM\Column(type: Types::INTEGER, options: ['default' => 0])]
    #[Assert\Range(min: -self::MAX_PRIORITY, max: self::MAX_PRIORITY)]
    #[Gedmo\Versioned]
    private int $priority = 0;

    #[ORM\Column(type: Types::BOOLEAN, options: ['default' => true])]
    #[Gedmo\Versioned]
    private bool $active = true;

    #[ORM\Column(name: 'created_at', type: Types::DATETIMETZ_IMMUTABLE)]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column(name: 'updated_at', type: Types::DATETIMETZ_IMMUTABLE)]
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
