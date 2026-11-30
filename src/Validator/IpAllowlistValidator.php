<?php

// file generated with AI assistance: Claude Code - 2026-11-27 21:41:27 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\Validator;

use Symfony\Component\Validator\Constraint;
use Symfony\Component\Validator\ConstraintValidator;
use Symfony\Component\Validator\Exception\UnexpectedTypeException;

/**
 * Reports each invalid entry at `<property>/<index>`.
 */
final class IpAllowlistValidator extends ConstraintValidator
{
    public function validate(mixed $value, Constraint $constraint): void
    {
        if (!$constraint instanceof IpAllowlist) {
            throw new UnexpectedTypeException($constraint, IpAllowlist::class);
        }
        if (null === $value) {
            return;
        }
        if (!\is_array($value)) {
            $this->context->buildViolation($constraint->invalidEntryMessage)
                ->setParameter('{{ value }}', $this->formatValue($value))
                ->setCode(IpAllowlist::INVALID_ENTRY_ERROR)
                ->addViolation();

            return;
        }

        if (\count($value) > IpAllowlist::MAX_ENTRIES) {
            $this->context->buildViolation($constraint->tooManyMessage)
                ->setParameter('{{ limit }}', (string) IpAllowlist::MAX_ENTRIES)
                ->setCode(IpAllowlist::TOO_MANY_ERROR)
                ->addViolation();
        }

        foreach (array_values($value) as $index => $entry) {
            if (\is_string($entry) && IpAllowlistEntry::isValid($entry)) {
                continue;
            }
            $this->context->buildViolation($constraint->invalidEntryMessage)
                ->atPath('['.$index.']')
                ->setParameter('{{ value }}', $this->formatValue($entry))
                ->setCode(IpAllowlist::INVALID_ENTRY_ERROR)
                ->addViolation();
        }
    }
}
