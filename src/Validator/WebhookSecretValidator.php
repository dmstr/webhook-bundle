<?php

// file generated with AI assistance: Claude Code - 2026-11-27 21:41:27 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\Validator;

use Dmstr\Webhook\Entity\WebhookEndpoint;
use Dmstr\Webhook\Secret\WebhookSecretFormat;
use Symfony\Component\Validator\Constraint;
use Symfony\Component\Validator\ConstraintValidator;
use Symfony\Component\Validator\Exception\UnexpectedTypeException;

/**
 * Validates the property `secret` of the endpoint: its value is the new
 * plain secret (or null when none was sent). The violation never repeats the
 * value.
 */
final class WebhookSecretValidator extends ConstraintValidator
{
    public function validate(mixed $value, Constraint $constraint): void
    {
        if (!$constraint instanceof WebhookSecret) {
            throw new UnexpectedTypeException($constraint, WebhookSecret::class);
        }

        $endpoint = $this->context->getObject();
        if (!$endpoint instanceof WebhookEndpoint) {
            return;
        }

        if ($endpoint->isSecretRemovalRequested()) {
            $this->context->buildViolation($constraint->removalMessage)
                ->setCode(WebhookSecret::REMOVAL_ERROR)
                ->addViolation();

            return;
        }

        $secret = $endpoint->peekNewSecret();
        if (null === $secret) {
            if (!$endpoint->hasSecret()) {
                $this->context->buildViolation($constraint->requiredMessage)
                    ->setCode(WebhookSecret::REQUIRED_ERROR)
                    ->addViolation();
            }

            return;
        }

        if (!WebhookSecretFormat::isValid($secret)) {
            $this->context->buildViolation($constraint->formatMessage)
                ->setCode(WebhookSecret::FORMAT_ERROR)
                ->setInvalidValue(null)
                ->addViolation();
        }
    }
}
