<?php

// file generated with AI assistance: Claude Code - 2026-12-03 22:54:37 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\Tests\Support;

/**
 * The building block of a source's intake matrix rows over its fixtures
 * ({@see FixtureSet}): the source's default endpoint configuration (see
 * {@see IntakeCase} for the keys), merged with the overrides of a row, and
 * the secret path segment every request carries (for sources that verify
 * {@see \Dmstr\Webhook\Adapter\VerificationStrategy::PathSecret}; null for
 * none). A source's own class (e.g. {@see GitlabMatrix}) holds one instance
 * and yields its rows and sequences.
 */
final readonly class FixtureMatrix
{
    /**
     * @param array<string, mixed> $endpoint   the default endpoint configuration of every row
     * @param string|null          $pathSecret the secret path segment of every request; null: none
     */
    public function __construct(
        public FixtureSet $fixtures,
        public array $endpoint,
        public ?string $pathSecret = null,
    ) {
    }

    /**
     * The default endpoint configuration with the overrides of a row.
     *
     * @param array<string, mixed> $overrides
     *
     * @return array<string, mixed>
     */
    public function endpoint(array $overrides = []): array
    {
        return $overrides + $this->endpoint;
    }

    /**
     * A row: a fixture delivered to an endpoint.
     *
     * @param array<string, mixed>       $endpoint   endpoint overrides
     * @param array<string, string|null> $headers    header overrides (null removes)
     * @param string|false|null          $pathSecret another secret path segment; null: none; false: the matrix's own
     */
    public function case(string $fixture, IntakeExpectation $process, IntakeExpectation $handler, array $endpoint = [], array $headers = [], string|false|null $pathSecret = false): IntakeCase
    {
        return new IntakeCase(
            $this->endpoint($endpoint),
            $this->fixtures->headers($fixture, $headers),
            $this->fixtures->body($fixture),
            $process,
            $handler,
            false === $pathSecret ? $this->pathSecret : $pathSecret,
        );
    }

    /**
     * A case carrying only the endpoint of a sequence (for
     * {@see IntakeHarness::endpointFor()} and its database twin).
     *
     * @param array<string, mixed> $endpoint
     */
    public function endpointCase(array $endpoint): IntakeCase
    {
        return new IntakeCase($this->endpoint($endpoint), [], '', IntakeExpectation::noEvent(), IntakeExpectation::noEvent());
    }
}
