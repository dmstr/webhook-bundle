<?php

// file generated with AI assistance: Claude Code - 2026-12-03 18:42:09 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\Validator;

use Dmstr\Webhook\Adapter\WebhookAdapterRegistry;
use Dmstr\Webhook\Entity\WebhookRoute;
use Dmstr\Webhook\Model\AttributeKind;
use Dmstr\Webhook\Model\FilterAttributes;
use Symfony\Component\Validator\Constraint;
use Symfony\Component\Validator\ConstraintValidator;
use Symfony\Component\Validator\Exception\UnexpectedTypeException;
use Symfony\Component\Validator\Exception\UnexpectedValueException;

/**
 * Checks the filters of a route against the filter attributes the adapter
 * of its endpoint declares; one violation per offending entry at
 * `filters[<name>]`, or one at `filters` when the endpoint's source type
 * has no enabled adapter.
 *
 * Entries the entity's own constraints already reject (a name that is not
 * lower snake_case, a value that is no string, integer or boolean) are
 * skipped, so each mistake is reported once. A route without endpoint is
 * left to `NotNull`.
 */
final class DeclaredRouteFiltersValidator extends ConstraintValidator
{
    public function __construct(
        private readonly WebhookAdapterRegistry $adapters,
    ) {
    }

    public function validate(mixed $value, Constraint $constraint): void
    {
        if (!$constraint instanceof DeclaredRouteFilters) {
            throw new UnexpectedTypeException($constraint, DeclaredRouteFilters::class);
        }
        if (null === $value) {
            return;
        }
        if (!$value instanceof WebhookRoute) {
            throw new UnexpectedValueException($value, WebhookRoute::class);
        }

        $endpoint = $value->getEndpoint();
        $filters = $value->getFilters();
        if (null === $endpoint || [] === $filters) {
            return;
        }

        $source = $endpoint->getSourceType();
        $adapter = $this->adapters->get($source);
        if (null === $adapter) {
            $this->context->buildViolation($constraint->unknownSourceMessage)
                ->atPath('filters')
                ->setParameter('{{ source }}', $source)
                ->setCode(DeclaredRouteFilters::UNKNOWN_SOURCE_ERROR)
                ->addViolation();

            return;
        }

        $declared = $adapter->filterAttributes();
        foreach ($filters as $name => $filterValue) {
            if (!self::wellFormed($name, $filterValue)) {
                continue;
            }
            $kind = $declared->kind($name);
            if (null === $kind) {
                $this->context->buildViolation($constraint->undeclaredMessage)
                    ->atPath('filters['.$name.']')
                    ->setParameter('{{ source }}', $source)
                    ->setParameter('{{ name }}', $name)
                    ->setParameter('{{ declared }}', $declared->isEmpty() ? 'none' : implode(', ', $declared->names()))
                    ->setInvalidValue($filterValue)
                    ->setCode(DeclaredRouteFilters::UNDECLARED_ERROR)
                    ->addViolation();

                continue;
            }
            if (!$kind->accepts($filterValue)) {
                $this->context->buildViolation($constraint->wrongKindMessage)
                    ->atPath('filters['.$name.']')
                    ->setParameter('{{ source }}', $source)
                    ->setParameter('{{ name }}', $name)
                    ->setParameter('{{ kind }}', $kind->value)
                    ->setParameter('{{ given }}', AttributeKind::of($filterValue)?->value ?? get_debug_type($filterValue))
                    ->setInvalidValue($filterValue)
                    ->setCode(DeclaredRouteFilters::WRONG_KIND_ERROR)
                    ->addViolation();
            }
        }
    }

    /** Whether the entry passes the entity's own map constraints. */
    private static function wellFormed(mixed $name, mixed $value): bool
    {
        return \is_string($name)
            && \strlen($name) <= FilterAttributes::MAX_NAME_LENGTH
            && 1 === preg_match(FilterAttributes::NAME_PATTERN, $name)
            && null !== AttributeKind::of($value);
    }
}
