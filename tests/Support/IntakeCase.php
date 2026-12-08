<?php

// file generated with AI assistance: Claude Code - 2026-12-03 20:20:45 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\Tests\Support;

use Dmstr\Webhook\Model\EndpointMode;
use Dmstr\Webhook\Tests\Kernel\ContextTestAdapter;

/**
 * One row of a data-driven intake matrix: the endpoint configuration, one
 * request (headers, raw body, optional secret path segment) and the
 * expected result in each endpoint mode. A runner creates a fresh endpoint
 * per row and mode, sends the request once and compares
 * ({@see IntakeHarness::check()} without database,
 * {@see \Dmstr\Webhook\Tests\Integration\Intake\IntakeMatrixDatabaseTest}
 * against the database).
 *
 * Endpoint configuration keys (all optional):
 *  - `sourceType` (default {@see ContextTestAdapter::SOURCE}),
 *  - `secret` (default {@see self::SECRET}; use the token the request
 *    carries, e.g. the `X-Gitlab-Token` of a fixture),
 *  - `actorId`, `actorHandle`, `allowedActorIds` (list of strings),
 *    `actorRateLimit`, `rateLimit`, `ipAllowlist`, `active`,
 *    `classifierAgent`, `classifierRateLimit`,
 *  - `routes`: list of `['name' => …, 'eventType' => …|null, 'filters' =>
 *    [...], 'priority' => int, 'active' => bool]`; the expectation names
 *    the route.
 *
 * Adding a row for a new source: register the adapter in
 * {@see \Dmstr\Webhook\Tests\Kernel\TestKernel::ADAPTERS} (and as a service
 * there) and in {@see IntakeHarness::adapters()}, then yield
 * `new IntakeCase(['sourceType' => 'gitlab', 'secret' => $token, …],
 * $headers, $rawBody, process: IntakeExpectation::…, handler:
 * IntakeExpectation::…)` from a static data provider.
 *
 * {@see self::$classifierAvailable} says whether the intake runs with a
 * classifier available in the container (the classifier fallback of the
 * mode `process`); the default is without, as in a container without one.
 */
final readonly class IntakeCase
{
    /** Default endpoint secret; {@see self::headers()} sends it. */
    public const string SECRET = 'intake-matrix-secret-0123456789abcdefghij';

    /**
     * @param array<string, mixed>  $endpoint endpoint configuration (see the class comment)
     * @param array<string, string> $headers  request headers
     * @param string                $body     raw request body
     */
    public function __construct(
        public array $endpoint,
        public array $headers,
        public string $body,
        public IntakeExpectation $process,
        public IntakeExpectation $handler,
        public ?string $pathSecret = null,
        public bool $classifierAvailable = false,
    ) {
    }

    /**
     * A case of the {@see ContextTestAdapter} with the default secret.
     *
     * @param array<string, mixed> $endpoint
     */
    public static function context(array $endpoint, string $body, IntakeExpectation $process, IntakeExpectation $handler, bool $classifierAvailable = false): self
    {
        return new self($endpoint, self::headers(), $body, $process, $handler, classifierAvailable: $classifierAvailable);
    }

    /**
     * The token header of the {@see ContextTestAdapter} (and of `passthrough`).
     *
     * @return array<string, string>
     */
    public static function headers(string $secret = self::SECRET): array
    {
        return [ContextTestAdapter::TOKEN_HEADER => $secret, 'Content-Type' => 'application/json'];
    }

    public function expectation(EndpointMode $mode): IntakeExpectation
    {
        return EndpointMode::Handler === $mode ? $this->handler : $this->process;
    }

    public function secret(): string
    {
        $secret = $this->endpoint['secret'] ?? self::SECRET;

        return \is_string($secret) ? $secret : self::SECRET;
    }

    public function sourceType(): string
    {
        $source = $this->endpoint['sourceType'] ?? ContextTestAdapter::SOURCE;

        return \is_string($source) ? $source : ContextTestAdapter::SOURCE;
    }

    /**
     * @return list<array{name: string, eventType: string|null, filters: array<string, string|int|bool>, priority: int, active: bool}>
     */
    public function routes(): array
    {
        $routes = [];
        foreach (\is_array($this->endpoint['routes'] ?? null) ? $this->endpoint['routes'] : [] as $route) {
            $routes[] = [
                'name' => (string) $route['name'],
                'eventType' => $route['eventType'] ?? null,
                'filters' => $route['filters'] ?? [],
                'priority' => (int) ($route['priority'] ?? 0),
                'active' => (bool) ($route['active'] ?? true),
            ];
        }

        return $routes;
    }

    /**
     * The endpoint fields other than slug, source type, mode, secret and
     * routes, as the admin API takes them.
     *
     * @return array<string, mixed>
     */
    public function endpointFields(): array
    {
        return array_diff_key($this->endpoint, array_flip(['sourceType', 'secret', 'routes', 'mode', 'slug']));
    }
}

// - revised 2026-12-08 (classifier keys and availability of a case)
