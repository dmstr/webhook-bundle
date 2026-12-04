<?php

// file generated with AI assistance: Claude Code - 2026-12-04 16:45:30 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\Tests\Unit\DependencyInjection;

use Dmstr\Webhook\DependencyInjection\OptionalLibraries;
use Gitlab\Client as GitlabClient;
use PHPUnit\Framework\TestCase;

/**
 * A suggested library counts as installed when its marker class exists and
 * is not ignored. No kernel, no database.
 */
final class OptionalLibrariesTest extends TestCase
{
    public function testAnAutoloadableMarkerClassIsInstalled(): void
    {
        self::assertTrue(new OptionalLibraries()->installed(GitlabClient::class));
    }

    public function testAMissingMarkerClassIsNotInstalled(): void
    {
        /** @var class-string $missing */
        $missing = 'Dmstr\\Webhook\\Tests\\Unit\\DependencyInjection\\NoSuchLibraryClient';

        self::assertFalse(new OptionalLibraries()->installed($missing));
    }

    public function testAnIgnoredMarkerClassIsNotInstalled(): void
    {
        $libraries = new OptionalLibraries([GitlabClient::class]);

        self::assertFalse($libraries->installed(GitlabClient::class));
        self::assertTrue($libraries->installed(TestCase::class));
    }
}
