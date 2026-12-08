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
use Doctrine\DBAL\Cache\ArrayResult;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Driver\Exception as DriverException;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Query\QueryBuilder;
use Doctrine\DBAL\Result;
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
 *
 * The statements {@see \Dmstr\Webhook\Intake\EventStore} writes as SQL
 * run over the same rows through a small interpreter of exactly the shapes
 * it uses: `executeStatement()` for `UPDATE webhook_event SET … WHERE …`
 * (assignments `col = :param`, `col = NULL`, `col = col + 1`; conditions
 * joined by AND/OR with parentheses: `col IS [NOT] NULL` and
 * `col <op> :param`) and `executeQuery()` for the SELECT a DBAL query
 * builder renders (`SELECT col FROM webhook_event WHERE … ORDER BY …
 * LIMIT n`) and `fetchAssociative()` for the read of one row by id
 * (`SELECT col, … FROM webhook_event WHERE id = :id`); entity lookups by id
 * (`find()`) cover endpoints, events, routes and connections. As on the database, a column the row was inserted without is
 * null (or 0 for `answer_attempts`), timestamps have second precision and
 * are compared as instants, and ids are compared by value. The affected
 * rows are the matched rows: the statements are written so that every
 * match changes the row, as on MySQL.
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
            WebhookRoute::class => $this->routes[(string) $id] ?? null,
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

        $connection->method('executeStatement')->willReturnCallback(fn (string $sql, array $params = []): int => $this->executeUpdate($sql, $params));
        $connection->method('createQueryBuilder')->willReturnCallback(static fn (): QueryBuilder => new QueryBuilder($connection));
        $connection->method('getDatabasePlatform')->willReturn(new PostgreSQLPlatform());
        $connection->method('fetchAssociative')->willReturnCallback(fn (string $sql, array $params = []): array|false => $this->fetchRow($sql, $params));
        $connection->method('executeQuery')->willReturnCallback(fn (string $sql, array $params = []): Result => new Result(new ArrayResult($this->executeSelect($sql, $params)), $connection));
        $connection->method('convertToPHPValue')->willReturnCallback(static fn (mixed $value, string $type): mixed => 'uuid' === $type && null !== $value && !$value instanceof Uuid ? Uuid::fromString((string) $value) : $value);

        return $connection;
    }

    /**
     * `UPDATE webhook_event SET … WHERE …` over {@see self::$rows} (see the
     * class comment); logs every row it changes, or the miss of the event
     * named by the parameter `id`.
     *
     * @param array<string, mixed> $params
     */
    private function executeUpdate(string $sql, array $params): int
    {
        if (1 !== preg_match('/^UPDATE (\w+) SET (.+?) WHERE (.+)$/s', trim($sql), $match)) {
            throw new \LogicException(\sprintf('Unsupported statement: %s', $sql));
        }
        if (WebhookEvent::TABLE !== $match[1]) {
            throw new \LogicException(\sprintf('No in-memory table "%s".', $match[1]));
        }

        $changed = 0;
        foreach ($this->rows as $id => $row) {
            if (!self::matches($match[3], $row, $params)) {
                continue;
            }
            foreach (self::split($match[2], ',') as $assignment) {
                if (1 !== preg_match('/^(\w+) = (.+)$/', $assignment, $parts)) {
                    throw new \LogicException(\sprintf('Unsupported assignment: %s', $assignment));
                }
                $row[$parts[1]] = match (true) {
                    'NULL' === $parts[2] => null,
                    1 === preg_match('/^(\w+) \+ 1$/', $parts[2], $increment) => (int) self::column($row, $increment[1]) + 1,
                    1 === preg_match('/^:(\w+)$/', $parts[2], $parameter) => self::persisted(self::parameter($params, $parameter[1])),
                    default => throw new \LogicException(\sprintf('Unsupported value: %s', $parts[2])),
                };
            }
            $this->rows[$id] = $row;
            $this->writes[] = ['update', (string) $id, true];
            ++$changed;
        }
        if (0 === $changed && isset($params['id'])) {
            $this->writes[] = ['update', (string) ($params['id'] instanceof Uuid ? $params['id']->toRfc4122() : $params['id']), false];
        }

        return $changed;
    }

    /**
     * `SELECT col, … FROM webhook_event WHERE id = :id` over
     * {@see self::$rows}: the named columns of the row (null for a column
     * it was inserted without), false when there is none.
     *
     * @param array<string, mixed> $params
     *
     * @return array<string, mixed>|false
     */
    private function fetchRow(string $sql, array $params): array|false
    {
        if (1 !== preg_match('/^SELECT (.+?) FROM (\w+) WHERE id = :id$/s', trim($sql), $match)) {
            throw new \LogicException(\sprintf('Unsupported query: %s', $sql));
        }
        if (WebhookEvent::TABLE !== $match[2]) {
            throw new \LogicException(\sprintf('No in-memory table "%s".', $match[2]));
        }
        $id = self::parameter($params, 'id');
        $row = $this->rows[(string) ($id instanceof Uuid ? $id->toRfc4122() : $id)] ?? null;
        if (null === $row) {
            return false;
        }

        $columns = [];
        foreach (self::split($match[1], ',') as $column) {
            $columns[$column] = self::column($row, $column);
        }

        return $columns;
    }

    /**
     * `SELECT col FROM webhook_event WHERE … ORDER BY … [LIMIT n]` over
     * {@see self::$rows}, as a DBAL query builder renders it.
     *
     * @param array<string, mixed> $params
     *
     * @return list<array<string, mixed>>
     */
    private function executeSelect(string $sql, array $params): array
    {
        if (1 !== preg_match('/^SELECT (\w+) FROM (\w+) WHERE (.+?) ORDER BY (.+?)(?: LIMIT (\d+))?$/s', trim($sql), $match)) {
            throw new \LogicException(\sprintf('Unsupported query: %s', $sql));
        }
        if (WebhookEvent::TABLE !== $match[2]) {
            throw new \LogicException(\sprintf('No in-memory table "%s".', $match[2]));
        }

        $rows = array_values(array_filter($this->rows, static fn (array $row): bool => self::matches($match[3], $row, $params)));
        $order = [];
        foreach (self::split($match[4], ',') as $term) {
            [$column, $direction] = explode(' ', $term) + [1 => 'ASC'];
            $order[] = [$column, 'DESC' === strtoupper($direction) ? -1 : 1];
        }
        usort($rows, static function (array $a, array $b) use ($order): int {
            foreach ($order as [$column, $sign]) {
                $result = self::compare(self::column($a, $column), self::column($b, $column));
                if (0 !== $result) {
                    return $sign * $result;
                }
            }

            return 0;
        });
        if (isset($match[5]) && '' !== $match[5]) {
            $rows = \array_slice($rows, 0, (int) $match[5]);
        }

        return array_map(static fn (array $row): array => [$match[1] => self::column($row, $match[1])], $rows);
    }

    /**
     * Whether $row satisfies the condition: OR binds weaker than AND, and
     * parentheses group.
     *
     * @param array<string, mixed> $row
     * @param array<string, mixed> $params
     */
    private static function matches(string $condition, array $row, array $params): bool
    {
        $condition = self::unwrap(trim($condition));
        $alternatives = self::split($condition, ' OR ');
        if (\count($alternatives) > 1) {
            foreach ($alternatives as $alternative) {
                if (self::matches($alternative, $row, $params)) {
                    return true;
                }
            }

            return false;
        }
        $conjuncts = self::split($condition, ' AND ');
        if (\count($conjuncts) > 1) {
            foreach ($conjuncts as $conjunct) {
                if (!self::matches($conjunct, $row, $params)) {
                    return false;
                }
            }

            return true;
        }

        if (1 === preg_match('/^(\w+) IS (NOT )?NULL$/', $condition, $match)) {
            return (null === self::column($row, $match[1])) === ('' === ($match[2] ?? ''));
        }
        if (1 !== preg_match('/^(\w+) (=|<>|<=|>=|<|>) :(\w+)$/', $condition, $match)) {
            throw new \LogicException(\sprintf('Unsupported condition: %s', $condition));
        }
        $value = self::column($row, $match[1]);
        $parameter = self::persisted(self::parameter($params, $match[3]));
        if (null === $value || null === $parameter) {
            return false;
        }
        $result = self::compare($value, $parameter);

        return match ($match[2]) {
            '=' => 0 === $result,
            '<>' => 0 !== $result,
            '<' => $result < 0,
            '<=' => $result <= 0,
            '>' => $result > 0,
            '>=' => $result >= 0,
        };
    }

    /** The condition without parentheses that enclose all of it. */
    private static function unwrap(string $condition): string
    {
        while (str_starts_with($condition, '(') && str_ends_with($condition, ')')) {
            $depth = 0;
            $length = \strlen($condition);
            for ($i = 0; $i < $length; ++$i) {
                $depth += match ($condition[$i]) {
                    '(' => 1,
                    ')' => -1,
                    default => 0,
                };
                if (0 === $depth && $i < $length - 1) {
                    return $condition;
                }
            }
            $condition = trim(substr($condition, 1, -1));
        }

        return $condition;
    }

    /**
     * $text split at $separator outside parentheses, each part trimmed.
     *
     * @return list<string>
     */
    private static function split(string $text, string $separator): array
    {
        $parts = [];
        $depth = 0;
        $start = 0;
        $length = \strlen($text);
        for ($i = 0; $i < $length; ++$i) {
            if ('(' === $text[$i]) {
                ++$depth;
            } elseif (')' === $text[$i]) {
                --$depth;
            } elseif (0 === $depth && substr_compare($text, $separator, $i, \strlen($separator)) === 0) {
                $parts[] = trim(substr($text, $start, $i - $start));
                $i += \strlen($separator) - 1;
                $start = $i + 1;
            }
        }
        $parts[] = trim(substr($text, $start));

        return $parts;
    }

    /**
     * A column of a row; null when the row was inserted without it (0 for
     * the counter `answer_attempts`, as its default).
     *
     * @param array<string, mixed> $row
     */
    private static function column(array $row, string $column): mixed
    {
        return \array_key_exists($column, $row) ? $row[$column] : ('answer_attempts' === $column ? 0 : null);
    }

    /** @param array<string, mixed> $params */
    private static function parameter(array $params, string $name): mixed
    {
        if (!\array_key_exists($name, $params)) {
            throw new \LogicException(\sprintf('No value for the parameter ":%s".', $name));
        }

        return $params[$name];
    }

    /** A value as the database keeps it: timestamps with second precision. */
    private static function persisted(mixed $value): mixed
    {
        if ($value instanceof \DateTimeInterface) {
            return \DateTimeImmutable::createFromInterface($value)->setTime((int) $value->format('H'), (int) $value->format('i'), (int) $value->format('s'));
        }

        return $value;
    }

    /** Compares two non-null values: ids by value, timestamps as instants, scalars as they are. */
    private static function compare(mixed $a, mixed $b): int
    {
        if ($a instanceof \DateTimeInterface && $b instanceof \DateTimeInterface) {
            return $a->getTimestamp() <=> $b->getTimestamp();
        }
        if ($a instanceof Uuid || $b instanceof Uuid) {
            return strcmp((string) ($a instanceof Uuid ? $a->toRfc4122() : $a), (string) ($b instanceof Uuid ? $b->toRfc4122() : $b));
        }

        return $a <=> $b;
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
// - revised 2026-12-08 (SQL updates and the catch-up SELECT of the event store over the in-memory rows)
// - revised 2026-12-08 (read of one event row by id, routes found by id)
