<?php

// file generated with AI assistance: Claude Code - 2026-12-03 18:42:09 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\Command;

use Dmstr\Webhook\Entity\WebhookEndpoint;
use Dmstr\Webhook\Entity\WebhookRoute;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Uid\Uuid;

/**
 * Shared parts of the `webhook:route:*` console twins of the admin API
 * `/api/admin/webhook_routes`: the route lookup, the notation of the
 * filter and variable maps and the detail rows.
 *
 * A route is addressed by its full UUID, or by its name together with
 * `--endpoint=<slug or UUID>` (the name is unique per endpoint only). With
 * a UUID and `--endpoint`, the route must belong to that endpoint.
 *
 * Map entries are written `name=value` (see {@see self::MAP_VALUE_HELP});
 * the output uses the same notation, so a printed entry can be passed back
 * unchanged.
 *
 * Abstract, so the resource glob of the bundle does not register it as a
 * service.
 */
abstract class AbstractRouteCommand extends AbstractEndpointCommand
{
    /** The typing rule of `--filter` and `--variable` values, for the command help. */
    public const string MAP_VALUE_HELP = <<<'HELP'
        Map entries are given as <info>name=value</info>, one option per entry. The value is read as
        JSON when it is a JSON string, integer or boolean, and taken as a plain string
        otherwise:

          <info>confidential=true</info>        boolean true      <info>project_id=42</info>      integer 42
          <info>project_id='"42"'</info>        string "42"       <info>flag='"true"'</info>      string "true"
          <info>noteable_type=MergeRequest</info>  string "MergeRequest" (not JSON, so taken as is)

        Quote a value as JSON to make it a string (mind the shell: <info>--filter 'ref="42"'</info>).
        <info>null</info>, numbers with a fraction or exponent, arrays and objects are rejected.
        HELP;

    /**
     * One `name=value` entry of `--filter` or `--variable`: the name
     * trimmed, the value typed by {@see self::parseMapValue()}.
     *
     * @return array{string, string|int|bool}
     *
     * @throws \InvalidArgumentException for an entry without `=` or name
     */
    public static function parseMapEntry(string $entry, string $option): array
    {
        $position = strpos($entry, '=');
        $name = false === $position ? '' : trim(substr($entry, 0, $position));
        if ('' === $name) {
            throw new \InvalidArgumentException(\sprintf('--%s must be name=value, "%s" given.', $option, $entry));
        }

        return [$name, self::parseMapValue(substr($entry, $position + 1), $option, $name)];
    }

    /**
     * The typed value of a map entry: a JSON string, integer or boolean is
     * decoded (`"42"` is the string, `42` the integer, `true` the boolean);
     * a value that is not JSON is the plain (trimmed) string.
     *
     * @throws \InvalidArgumentException for JSON null, a float, an array or an object
     */
    public static function parseMapValue(string $value, string $option, string $name): string|int|bool
    {
        $value = trim($value);
        try {
            $decoded = json_decode($value, false, 512, \JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return $value;
        }
        if (\is_string($decoded) || \is_int($decoded) || \is_bool($decoded)) {
            return $decoded;
        }

        throw new \InvalidArgumentException(\sprintf('--%s %s: the value must be a string, an integer or a boolean; quote it as JSON to pass it as a string (%s="%s").', $option, $name, $name, $value));
    }

    /**
     * The map of repeated `--filter`/`--variable` values. A single empty
     * value (`--filter=`) is the empty map.
     *
     * @param list<string> $entries
     *
     * @return array<string, string|int|bool>
     *
     * @throws \InvalidArgumentException for an invalid or repeated entry
     */
    public static function parseMap(array $entries, string $option): array
    {
        if (1 === \count($entries) && '' === trim($entries[0])) {
            return [];
        }

        $map = [];
        foreach ($entries as $entry) {
            [$name, $value] = self::parseMapEntry($entry, $option);
            if (\array_key_exists($name, $map)) {
                throw new \InvalidArgumentException(\sprintf('--%s: "%s" is given more than once.', $option, $name));
            }
            $map[$name] = $value;
        }

        return $map;
    }

    /**
     * The map in the notation of the options: `name=<JSON value>`, comma
     * separated; `-` for the empty map.
     *
     * @param array<mixed> $map
     */
    public static function formatMap(array $map): string
    {
        if ([] === $map) {
            return '-';
        }
        $entries = [];
        foreach ($map as $name => $value) {
            $entries[] = $name.'='.json_encode($value, \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE);
        }

        return implode(', ', $entries);
    }

    /**
     * The detail rows of a route, every field.
     *
     * @return list<array{string, string}>
     */
    public static function routeRows(WebhookRoute $route): array
    {
        return [
            ['id', (string) $route->getId()],
            ['endpoint', self::formatEndpoint($route->getEndpoint())],
            ['name', $route->getName()],
            ['eventType', $route->getEventType() ?? 'any'],
            ['filters', self::formatMap($route->getFilters())],
            ['processDefinitionKey', $route->getProcessDefinitionKey()],
            ['variables', self::formatMap($route->getVariables())],
            ['agent', $route->getAgent() ?? '-'],
            ['priority', (string) $route->getPriority()],
            ['active', $route->isActive() ? 'true' : 'false'],
            ['createdAt', self::formatTime($route->getCreatedAt())],
            ['updatedAt', self::formatTime($route->getUpdatedAt())],
        ];
    }

    public static function formatEndpoint(?WebhookEndpoint $endpoint): string
    {
        return null === $endpoint ? '-' : \sprintf('%s (%s)', $endpoint->getSlug(), $endpoint->getId());
    }

    /** The option `--endpoint` that scopes the route argument to an endpoint. */
    protected function addEndpointScopeOption(): void
    {
        // No shortcut: `-e` is the application's global --env.
        $this->addOption('endpoint', null, InputOption::VALUE_REQUIRED, 'Slug or UUID of the endpoint; required to address the route by its name');
    }

    /**
     * The route of the argument `route` (full UUID, or name with
     * `--endpoint`).
     *
     * @throws \InvalidArgumentException when the endpoint or route is not found
     */
    protected function resolveRoute(InputInterface $input): WebhookRoute
    {
        $reference = trim((string) $input->getArgument('route'));
        $endpointReference = self::stringOption($input, 'endpoint');
        $endpoint = null === $endpointReference ? null : $this->requireEndpoint($endpointReference);

        $route = null;
        if (Uuid::isValid($reference)) {
            $found = $this->entityManager->find(WebhookRoute::class, Uuid::fromString($reference));
            if ($found instanceof WebhookRoute && (null === $endpoint || $found->getEndpoint() === $endpoint)) {
                $route = $found;
            }
        }
        if (null === $route && null !== $endpoint && '' !== $reference) {
            $found = $this->entityManager->getRepository(WebhookRoute::class)->findOneBy(['endpoint' => $endpoint, 'name' => $reference]);
            $route = $found instanceof WebhookRoute ? $found : null;
        }

        if (null === $route) {
            throw new \InvalidArgumentException(null === $endpoint && !Uuid::isValid($reference)
                ? \sprintf('Webhook route "%s" not found; address a route by its UUID, or by its name with --endpoint.', $reference)
                : \sprintf('Webhook route "%s" not found%s.', $reference, null === $endpoint ? '' : \sprintf(' at endpoint "%s"', $endpoint->getSlug())));
        }

        return $route;
    }

    /**
     * @throws \InvalidArgumentException when there is no such endpoint
     */
    protected function requireEndpoint(string $reference): WebhookEndpoint
    {
        return $this->findEndpoint($reference)
            ?? throw new \InvalidArgumentException(\sprintf('Webhook endpoint "%s" not found.', $reference));
    }
}
