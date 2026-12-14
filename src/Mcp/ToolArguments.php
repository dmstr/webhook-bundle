<?php

// file generated with AI assistance: Claude Code - 2026-12-14 11:38:39 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\Mcp;

use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\Uid\Uuid;

/**
 * The arguments of one MCP tool call, as API Platform's handler passes them
 * in the context key `mcp_data`, checked against the tool's own list.
 *
 * Every check fails with a {@see BadRequestHttpException} whose message is
 * fixed text and argument names of the tool only, never a value the caller
 * sent: API Platform turns it into a JSON-RPC error carrying the message,
 * and a value could be anything, a secret or payload text included. An
 * argument the tool does not know is rejected, so an attempt to set a field
 * through a read tool fails instead of being ignored silently.
 */
final readonly class ToolArguments
{
    /**
     * @param array<string, mixed> $values
     */
    private function __construct(private array $values)
    {
    }

    /**
     * @param array<string, mixed> $context the context of the provider
     * @param list<string>         $allowed the argument names of the tool
     */
    public static function fromContext(array $context, array $allowed): self
    {
        $values = $context['mcp_data'] ?? [];
        if ($values instanceof \stdClass) {
            $values = (array) $values;
        }
        if (!\is_array($values)) {
            throw new BadRequestHttpException('The tool arguments must be an object.');
        }

        foreach (array_keys($values) as $name) {
            if (!\in_array($name, $allowed, true)) {
                throw new BadRequestHttpException(\sprintf('Unknown argument. The arguments of this tool are: %s.', implode(', ', $allowed)));
            }
        }

        return new self($values);
    }

    /** A string of 1 to $maxLength characters, or null when the argument is absent or null. */
    public function string(string $name, int $maxLength): ?string
    {
        $value = $this->values[$name] ?? null;
        if (null === $value) {
            return null;
        }
        if (!\is_string($value) || '' === $value || mb_strlen($value) > $maxLength) {
            throw new BadRequestHttpException(\sprintf('The argument "%s" must be a non-empty string of at most %d characters.', $name, $maxLength));
        }

        return $value;
    }

    /**
     * One of $choices, or null when the argument is absent or null.
     *
     * @param list<string> $choices
     */
    public function choice(string $name, array $choices): ?string
    {
        $value = $this->values[$name] ?? null;
        if (null === $value) {
            return null;
        }
        if (!\is_string($value) || !\in_array($value, $choices, true)) {
            throw new BadRequestHttpException(\sprintf('The argument "%s" must be one of: %s.', $name, implode(', ', $choices)));
        }

        return $value;
    }

    /** A boolean, or null when the argument is absent or null. */
    public function bool(string $name): ?bool
    {
        $value = $this->values[$name] ?? null;
        if (null === $value) {
            return null;
        }
        if (!\is_bool($value)) {
            throw new BadRequestHttpException(\sprintf('The argument "%s" must be true or false.', $name));
        }

        return $value;
    }

    /** The 1-based page number, 1 when the argument is absent or null. */
    public function page(string $name): int
    {
        $value = $this->values[$name] ?? null;
        if (null === $value) {
            return 1;
        }
        if (!\is_int($value) || $value < 1 || $value > 100000) {
            throw new BadRequestHttpException(\sprintf('The argument "%s" must be an integer from 1 to 100000.', $name));
        }

        return $value;
    }

    /** A UUID in its RFC 4122 form, or null when the argument is absent or null. */
    public function uuid(string $name): ?Uuid
    {
        $value = $this->values[$name] ?? null;
        if (null === $value) {
            return null;
        }
        if (!\is_string($value) || !Uuid::isValid($value)) {
            throw new BadRequestHttpException(\sprintf('The argument "%s" must be a UUID.', $name));
        }

        return Uuid::fromString($value);
    }

    /** A required UUID in its RFC 4122 form. */
    public function requiredUuid(string $name): Uuid
    {
        return $this->uuid($name) ?? throw new BadRequestHttpException(\sprintf('The argument "%s" is required.', $name));
    }
}
