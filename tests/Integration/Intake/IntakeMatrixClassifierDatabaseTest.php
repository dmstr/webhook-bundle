<?php

// file generated with AI assistance: Claude Code - 2026-12-08 10:00:35 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\Tests\Integration\Intake;

use Dmstr\Webhook\Model\EndpointMode;
use Dmstr\Webhook\Tests\Kernel\TestKernel;
use Dmstr\Webhook\Tests\Support\IntakeCase;
use Dmstr\Webhook\Tests\Support\IntakeMatrix;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\HttpKernel\KernelInterface;

/**
 * The rows of {@see IntakeMatrix} that need a classifier available, against
 * the database (CI only, on PostgreSQL and MySQL), in the kernel with the
 * host's classifier agent ({@see TestKernel::ENV_CLASSIFIER}): the rows
 * {@see IntakeMatrixDatabaseTest} skips because its kernel has none. The
 * classify message stays on the in-memory transport; the worker side runs
 * in {@see \Dmstr\Webhook\Tests\Integration\Classifier\ClassifierWorkerDatabaseTest}.
 */
#[Group('database')]
final class IntakeMatrixClassifierDatabaseTest extends IntakeMatrixDatabaseTestCase
{
    protected const string PREFIX = 'test-webhook-matrix-classifier-';

    /**
     * @return iterable<string, array{IntakeCase}>
     */
    public static function rows(): iterable
    {
        foreach (IntakeMatrix::rows() as $label => [$case]) {
            if ($case->classifierAvailable) {
                yield $label => [$case];
            }
        }
    }

    #[DataProvider('rows')]
    public function testModeProcess(IntakeCase $case): void
    {
        $this->check($case, EndpointMode::Process);
    }

    #[DataProvider('rows')]
    public function testModeHandler(IntakeCase $case): void
    {
        $this->check($case, EndpointMode::Handler);
    }

    /**
     * @param array<string, mixed> $options
     */
    protected static function createKernel(array $options = []): KernelInterface
    {
        return parent::createKernel($options + ['environment' => TestKernel::ENV_CLASSIFIER]);
    }
}
