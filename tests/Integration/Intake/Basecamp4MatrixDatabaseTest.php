<?php

// file generated with AI assistance: Claude Code - 2026-12-03 23:23:18 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\Tests\Integration\Intake;

use Dmstr\Webhook\Model\EndpointMode;
use Dmstr\Webhook\Tests\Support\Basecamp4Fixtures;
use Dmstr\Webhook\Tests\Support\Basecamp4Matrix;
use Dmstr\Webhook\Tests\Support\FixtureMatrix;
use Dmstr\Webhook\Tests\Support\FixtureSequenceTests;
use Dmstr\Webhook\Tests\Support\IntakeCase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

/**
 * The Basecamp 4 rows of {@see Basecamp4Matrix} against the database (CI
 * only, on PostgreSQL and MySQL), through the real kernel with the
 * `basecamp4` adapter enabled and the secret in the path
 * `POST /webhook/{slug}/{secret}`: every row in both modes, the sequences
 * of several deliveries (retries with other headers, deliveries without id
 * or kind, edits and trash of one message, the rate limit per actor,
 * through the shared runner {@see FixtureSequenceTests}), and an unknown
 * slug. The same without database:
 * {@see \Dmstr\Webhook\Tests\Unit\Intake\Basecamp4MatrixUnitTest}.
 */
#[Group('database')]
final class Basecamp4MatrixDatabaseTest extends IntakeMatrixDatabaseTestCase
{
    use FixtureSequenceTests;

    protected const string PREFIX = 'test-webhook-basecamp4-';

    /**
     * @return iterable<string, array{IntakeCase}>
     */
    public static function rows(): iterable
    {
        yield from Basecamp4Matrix::rows();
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

    protected static function fixtureMatrix(): FixtureMatrix
    {
        return Basecamp4Matrix::matrix();
    }

    protected static function fixtureSequences(): iterable
    {
        return Basecamp4Matrix::sequences();
    }

    public function testAnUnknownSlugIs404(): void
    {
        $slug = static::PREFIX.'unknown-'.bin2hex(random_bytes(4));
        $set = Basecamp4Fixtures::set();

        $response = $this->deliver($slug, $set->headers('message-created'), $set->body('message-created'), Basecamp4Fixtures::SECRET);

        self::assertSame(404, $response->getStatusCode());
        self::assertSame([], $this->eventRows($slug));
    }
}
