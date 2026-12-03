<?php

// file generated with AI assistance: Claude Code - 2026-12-03 23:16:05 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\Tests\Support;

use Dmstr\Webhook\Entity\WebhookEndpoint;
use Dmstr\Webhook\Model\EndpointMode;

/**
 * The sequences of {@see FixtureSequenceTests} without kernel and
 * database: each sequence on a fresh {@see IntakeHarness}. For unit tests
 * (a {@see \PHPUnit\Framework\TestCase}); the test class still names its
 * source's matrix and sequences.
 */
trait IntakeHarnessSequences
{
    use FixtureSequenceTests;

    private ?IntakeHarness $sequenceHarness = null;
    private ?WebhookEndpoint $sequenceEndpoint = null;

    protected function createSequenceEndpoint(IntakeCase $case, EndpointMode $mode): string
    {
        $this->sequenceHarness = new IntakeHarness($this);
        $slug = 'sequence-'.$mode->value;
        [$this->sequenceEndpoint] = $this->sequenceHarness->endpointFor($case, $mode, $slug);

        return $slug;
    }

    /**
     * @param array<string, string> $headers
     */
    protected function deliverInSequence(string $slug, array $headers, string $body, ?string $pathSecret): int
    {
        \assert(null !== $this->sequenceHarness);

        return $this->sequenceHarness->deliver($slug, $headers, $body, $pathSecret)->statusCode();
    }

    /**
     * @return list<array{string, string|null}>
     */
    protected function sequenceEvents(string $slug): array
    {
        \assert(null !== $this->sequenceHarness && null !== $this->sequenceEndpoint);

        return array_map(static fn (array $row): array => [$row['status'], $row['reason']], $this->sequenceHarness->store->rowsOf($this->sequenceEndpoint));
    }
}
