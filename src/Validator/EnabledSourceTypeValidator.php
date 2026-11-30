<?php

// file generated with AI assistance: Claude Code - 2026-11-27 21:41:27 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\Validator;

use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Validator\Constraint;
use Symfony\Component\Validator\ConstraintValidator;
use Symfony\Component\Validator\Exception\UnexpectedTypeException;

final class EnabledSourceTypeValidator extends ConstraintValidator
{
    /**
     * @param list<string> $enabledAdapters
     */
    public function __construct(
        #[Autowire(param: 'dmstr_webhook.enabled_adapters')]
        private readonly array $enabledAdapters,
    ) {
    }

    public function validate(mixed $value, Constraint $constraint): void
    {
        if (!$constraint instanceof EnabledSourceType) {
            throw new UnexpectedTypeException($constraint, EnabledSourceType::class);
        }
        if (null === $value || '' === $value) {
            return;
        }
        if (\is_string($value) && \in_array($value, $this->enabledAdapters, true)) {
            return;
        }

        $this->context->buildViolation($constraint->message)
            ->setParameter('{{ value }}', $this->formatValue($value))
            ->setParameter('{{ enabled }}', implode(', ', $this->enabledAdapters))
            ->setCode(EnabledSourceType::NOT_ENABLED_ERROR)
            ->addViolation();
    }
}
