<?php

// file generated with AI assistance: Claude Code - 2026-12-03 18:19:34 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\Model;

/**
 * The filter attributes an adapter declares, by name and kind (per adapter,
 * not per event; {@see \Dmstr\Webhook\Adapter\WebhookAdapterInterface::filterAttributes()}).
 *
 * A route rule may filter only on declared attributes, with values of the
 * declared kind; the route resource validates a rule against the
 * declaration of its endpoint's adapter when the route is created or
 * changed. The adapter puts the values of these attributes into each
 * event's {@see EventContext::$attributes}; an attribute absent from an
 * event does not match any rule value.
 *
 * Names are lower snake_case, at most {@see self::MAX_NAME_LENGTH}
 * characters ({@see self::NAME_PATTERN}).
 */
final readonly class FilterAttributes
{
    public const string NAME_PATTERN = '/^[a-z][a-z0-9_]*\z/';
    public const int MAX_NAME_LENGTH = 64;

    /** @var array<string, AttributeKind> */
    private array $kinds;

    /**
     * @param array<string, AttributeKind> $kinds kind by attribute name
     */
    public function __construct(array $kinds = [])
    {
        foreach ($kinds as $name => $kind) {
            self::assertName($name);
            if (!$kind instanceof AttributeKind) {
                throw new \InvalidArgumentException(\sprintf('The kind of filter attribute "%s" must be an %s.', $name, AttributeKind::class));
            }
        }
        ksort($kinds);
        $this->kinds = $kinds;
    }

    /** No filter attributes (the default of an adapter). */
    public static function none(): self
    {
        return new self();
    }

    public function has(string $name): bool
    {
        return isset($this->kinds[$name]);
    }

    /** The declared kind of an attribute; null for an undeclared one. */
    public function kind(string $name): ?AttributeKind
    {
        return $this->kinds[$name] ?? null;
    }

    /** Whether the attribute is declared and the value is of its kind. */
    public function accepts(string $name, mixed $value): bool
    {
        return null !== ($kind = $this->kind($name)) && $kind->accepts($value);
    }

    /**
     * @return list<string> the declared names, sorted
     */
    public function names(): array
    {
        return array_keys($this->kinds);
    }

    /**
     * @return array<string, AttributeKind> kind by name, sorted by name
     */
    public function all(): array
    {
        return $this->kinds;
    }

    public function isEmpty(): bool
    {
        return [] === $this->kinds;
    }

    /**
     * @throws \InvalidArgumentException for a name that is not lower snake_case or too long
     */
    public static function assertName(mixed $name): void
    {
        if (!\is_string($name) || \strlen($name) > self::MAX_NAME_LENGTH || 1 !== preg_match(self::NAME_PATTERN, $name)) {
            throw new \InvalidArgumentException(\sprintf('A filter attribute name is lower snake_case of at most %d characters, "%s" given.', self::MAX_NAME_LENGTH, \is_string($name) ? $name : get_debug_type($name)));
        }
    }
}
