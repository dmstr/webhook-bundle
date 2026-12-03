<?php

// file generated with AI assistance: Claude Code - 2026-11-30 21:46:11 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\Tests\Support;

use Dmstr\ApiConfiguration\Entity\ApiConfiguration;
use Dmstr\ApiPlatformUtils\Service\CredentialEncryption;
use Dmstr\Webhook\Entity\WebhookEndpoint;
use Dmstr\Webhook\Entity\WebhookEvent;
use Dmstr\Webhook\Model\EndpointMode;
use Dmstr\Webhook\Secret\WebhookEndpointSecrets;
use Dmstr\Webhook\Validator\EnabledSourceTypeValidator;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\EntityRepository;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Validator\Constraint;
use Symfony\Component\Validator\ConstraintValidator;
use Symfony\Component\Validator\ConstraintValidatorFactory;
use Symfony\Component\Validator\ConstraintValidatorFactoryInterface;
use Symfony\Component\Validator\ConstraintValidatorInterface;
use Symfony\Component\Validator\Validation;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/**
 * Kernel- and database-free collaborators of the webhook console commands:
 * an entity manager stub over in-memory endpoints, events and connections
 * (find, findOneBy, findBy, count, persist, remove, flush, refresh), the
 * real validator with the entity's constraints (only `passthrough`
 * enabled; `UniqueEntity` needs Doctrine and is a no-op here, the database
 * test covers it) and the real secret encryption with a random key.
 */
final class InMemoryWebhookStore
{
    /** @var array<string, WebhookEndpoint> by id */
    public array $endpoints = [];

    /** @var list<WebhookEvent> */
    public array $events = [];

    /** @var array<string, ApiConfiguration> by id */
    public array $connections = [];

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

    public function entityManager(TestCase $test): EntityManagerInterface
    {
        $repositories = [];
        foreach ([WebhookEndpoint::class, WebhookEvent::class, ApiConfiguration::class] as $class) {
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
            WebhookEvent::class => $this->events,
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
