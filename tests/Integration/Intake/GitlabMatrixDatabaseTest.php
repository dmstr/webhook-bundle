<?php

// file generated with AI assistance: Claude Code - 2026-12-03 22:07:45 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\Tests\Integration\Intake;

use Dmstr\Webhook\Model\EndpointMode;
use Dmstr\Webhook\Tests\Support\FixtureMatrix;
use Dmstr\Webhook\Tests\Support\FixtureSequenceTests;
use Dmstr\Webhook\Tests\Support\GitlabFixtures;
use Dmstr\Webhook\Tests\Support\GitlabMatrix;
use Dmstr\Webhook\Tests\Support\IntakeCase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

/**
 * The GitLab rows of {@see GitlabMatrix} against the database (CI only, on
 * PostgreSQL and MySQL), through the real kernel with the `gitlab` adapter
 * enabled: every row in both modes, the sequences of several deliveries
 * (edit next to its original, retry with a new delivery UUID, other actions
 * on one merge request, the accepted collision, create and delete of a tag,
 * the rate limit per actor, through the shared runner
 * {@see FixtureSequenceTests}), and an unknown slug. The same without
 * database: {@see \Dmstr\Webhook\Tests\Unit\Intake\GitlabMatrixUnitTest}.
 */
#[Group('database')]
final class GitlabMatrixDatabaseTest extends IntakeMatrixDatabaseTestCase
{
    use FixtureSequenceTests;

    protected const string PREFIX = 'test-webhook-gitlab-';

    /**
     * @return iterable<string, array{IntakeCase}>
     */
    public static function rows(): iterable
    {
        yield from GitlabMatrix::rows();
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
        return GitlabMatrix::matrix();
    }

    protected static function fixtureSequences(): iterable
    {
        return GitlabMatrix::sequences();
    }

    public function testAnUnknownSlugIs404(): void
    {
        $slug = static::PREFIX.'unknown-'.bin2hex(random_bytes(4));

        $response = $this->deliver($slug, GitlabFixtures::headers('note-merge-request-mention'), GitlabFixtures::body('note-merge-request-mention'));

        self::assertSame(404, $response->getStatusCode());
        self::assertSame([], $this->eventRows($slug));
    }
}

// - revised 2026-12-03 (sequences through the shared runner FixtureSequenceTests)
