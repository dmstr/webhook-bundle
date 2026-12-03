<?php

// file generated with AI assistance: Claude Code - 2026-12-03 20:20:45 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\Tests\Unit\Intake;

use Dmstr\Webhook\Model\EndpointMode;
use Dmstr\Webhook\Tests\Support\IntakeCase;
use Dmstr\Webhook\Tests\Support\IntakeHarness;
use Dmstr\Webhook\Tests\Support\IntakeMatrix;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Every row of {@see IntakeMatrix} in both endpoint modes, without kernel
 * and database ({@see IntakeHarness}): exact status and reason, route,
 * number of writes, hand-over exactly once with the payload unchanged or
 * none, and the duplicate of the same request. The same rows against the
 * database are {@see \Dmstr\Webhook\Tests\Integration\Intake\IntakeMatrixDatabaseTest}.
 */
final class IntakeMatrixUnitTest extends TestCase
{
    /**
     * @return iterable<string, array{IntakeCase}>
     */
    public static function rows(): iterable
    {
        yield from IntakeMatrix::rows();
    }

    #[DataProvider('rows')]
    public function testModeProcess(IntakeCase $case): void
    {
        new IntakeHarness($this)->check($case, EndpointMode::Process);
    }

    #[DataProvider('rows')]
    public function testModeHandler(IntakeCase $case): void
    {
        new IntakeHarness($this)->check($case, EndpointMode::Handler);
    }
}
