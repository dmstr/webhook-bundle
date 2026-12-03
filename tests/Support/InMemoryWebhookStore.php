<?php

// file generated with AI assistance: Claude Code - 2026-11-30 21:46:11 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\Tests\Support;

use Dmstr\ApiConfiguration\Entity\ApiConfiguration;
use Dmstr\ApiPlatformUtils\Service\CredentialEncryption;
use Dmstr\Webhook\Entity\WebhookEndpoint;
use Dmstr\Webhook\Entity\WebhookEvent;
use Dmstr\Webhook\Entity\WebhookRoute;
use Dmstr\Webhook\Model\EndpointMode;
use Dmstr\Webhook\Secret\WebhookEndpointSecrets;
use Dmstr\Webhook\Validator\EnabledSourceTypeValidator;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Driver\Exception as DriverException;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\EntityRepository;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Uid\Uuid;
use Symfony\Component\Validator\Constraint;
use Symfony\Component\Validator\ConstraintValidator;
use Symfony\Component\Validator\ConstraintValidatorFactory;
use Symfony\Component\Validator\ConstraintValidatorFactoryInterface;
use Symfony\Component\Validator\ConstraintValidatorInterface;
use Symfony\Component\Validator\Validation;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/**
 * Kernel- and database-free collaborators of the webhook console commands
 * and the intake: an entity manager stub over in-memory endpoints, events,
 * routes and connections (find, findOneBy, findBy, count, persist, remove,
 * flush, refresh), the real validator with the entity's constraints (only
 * `passthrough` enabled; `UniqueEntity` needs Doctrine and is a no-op here,
 * the database test covers it) and the real secret encryption with a random
 * key.
 *
 * The DBAL connection of the entity manager keeps the rows the intake
 * writes to `webhook_event` in {@see self::$rows} (by id, as inserted and
 * updated) and every write in {@see self::$writes}: `insert` throws a
 * unique violation for a known (endpoint, dedupe key) pair, compared
 * exactly as the unique index does; `update` changes the rows that match
 * every criterion (a conditional update) and returns their number.
 */
final class InMemoryWebhookStore
{
    /** @var array<string, WebhookEndpoint> by id */
    public array $endpoints = [];

    /** @var list<WebhookEvent> */
    public array $events = [];

    /** @var array<string, ApiConfiguration> by id */
    public array $connections = [];

    /** @var array<string, WebhookRoute> by id */
    public array $routes = [];

    /** @var array<string, array<string, mixed>> `webhook_event` rows written through DBAL, by id (RFC 4122) */
    public array $rows = [];

    /**
     * Every DBAL write in order: [operation, event id (RFC 4122), changed].
     *
     * @var list<array{string, string, bool}>
     */
    public array $writes = [];

    public int $flushes = 0;
    public int $refreshes = 0;

    /** @var list<object> */
    public array $removed = [];

    public readonly WebhookEndpointSecrets $secrets;
    public readonly ValidatorInterface $validator;

    public function __construct()
    {
        $this->secrets = new WebhookEndpointSecrets(new CredentialEncryption(random_bytes(\SODIUM_CRYPTO_SECRETBOX_KEYBYTES)));
        $this->validator = Validation::createValidatorBuilder()
            ->enableAttributeMapping()
            ->setConstraintValidatorFactory(new class implements ConstraintValidatorFactoryInterface {
                private ConstraintValidatorFactory $fallback;

                public function __construct()
                {
                    $this->fallback = new ConstraintValidatorFactory();
                }

                public function getInstance(Constraint $constraint): ConstraintValidatorInterface
                {
                    return match ($constraint->validatedBy()) {
                        'doctrine.orm.validator.unique' => new class extends ConstraintValidator {
                            public function validate(mixed $value, Constraint $constraint): void
                            {
                            }
                        },
                        EnabledSourceTypeValidator::class => new EnabledSourceTypeValidator(['passthrough']),
                        default => $this->fallback->getInstance($constraint),
                    };
                }
            })
            ->getValidator();
    }

    public function add(WebhookEndpoint $endpoint): WebhookEndpoint
    {
        $this->endpoints[(string) $endpoint->getId()] = $endpoint;

        return $endpoint;
    }

    /**
     * An endpoint stored as through a previous write: secret encrypted and
     * stamped; mode `handler` unless $mode says otherwise.
     */
    public function stored(string $slug, string $secret, ?\DateTimeImmutable $changedAt = null, EndpointMode $mode = EndpointMode::Handler): WebhookEndpoint
    {
        $endpoint = new WebhookEndpoint()->setSlug($slug)->setMode($mode->value)->setSecret($secret);
        $this->secrets->storeNewSecret($endpoint, $changedAt ?? new \DateTimeImmutable('2026-01-01 00:00:00'));

        return $this->add($endpoint);
    }

    /**
     * An active route of the endpoint; `createdAt` is now, so routes added
     * later sort later on equal priority.
     *
     * @param array<string, string|int|bool> $filters
     */
    public function route(WebhookEndpoint $endpoint, string $name, ?string $eventType = null, array $filters = [], int $priority = 0, bool $active = true): WebhookRoute
    {
        $route = new WebhookRoute()
            ->setEndpoint($endpoint)
            ->setName($name)
            ->setEventType($eventType)
            ->setFilters($filters)
            ->setProcessDefinitionKey('process-'.$name)
            ->setPriority($priority)
            ->setActive($active);

        return $this->routes[(string) $route->getId()] = $route;
    }

    /**
     * The `webhook_event` rows of the endpoint, in insert order.
     *
     * @return list<array<string, mixed>>
     */
    public function rowsOf(WebhookEndpoint $endpoint): array
    {
        return array_values(array_filter($this->rows, static fn (array $row): bool => (string) $row['endpoint_id'] === (string) $endpoint->getId()));
    }

    /**
     * The writes of one event row.
     *
     * @return list<string> the operations (`insert`, `update`) that changed it
     */
    public function writesOf(Uuid|string $eventId): array
    {
        $id = (string) ($eventId instanceof Uuid ? $eventId->toRfc4122() : Uuid::fromString($eventId)->toRfc4122());

        return array_values(array_map(
            static fn (array $write): string => $write[0],
            array_filter($this->writes, static fn (array $write): bool => $write[1] === $id && $write[2]),
        ));
    }

    public function entityManager(TestCase $test): EntityManagerInterface
    {
        $repositories = [];
        foreach ([WebhookEndpoint::class, WebhookEvent::class, WebhookRoute::class, ApiConfiguration::class] as $class) {
            $repository = (fn (): EntityRepository => $this->createStub(EntityRepository::class))->call($test);
            $repository->method('findOneBy')->willReturnCallback(fn (array $criteria): ?object => $this->filter($class, $criteria)[0] ?? null);
            $repository->method('findBy')->willReturnCallback(function (array $criteria, ?array $orderBy = null, ?int $limit = null) use ($class): array {
                $rows = $this->filter($class, $criteria);
                foreach (array_reverse($orderBy ?? [], true) as $field => $direction) {
                    usort($rows, static function (object $a, object $b) use ($field, $direction): int {
                        $result = self::field($a, $field) <=> self::field($b, $field);

                        return 'DESC' === strtoupper($direction) ? -$result : $result;
                    });
                }

                return null === $limit ? $rows : \array_slice($rows, 0, $limit);
            });
            $repository->method('count')->willReturnCallback(fn (array $criteria = []): int => \count($this->filter($class, $criteria)));
            $repositories[$class] = $repository;
        }

        $entityManager = (fn (): EntityManagerInterface => $this->createStub(EntityManagerInterface::class))->call($test);
        $entityManager->method('getRepository')->willReturnCallback(static fn (string $class): EntityRepository => $repositories[$class]);
        $entityManager->method('find')->willReturnCallback(fn (string $class, mixed $id): ?object => match ($class) {
            WebhookEndpoint::class => $this->endpoints[(string) $id] ?? null,
            ApiConfiguration::class => $this->connections[(string) $id] ?? null,
            WebhookEvent::class => array_values(array_filter($this->events, static fn (WebhookEvent $event): bool => (string) $event->getId() === (string) $id))[0] ?? null,
            default => null,
        });
        $entityManager->method('persist')->willReturnCallback(function (object $entity): void {
            if ($entity instanceof WebhookEndpoint) {
                $this->add($entity);
            }
        });
        $entityManager->method('remove')->willReturnCallback(function (object $entity): void {
            $this->removed[] = $entity;
            if ($entity instanceof WebhookEndpoint) {
                unset($this->endpoints[(string) $entity->getId()]);
                $this->events = array_values(array_filter($this->events, static fn (WebhookEvent $event): bool => $event->getEndpoint() !== $entity));
            }
        });
        $entityManager->method('flush')->willReturnCallback(function (): void {
            ++$this->flushes;
        });
        $entityManager->method('refresh')->willReturnCallback(function (): void {
            ++$this->refreshes;
        });
        $entityManager->method('getConnection')->willReturn($this->connection($test));

        return $entityManager;
    }

    /** The DBAL connection stub over {@see self::$rows} (see the class comment). */
    private function connection(TestCase $test): Connection
    {
        $connection = (fn (): Connection => $this->createStub(Connection::class))->call($test);
        $driverException = (fn (): DriverException => $this->createStub(DriverException::class))->call($test);

        $connection->method('insert')->willReturnCallback(function (string $table, array $data) use ($driverException): int {
            if (WebhookEvent::TABLE !== $table) {
                throw new \LogicException(\sprintf('No in-memory table "%s".', $table));
            }
            foreach ($this->rows as $row) {
                if ((string) $row['endpoint_id'] === (string) $data['endpoint_id'] && $row['dedupe_key'] === $data['dedupe_key']) {
                    throw new UniqueConstraintViolationException($driverException, null);
                }
            }
            $id = (string) $data['id'];
            $this->rows[$id] = $data;
            $this->writes[] = ['insert', $id, true];

            return 1;
        });

        $connection->method('update')->willReturnCallback(function (string $table, array $data, array $criteria): int {
            if (WebhookEvent::TABLE !== $table) {
                throw new \LogicException(\sprintf('No in-memory table "%s".', $table));
            }
            $changed = 0;
            foreach ($this->rows as $id => $row) {
                foreach ($criteria as $column => $value) {
                    if (!\array_key_exists($column, $row) || ($value instanceof Uuid ? (string) $row[$column] !== (string) $value : $row[$column] !== $value)) {
                        continue 2;
                    }
                }
                $this->rows[$id] = array_replace($row, $data);
                $this->writes[] = ['update', $id, true];
                ++$changed;
            }
            if (0 === $changed && isset($criteria['id'])) {
                $this->writes[] = ['update', (string) $criteria['id'], false];
            }

            return $changed;
        });

        return $connection;
    }

    /**
     * @param array<string, mixed> $criteria
     *
     * @return list<object>
     */
    private function filter(string $class, array $criteria): array
    {
        $rows = match ($class) {
            WebhookEndpoint::class => array_values($this->endpoints),
            WebhookEvent::class => $this->events,
            WebhookRoute::class => array_values($this->routes),
            ApiConfiguration::class => array_values($this->connections),
            default => [],
        };

        return array_values(array_filter($rows, static function (object $row) use ($criteria): bool {
            foreach ($criteria as $field => $value) {
                if (self::field($row, $field) !== $value) {
                    return false;
                }
            }

            return true;
        }));
    }

    private static function field(object $row, string $field): mixed
    {
        foreach (['get', 'is'] as $prefix) {
            $getter = $prefix.ucfirst($field);
            if (method_exists($row, $getter)) {
                return $row->{$getter}();
            }
        }

        throw new \LogicException(\sprintf('No getter for "%s" on %s.', $field, $row::class));
    }
}

// - revised 2026-12-03 (stored endpoints have a mode)
// - revised 2026-12-03 (routes, DBAL rows of webhook_event with conditional updates and a write log)
