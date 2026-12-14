<?php

// file generated with AI assistance: Claude Code - 2026-11-27 21:41:27 UTC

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
use ApiPlatform\Metadata\McpTool;
use ApiPlatform\Metadata\Patch;
use ApiPlatform\Metadata\Post;
use ApiPlatform\OpenApi\Model\Operation as OpenApiOperation;
use Dmstr\ApiConfiguration\Entity\ApiConfiguration;
use Dmstr\Webhook\Mcp\Input\EndpointGetInput;
use Dmstr\Webhook\Mcp\Input\EndpointListInput;
use Dmstr\Webhook\Mcp\Output\EndpointList;
use Dmstr\Webhook\Mcp\Output\EndpointView;
use Dmstr\Webhook\Mcp\ReadOnlyToolProcessor;
use Dmstr\Webhook\Mcp\WebhookEndpointToolProvider;
use Dmstr\Webhook\Mcp\WebhookMcpTools;
use Dmstr\Webhook\Model\EndpointMode;
use Dmstr\Webhook\OpenApi\OpenApiTag;
use Dmstr\Webhook\Security\WebhookPermissions;
use Dmstr\Webhook\State\WebhookEndpointProcessor;
use Dmstr\Webhook\Validator\EnabledSourceType;
use Dmstr\Webhook\Validator\IpAllowlist;
use Dmstr\Webhook\Validator\WebhookSecret;
use Dmstr\Webhook\WebhookBundle;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Gedmo\Mapping\Annotation as Gedmo;
use Symfony\Bridge\Doctrine\Validator\Constraints\UniqueEntity;
use Symfony\Component\Serializer\Attribute\Groups;
use Symfony\Component\TypeInfo\Type\BuiltinType;
use Symfony\Component\TypeInfo\Type\NullableType;
use Symfony\Component\TypeInfo\TypeIdentifier;
use Symfony\Component\Uid\Uuid;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * A webhook endpoint: the URL `/webhook/{slug}` of one source configuration.
 *
 * - slug, sourceType: the URL segment and the adapter that parses and
 *   verifies deliveries (an enabled source of `dmstr_webhook.adapters`).
 * - mode: `process` or `handler` ({@see EndpointMode}); required when the
 *   endpoint is created, there is no default.
 * - secret: write-only. Stored encrypted (`secretCiphertext`, never audited)
 *   and read as the mask `********` in every response. On update an omitted
 *   secret or the mask keeps the stored value, a new value replaces it and
 *   stamps `secretChangedAt` (audited, so every rotation is in the audit log
 *   with its actor), and `null` is rejected with 422: an endpoint always has
 *   a secret; deactivate it with `active: false` instead.
 * - active: an inactive endpoint answers 404 like an unknown one.
 * - actorId, actorHandle: the endpoint's own identity in the source (loop
 *   protection and mention trigger of the adapter).
 * - allowedActorIds, actorRateLimit: the actors that may trigger a run and
 *   their events per hour, applied by the intake in the mode `process`
 *   ({@see \Dmstr\Webhook\Intake\EventFilter},
 *   {@see \Dmstr\Webhook\Intake\ActorRateLimiter}); an empty allowlist
 *   allows nobody.
 * - ipAllowlist: sender addresses and CIDR ranges (IPv4, IPv6); a non-empty
 *   list rejects other senders with 403, an empty list filters nothing.
 * - flowableConnection, replyConnection: connections of
 *   dmstr/api-configuration-bundle (IRIs).
 * - classifierAgent: optional id or IRI of an agent, a plain string (no
 *   association to another bundle's entity).
 * - classifierRateLimit: classifier runs per hour for this endpoint.
 * - bodyCap, rateLimit: the endpoint's request body cap in bytes (at most
 *   1 MiB) and deliveries per minute; null takes the bundle defaults
 *   (`dmstr_webhook.body_cap`, `dmstr_webhook.rate_limit`).
 *
 * All operations require the permission `webhook:endpoint:manage`. Every
 * configuration field is audited (Gedmo loggable); the secret and its
 * ciphertext never are.
 *
 * Two read-only MCP tools ({@see WebhookMcpTools}), declared in `mcp`, not
 * as HTTP operations, and served only by an MCP server of the application:
 * `webhook_endpoint_list` (the filters of the list, at most
 * {@see WebhookMcpTools::ENDPOINT_LIST_CAP} endpoints per page) and
 * `webhook_endpoint_get`. Both need `webhook:mcp:read` only, read through
 * {@see WebhookEndpointToolProvider}, write nothing
 * ({@see ReadOnlyToolProcessor}) and never return the secret (not even the
 * mask), `ipAllowlist`, `allowedActorIds` or an embedded connection.
 */
#[ORM\Entity]
#[ORM\Table(name: self::TABLE)]
#[ORM\UniqueConstraint(name: 'uniq_webhook_endpoint_slug', columns: ['slug'])]
#[ORM\HasLifecycleCallbacks]
#[Gedmo\Loggable]
#[UniqueEntity(fields: ['slug'], message: 'Another webhook endpoint already uses this slug.')]
#[ApiResource(
    operations: [
        new GetCollection(),
        new Get(),
        new Post(status: 201, processor: WebhookEndpointProcessor::class),
        new Patch(processor: WebhookEndpointProcessor::class),
        new Delete(),
    ],
    mcp: [
        WebhookMcpTools::ENDPOINT_LIST => new McpTool(
            name: WebhookMcpTools::ENDPOINT_LIST,
            title: 'List webhook endpoints',
            description: 'List the webhook endpoints, sorted by slug, at most 15 per page; filter by slug and sourceType (each exact) and active, and pass page for the next page (hasMore tells whether there is one). Each endpoint has its id, slug, source type, mode, active flag, own actor id and handle, limits, classifier agent and the ids of its two connections; never the secret, the IP allowlist or the allowed actor ids. Read-only.',
            annotations: WebhookMcpTools::ANNOTATIONS,
            inputFormats: WebhookMcpTools::FORMATS,
            outputFormats: WebhookMcpTools::FORMATS,
            normalizationContext: ['groups' => [WebhookMcpTools::GROUP_OUTPUT], 'skip_null_values' => false],
            denormalizationContext: ['groups' => [WebhookMcpTools::GROUP_INPUT]],
            security: "is_granted('".WebhookPermissions::MCP_READ."')",
            input: EndpointListInput::class,
            output: EndpointList::class,
            provider: WebhookEndpointToolProvider::class,
            processor: ReadOnlyToolProcessor::class,
        ),
        WebhookMcpTools::ENDPOINT_GET => new McpTool(
            name: WebhookMcpTools::ENDPOINT_GET,
            title: 'Show a webhook endpoint',
            description: 'Show one webhook endpoint by its id (from webhook_endpoint_list), with the fields of the list; never the secret, the IP allowlist or the allowed actor ids. Its events are listed by webhook_event_list with this id as endpoint. Read-only.',
            annotations: WebhookMcpTools::ANNOTATIONS,
            inputFormats: WebhookMcpTools::FORMATS,
            outputFormats: WebhookMcpTools::FORMATS,
            normalizationContext: ['groups' => [WebhookMcpTools::GROUP_OUTPUT], 'skip_null_values' => false],
            denormalizationContext: ['groups' => [WebhookMcpTools::GROUP_INPUT]],
            security: "is_granted('".WebhookPermissions::MCP_READ."')",
            input: EndpointGetInput::class,
            output: EndpointView::class,
            provider: WebhookEndpointToolProvider::class,
            processor: ReadOnlyToolProcessor::class,
        ),
    ],
    routePrefix: '/admin',
    description: <<<'MD'
        A webhook endpoint receives the deliveries of one source under its own URL `/webhook/<slug>`.

        Each endpoint names its source type (the adapter that verifies and parses a delivery) and its mode (`process` or `handler`, required on create), holds the secret the source authenticates with (write-only, always shown as `********`), an optional allowlist of sender addresses, its limits, and the connections later processing uses. An inactive endpoint answers 404.

        Related: every accepted delivery becomes a **WebhookEvent**.
        MD,
    normalizationContext: ['groups' => [self::GROUP_READ]],
    denormalizationContext: ['groups' => [self::GROUP_WRITE]],
    security: "is_granted('".WebhookPermissions::ENDPOINT_MANAGE."')",
    order: ['slug' => 'ASC'],
    paginationEnabled: true,
    paginationItemsPerPage: 30,
    openapi: new OpenApiOperation(tags: [OpenApiTag::WEBHOOKS]),
)]
#[ApiFilter(SearchFilter::class, properties: ['slug' => 'exact', 'sourceType' => 'exact'])]
#[ApiFilter(BooleanFilter::class, properties: ['active'])]
class WebhookEndpoint
{
    public const string TABLE = 'webhook_endpoint';
    public const string GROUP_READ = 'webhook_endpoint:read';
    public const string GROUP_WRITE = 'webhook_endpoint:write';

    /** What every response shows for a stored secret, and what a form sends back to keep it. */
    public const string MASK = '********';
    private const string MODE_DESCRIPTION = 'Required on create, no default. `process`: the allowlist, the rate limit per actor, the confidentiality and noise filters and the routing decide what happens with an event. `handler`: every new event goes once to the delivery handlers of the application, which set its final status.';
    private const string SECRET_DESCRIPTION = 'Secret the source authenticates with (header token, secret path segment, or Standard Webhooks signing secret). Write-only: every response shows `********`. Omit it or send `********` to keep the stored secret; a new value rotates it; `null` is rejected (422). Format: at least 32 characters from A-Z, a-z, 0-9, `_`, `-`, or `whsec_` plus base64 (Standard Webhooks).';

    public const int MAX_SLUG_LENGTH = 100;
    public const int MAX_SOURCE_TYPE_LENGTH = 50;
    public const int MAX_MODE_LENGTH = 20;
    public const int MAX_ACTOR_LENGTH = 190;
    public const int MAX_REFERENCE_LENGTH = 255;
    public const string SLUG_PATTERN = '/^[a-z0-9]+(?:-[a-z0-9]+)*\z/';
    public const string SOURCE_TYPE_PATTERN = '/^[a-z][a-z0-9_]*\z/';
    public const int DEFAULT_ACTOR_RATE_LIMIT = 20;
    public const int DEFAULT_CLASSIFIER_RATE_LIMIT = 20;
    public const int MAX_RATE_LIMIT = 10000;

    private const array CONNECTION_PICKER = ['format' => 'iri-reference', 'x-label-property' => 'name', 'x-search-property' => 'name', 'x-collection' => '/api/admin/api_configurations'];

    #[ORM\Id]
    #[ORM\Column(type: 'uuid')]
    #[ApiProperty(identifier: true, writable: false)]
    #[Groups([self::GROUP_READ])]
    private Uuid $id;

    #[ORM\Column(type: Types::STRING, length: self::MAX_SLUG_LENGTH)]
    #[Assert\NotBlank]
    #[Assert\Length(max: self::MAX_SLUG_LENGTH)]
    #[Assert\Regex(pattern: self::SLUG_PATTERN, message: 'The slug may only contain lowercase letters, digits and single dashes between them.')]
    #[ApiProperty(description: 'URL segment of the endpoint, `/webhook/<slug>`: lowercase letters, digits and dashes; unique.')]
    #[Groups([self::GROUP_READ, self::GROUP_WRITE])]
    #[Gedmo\Versioned]
    private string $slug = '';

    #[ORM\Column(name: 'source_type', type: Types::STRING, length: self::MAX_SOURCE_TYPE_LENGTH)]
    #[Assert\NotBlank]
    #[Assert\Length(max: self::MAX_SOURCE_TYPE_LENGTH)]
    #[Assert\Regex(pattern: self::SOURCE_TYPE_PATTERN, message: 'The source type may only contain lowercase letters, digits and underscores.')]
    #[EnabledSourceType]
    #[ApiProperty(description: 'Source adapter that verifies and parses deliveries, e.g. `passthrough`; it must be enabled in the bundle configuration.')]
    #[Groups([self::GROUP_READ, self::GROUP_WRITE])]
    #[Gedmo\Versioned]
    private string $sourceType = WebhookBundle::DEFAULT_ADAPTER;

    /**
     * `process` or `handler` ({@see EndpointMode}). A string rather than the
     * enum, so an unknown value is a validation error (422) and not a
     * denormalization error; null only on a new endpoint that has not been
     * given a mode yet, which validation rejects.
     *
     * `nativeType` declares the PHP type `?string` to API Platform: the
     * column is NOT NULL, so the Doctrine type extractor (asked before
     * reflection) reports a non-nullable string, and the serializer would
     * reject `"mode": null` with 400 instead of letting validation answer
     * 422 at `mode`.
     */
    #[ORM\Column(type: Types::STRING, length: self::MAX_MODE_LENGTH)]
    #[Assert\NotNull(message: 'Choose the mode of the endpoint: process or handler.')]
    #[Assert\Choice(callback: [EndpointMode::class, 'values'], message: 'The mode must be process or handler.')]
    #[ApiProperty(
        description: self::MODE_DESCRIPTION,
        required: true,
        nativeType: new NullableType(new BuiltinType(TypeIdentifier::STRING)),
        schema: ['type' => 'string', 'enum' => [EndpointMode::Process->value, EndpointMode::Handler->value], 'description' => self::MODE_DESCRIPTION],
    )]
    #[Groups([self::GROUP_READ, self::GROUP_WRITE])]
    #[Gedmo\Versioned]
    private ?string $mode = null;

    /**
     * The new plain secret sent through the API or the console, until
     * {@see \Dmstr\Webhook\Secret\WebhookEndpointSecrets::storeNewSecret()}
     * encrypts it; not mapped. Read through {@see getSecret()} as the mask.
     */
    #[WebhookSecret]
    #[ApiProperty(
        description: self::SECRET_DESCRIPTION,
        // No minLength: the mask the form sends back is shorter than a secret.
        schema: ['type' => ['string', 'null'], 'format' => 'password', 'maxLength' => 512, 'description' => self::SECRET_DESCRIPTION],
    )]
    #[Groups([self::GROUP_READ, self::GROUP_WRITE])]
    private ?string $secret = null;

    /** Whether `null` was sent for the secret (rejected by {@see WebhookSecret}). */
    private bool $secretRemovalRequested = false;

    /** The secret, encrypted with `CREDENTIALS_ENCRYPTION_KEY`; never audited, never serialized. */
    #[ORM\Column(name: 'secret_ciphertext', type: Types::TEXT, nullable: true)]
    private ?string $secretCiphertext = null;

    /** When the secret was last set; its audit entries record every rotation with its actor. */
    #[ORM\Column(name: 'secret_changed_at', type: Types::DATETIMETZ_IMMUTABLE, nullable: true)]
    #[ApiProperty(description: 'When the secret was last set or rotated.', writable: false)]
    #[Groups([self::GROUP_READ])]
    #[Gedmo\Versioned]
    private ?\DateTimeImmutable $secretChangedAt = null;

    #[ORM\Column(type: Types::BOOLEAN, options: ['default' => true])]
    #[ApiProperty(description: 'An inactive endpoint answers 404 like an unknown one.')]
    #[Groups([self::GROUP_READ, self::GROUP_WRITE])]
    #[Gedmo\Versioned]
    private bool $active = true;

    #[ORM\Column(name: 'actor_id', type: Types::STRING, length: self::MAX_ACTOR_LENGTH, nullable: true)]
    #[Assert\Length(max: self::MAX_ACTOR_LENGTH)]
    #[ApiProperty(description: 'The endpoint\'s own actor id in the source (e.g. the GitLab user id of the bot); deliveries it caused are not answered.')]
    #[Groups([self::GROUP_READ, self::GROUP_WRITE])]
    #[Gedmo\Versioned]
    private ?string $actorId = null;

    #[ORM\Column(name: 'actor_handle', type: Types::STRING, length: self::MAX_ACTOR_LENGTH, nullable: true)]
    #[Assert\Length(max: self::MAX_ACTOR_LENGTH)]
    #[ApiProperty(description: 'The endpoint\'s own handle in the source (e.g. the GitLab username of the bot, mentioned to trigger a run).')]
    #[Groups([self::GROUP_READ, self::GROUP_WRITE])]
    #[Gedmo\Versioned]
    private ?string $actorHandle = null;

    /** @var list<string> */
    #[ORM\Column(name: 'allowed_actor_ids', type: Types::JSON)]
    #[Assert\Count(max: 1000)]
    #[Assert\All([new Assert\Type('string'), new Assert\NotBlank(), new Assert\Length(max: self::MAX_ACTOR_LENGTH)])]
    #[ApiProperty(description: 'Actor ids in the source (strings, e.g. GitLab user ids, never usernames) that may trigger a run.', schema: ['type' => 'array', 'items' => ['type' => 'string', 'minLength' => 1, 'maxLength' => self::MAX_ACTOR_LENGTH]])]
    #[Groups([self::GROUP_READ, self::GROUP_WRITE])]
    #[Gedmo\Versioned]
    private array $allowedActorIds = [];

    #[ORM\Column(name: 'actor_rate_limit', type: Types::INTEGER, options: ['default' => self::DEFAULT_ACTOR_RATE_LIMIT])]
    #[Assert\Range(min: 1, max: self::MAX_RATE_LIMIT)]
    #[ApiProperty(description: 'Runs per actor and hour.')]
    #[Groups([self::GROUP_READ, self::GROUP_WRITE])]
    #[Gedmo\Versioned]
    private int $actorRateLimit = self::DEFAULT_ACTOR_RATE_LIMIT;

    /** @var list<string> */
    #[ORM\Column(name: 'ip_allowlist', type: Types::JSON)]
    #[IpAllowlist]
    #[ApiProperty(description: 'Sender addresses or CIDR ranges (IPv4 or IPv6), e.g. `192.0.2.10`, `192.0.2.0/24`, `2001:db8::/32`. A non-empty list rejects other senders with 403; an empty list filters nothing.', schema: ['type' => 'array', 'items' => ['type' => 'string']])]
    #[Groups([self::GROUP_READ, self::GROUP_WRITE])]
    #[Gedmo\Versioned]
    private array $ipAllowlist = [];

    #[ORM\ManyToOne(targetEntity: ApiConfiguration::class)]
    #[ORM\JoinColumn(name: 'flowable_connection_id', referencedColumnName: 'id', nullable: true, onDelete: 'SET NULL')]
    #[ApiProperty(description: 'The connection the processes of this endpoint run on (IRI).', openapiContext: self::CONNECTION_PICKER)]
    #[Groups([self::GROUP_READ, self::GROUP_WRITE])]
    #[Gedmo\Versioned]
    private ?ApiConfiguration $flowableConnection = null;

    #[ORM\ManyToOne(targetEntity: ApiConfiguration::class)]
    #[ORM\JoinColumn(name: 'reply_connection_id', referencedColumnName: 'id', nullable: true, onDelete: 'SET NULL')]
    #[ApiProperty(description: 'The connection answers are posted with (IRI).', openapiContext: self::CONNECTION_PICKER)]
    #[Groups([self::GROUP_READ, self::GROUP_WRITE])]
    #[Gedmo\Versioned]
    private ?ApiConfiguration $replyConnection = null;

    #[ORM\Column(name: 'classifier_agent', type: Types::STRING, length: self::MAX_REFERENCE_LENGTH, nullable: true)]
    #[Assert\Length(max: self::MAX_REFERENCE_LENGTH)]
    #[ApiProperty(description: 'Optional classifier agent, as id or IRI.')]
    #[Groups([self::GROUP_READ, self::GROUP_WRITE])]
    #[Gedmo\Versioned]
    private ?string $classifierAgent = null;

    #[ORM\Column(name: 'classifier_rate_limit', type: Types::INTEGER, options: ['default' => self::DEFAULT_CLASSIFIER_RATE_LIMIT])]
    #[Assert\Range(min: 1, max: self::MAX_RATE_LIMIT)]
    #[ApiProperty(description: 'Classifier runs per hour for this endpoint.')]
    #[Groups([self::GROUP_READ, self::GROUP_WRITE])]
    #[Gedmo\Versioned]
    private int $classifierRateLimit = self::DEFAULT_CLASSIFIER_RATE_LIMIT;

    #[ORM\Column(name: 'body_cap', type: Types::INTEGER, nullable: true)]
    #[Assert\Range(min: 1, max: WebhookBundle::MAX_BODY_CAP)]
    #[ApiProperty(description: 'Maximum request body in bytes, at most 1048576 (1 MiB, the limit of the reverse proxy); null takes the bundle default.')]
    #[Groups([self::GROUP_READ, self::GROUP_WRITE])]
    #[Gedmo\Versioned]
    private ?int $bodyCap = null;

    #[ORM\Column(name: 'rate_limit', type: Types::INTEGER, nullable: true)]
    #[Assert\Range(min: 1, max: self::MAX_RATE_LIMIT)]
    #[ApiProperty(description: 'Deliveries per minute; null takes the bundle default.')]
    #[Groups([self::GROUP_READ, self::GROUP_WRITE])]
    #[Gedmo\Versioned]
    private ?int $rateLimit = null;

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

    public function getId(): Uuid
    {
        return $this->id;
    }

    public function getSlug(): string
    {
        return $this->slug;
    }

    public function setSlug(string $slug): self
    {
        $this->slug = $slug;

        return $this;
    }

    public function getSourceType(): string
    {
        return $this->sourceType;
    }

    public function setSourceType(string $sourceType): self
    {
        $this->sourceType = $sourceType;

        return $this;
    }

    /** `process`, `handler`, or null on a new endpoint without a mode yet. */
    public function getMode(): ?string
    {
        return $this->mode;
    }

    /** Stored as sent; the validator rejects null and unknown values. */
    public function setMode(?string $mode): self
    {
        $this->mode = $mode;

        return $this;
    }

    public function isProcessMode(): bool
    {
        return EndpointMode::Process->value === $this->mode;
    }

    public function isHandlerMode(): bool
    {
        return EndpointMode::Handler->value === $this->mode;
    }

    /** The mask when a secret is stored or pending, otherwise null; never the secret. */
    public function getSecret(): ?string
    {
        return $this->hasSecret() || null !== $this->secret ? self::MASK : null;
    }

    /**
     * A new plain secret. The mask keeps the stored secret, `null` requests
     * its removal (rejected by validation).
     */
    public function setSecret(?string $secret): self
    {
        if (null === $secret) {
            $this->secret = null;
            $this->secretRemovalRequested = true;

            return $this;
        }

        $this->secretRemovalRequested = false;
        if (self::MASK !== $secret) {
            $this->secret = $secret;
        }

        return $this;
    }

    /** The pending plain secret, for validation only. */
    public function peekNewSecret(): ?string
    {
        return $this->secret;
    }

    /** Hands the pending plain secret to the encryption and forgets it. */
    public function takeNewSecret(): ?string
    {
        $secret = $this->secret;
        $this->secret = null;

        return $secret;
    }

    public function isSecretRemovalRequested(): bool
    {
        return $this->secretRemovalRequested;
    }

    public function hasSecret(): bool
    {
        return null !== $this->secretCiphertext;
    }

    public function getSecretCiphertext(): ?string
    {
        return $this->secretCiphertext;
    }

    /** Stores a newly encrypted secret; the rotation time is set with it, so the two cannot drift. */
    public function replaceSecretCiphertext(string $ciphertext, \DateTimeImmutable $changedAt): self
    {
        $this->secretCiphertext = $ciphertext;
        $this->secretChangedAt = $changedAt;

        return $this;
    }

    public function getSecretChangedAt(): ?\DateTimeImmutable
    {
        return $this->secretChangedAt;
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

    public function getActorId(): ?string
    {
        return $this->actorId;
    }

    public function setActorId(?string $actorId): self
    {
        $this->actorId = '' === $actorId ? null : $actorId;

        return $this;
    }

    public function getActorHandle(): ?string
    {
        return $this->actorHandle;
    }

    public function setActorHandle(?string $actorHandle): self
    {
        $this->actorHandle = '' === $actorHandle ? null : $actorHandle;

        return $this;
    }

    /**
     * @return list<string>
     */
    public function getAllowedActorIds(): array
    {
        return $this->allowedActorIds;
    }

    /**
     * Stored as sent; the validator reports entries that are not strings.
     *
     * @param array<mixed> $allowedActorIds
     */
    public function setAllowedActorIds(array $allowedActorIds): self
    {
        /** @var list<string> $list */
        $list = array_values($allowedActorIds);
        $this->allowedActorIds = $list;

        return $this;
    }

    public function getActorRateLimit(): int
    {
        return $this->actorRateLimit;
    }

    public function setActorRateLimit(int $actorRateLimit): self
    {
        $this->actorRateLimit = $actorRateLimit;

        return $this;
    }

    /**
     * @return list<string>
     */
    public function getIpAllowlist(): array
    {
        return $this->ipAllowlist;
    }

    /**
     * Stored as sent; the validator reports invalid entries.
     *
     * @param array<mixed> $ipAllowlist
     */
    public function setIpAllowlist(array $ipAllowlist): self
    {
        /** @var list<string> $list */
        $list = array_values($ipAllowlist);
        $this->ipAllowlist = $list;

        return $this;
    }

    public function getFlowableConnection(): ?ApiConfiguration
    {
        return $this->flowableConnection;
    }

    public function setFlowableConnection(?ApiConfiguration $flowableConnection): self
    {
        $this->flowableConnection = $flowableConnection;

        return $this;
    }

    public function getReplyConnection(): ?ApiConfiguration
    {
        return $this->replyConnection;
    }

    public function setReplyConnection(?ApiConfiguration $replyConnection): self
    {
        $this->replyConnection = $replyConnection;

        return $this;
    }

    public function getClassifierAgent(): ?string
    {
        return $this->classifierAgent;
    }

    public function setClassifierAgent(?string $classifierAgent): self
    {
        $this->classifierAgent = '' === $classifierAgent ? null : $classifierAgent;

        return $this;
    }

    public function getClassifierRateLimit(): int
    {
        return $this->classifierRateLimit;
    }

    public function setClassifierRateLimit(int $classifierRateLimit): self
    {
        $this->classifierRateLimit = $classifierRateLimit;

        return $this;
    }

    public function getBodyCap(): ?int
    {
        return $this->bodyCap;
    }

    public function setBodyCap(?int $bodyCap): self
    {
        $this->bodyCap = $bodyCap;

        return $this;
    }

    /** The cap that applies: the endpoint's own, or $default (the bundle default), never above 1 MiB. */
    public function effectiveBodyCap(int $default): int
    {
        return min($this->bodyCap ?? $default, WebhookBundle::MAX_BODY_CAP);
    }

    public function getRateLimit(): ?int
    {
        return $this->rateLimit;
    }

    public function setRateLimit(?int $rateLimit): self
    {
        $this->rateLimit = $rateLimit;

        return $this;
    }

    /** Deliveries per minute that apply: the endpoint's own, or $default (the bundle default). */
    public function effectiveRateLimit(int $default): int
    {
        return $this->rateLimit ?? $default;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function getUpdatedAt(): \DateTimeImmutable
    {
        return $this->updatedAt;
    }
}

// - revised 2026-12-03 (mode: process or handler, required on create)
// - revised 2026-12-03 (mode declared ?string to API Platform: null reaches validation)
// - revised 2026-12-03 (docblock: allowlist and rate limit per actor applied in the mode process)
// - revised 2026-12-08 (classifier rate limit per hour)
