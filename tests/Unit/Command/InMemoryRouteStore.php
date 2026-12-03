<?php

// file generated with AI assistance: Claude Code - 2026-12-03 18:42:09 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\Tests\Unit\Command;

use Dmstr\Webhook\Adapter\PassthroughParser;
use Dmstr\Webhook\Adapter\WebhookAdapterRegistry;
use Dmstr\Webhook\Entity\WebhookEndpoint;
use Dmstr\Webhook\Entity\WebhookRoute;
use Dmstr\Webhook\Tests\Kernel\FilterAttributesTestAdapter;
use Dmstr\Webhook\Validator\DeclaredRouteFiltersValidator;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\EntityRepository;
use PHPUnit\Framework\TestCase;
use Symfony\Bridge\Doctrine\Validator\Constraints\UniqueEntity;
use Symfony\Component\DependencyInjection\ServiceLocator;
use Symfony\Component\Validator\Constraint;
use Symfony\Component\Validator\ConstraintValidator;
use Symfony\Component\Validator\ConstraintValidatorFactory;
use Symfony\Component\Validator\ConstraintValidatorFactoryInterface;
use Symfony\Component\Validator\ConstraintValidatorInterface;
use Symfony\Component\Validator\Validation;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/**
 * Kernel- and database-free collaborators of the `webhook:route:*` console
 * commands and of the route filter validator: an entity manager stub over
 * in-memory endpoints and routes (find, findOneBy, findBy, persist, remove,
 * flush, refresh) and the real validator with the entity's constraints.
 * The adapters `passthrough` (no filter attributes) and `test_filters`
 * ({@see FilterAttributesTestAdapter}) are enabled; `UniqueEntity` of a
 * route (endpoint and name) is checked against the stored routes.
 */
final class InMemoryRouteStore
{
    /** @var array<string, WebhookEndpoint> by id */
    public array $endpoints = [];

    /** @var array<string, WebhookRoute> by id */
    public array $routes = [];

    public int $flushes = 0;
    public int $refreshes = 0;

    public readonly ValidatorInterface $validator;

    public function __construct()
    {
        $this->validator = self::validator(fn (): array => array_values($this->routes));
    }

    /**
     * The validator with the route constraints; `UniqueEntity` of a route
     * compares with the routes $routes returns.
     *
     * @param \Closure(): list<WebhookRoute> $routes
     */
    public static function validator(\Closure $routes): ValidatorInterface
    {
        return Validation::createValidatorBuilder()
            ->enableAttributeMapping()
            ->setConstraintValidatorFactory(new class($routes) implements ConstraintValidatorFactoryInterface {
                private ConstraintValidatorFactory $fallback;

                /**
                 * @param \Closure(): list<WebhookRoute> $routes
                 */
                public function __construct(private readonly \Closure $routes)
                {
                    $this->fallback = new ConstraintValidatorFactory();
                }

                public function getInstance(Constraint $constraint): ConstraintValidatorInterface
                {
                    return match ($constraint->validatedBy()) {
                        'doctrine.orm.validator.unique' => new class($this->routes) extends ConstraintValidator {
                            /**
                             * @param \Closure(): list<WebhookRoute> $routes
                             */
                            public function __construct(private readonly \Closure $routes)
                            {
                            }

                            public function validate(mixed $value, Constraint $constraint): void
                            {
                                if (!$value instanceof WebhookRoute || !$constraint instanceof UniqueEntity) {
                                    return;
                                }
                                foreach (($this->routes)() as $other) {
                                    if ($other !== $value && $other->getEndpoint() === $value->getEndpoint() && $other->getName() === $value->getName()) {
                                        $this->context->buildViolation((string) $constraint->message)
                                            ->atPath(\is_string($constraint->errorPath) ? $constraint->errorPath : 'name')
                                            ->addViolation();

                                        return;
                                    }
                                }
                            }
                        },
                        DeclaredRouteFiltersValidator::class => new DeclaredRouteFiltersValidator(InMemoryRouteStore::registry()),
                        default => $this->fallback->getInstance($constraint),
                    };
                }
            })
            ->getValidator();
    }

    /** The registry of the enabled adapters `passthrough` and `test_filters`. */
    public static function registry(): WebhookAdapterRegistry
    {
        return new WebhookAdapterRegistry(new ServiceLocator([
            PassthroughParser::SOURCE => static fn (): PassthroughParser => new PassthroughParser(),
            FilterAttributesTestAdapter::SOURCE => static fn (): FilterAttributesTestAdapter => new FilterAttributesTestAdapter(),
        ]));
    }

    /** A stored endpoint in the mode `process`, by default of the adapter with filter attributes. */
    public function endpoint(string $slug, string $sourceType = FilterAttributesTestAdapter::SOURCE): WebhookEndpoint
    {
        $endpoint = new WebhookEndpoint()->setSlug($slug)->setMode('process')->setSourceType($sourceType);
        $this->endpoints[(string) $endpoint->getId()] = $endpoint;

        return $endpoint;
    }

    /** A stored route of $endpoint. */
    public function route(WebhookEndpoint $endpoint, string $name, int $priority = 0): WebhookRoute
    {
        $route = new WebhookRoute()
            ->setEndpoint($endpoint)
            ->setName($name)
            ->setProcessDefinitionKey('process-'.$name)
            ->setPriority($priority);
        $this->routes[(string) $route->getId()] = $route;

        return $route;
    }

    public function entityManager(TestCase $test): EntityManagerInterface
    {
        $repositories = [];
        foreach ([WebhookEndpoint::class, WebhookRoute::class] as $class) {
            $repository = (fn (): EntityRepository => $this->createStub(EntityRepository::class))->call($test);
            $repository->method('findOneBy')->willReturnCallback(fn (array $criteria): ?object => $this->filter($class, $criteria)[0] ?? null);
            $repository->method('findBy')->willReturnCallback(function (array $criteria, ?array $orderBy = null, ?int $limit = null) use ($class): array {
                $rows = $this->filter($class, $criteria);
                foreach (array_reverse($orderBy ?? [], true) as $field => $direction) {
                    // usort is stable: the earlier keys of $orderBy win.
                    usort($rows, static function (object $a, object $b) use ($field, $direction): int {
                        $result = self::comparable(self::field($a, $field)) <=> self::comparable(self::field($b, $field));

                        return 'DESC' === strtoupper($direction) ? -$result : $result;
                    });
                }

                return null === $limit ? $rows : \array_slice($rows, 0, $limit);
            });
            $repositories[$class] = $repository;
        }

        $entityManager = (fn (): EntityManagerInterface => $this->createStub(EntityManagerInterface::class))->call($test);
        $entityManager->method('getRepository')->willReturnCallback(static fn (string $class): EntityRepository => $repositories[$class]);
        $entityManager->method('find')->willReturnCallback(fn (string $class, mixed $id): ?object => match ($class) {
            WebhookEndpoint::class => $this->endpoints[(string) $id] ?? null,
            WebhookRoute::class => $this->routes[(string) $id] ?? null,
            default => null,
        });
        $entityManager->method('persist')->willReturnCallback(function (object $entity): void {
            if ($entity instanceof WebhookRoute) {
                $this->routes[(string) $entity->getId()] = $entity;
            }
        });
        $entityManager->method('remove')->willReturnCallback(function (object $entity): void {
            if ($entity instanceof WebhookRoute) {
                unset($this->routes[(string) $entity->getId()]);
            }
        });
        $entityManager->method('flush')->willReturnCallback(function (): void {
            ++$this->flushes;
        });
        $entityManager->method('refresh')->willReturnCallback(function (): void {
            ++$this->refreshes;
        });

        return $entityManager;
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
            WebhookRoute::class => array_values($this->routes),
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

    private static function comparable(mixed $value): mixed
    {
        return $value instanceof \Stringable ? (string) $value : $value;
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
