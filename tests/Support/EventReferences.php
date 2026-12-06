<?php

// file generated with AI assistance: Claude Code - 2026-12-05 22:57:47 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\Tests\Support;

use Dmstr\Webhook\Model\Reference;
use PHPUnit\Framework\Assert;

/**
 * The reference columns of `webhook_event` (kind and id per role of the
 * event context) for the store and intake tests with and without database:
 * the column names, the expected columns of a GitLab note fixture, and the
 * check that no column holds a text of the payload.
 */
final class EventReferences
{
    /** The reference columns of `webhook_event`, in table order. */
    public const array COLUMNS = [
        'project_kind',
        'project_id',
        'target_kind',
        'target_id',
        'note_kind',
        'note_id',
        'discussion_kind',
        'discussion_id',
    ];

    /**
     * The reference columns of a row (an in-memory or fetched one), in the
     * order of {@see self::COLUMNS}.
     *
     * @param array<string, mixed> $row
     *
     * @return array<string, mixed>
     */
    public static function of(array $row): array
    {
        $columns = [];
        foreach (self::COLUMNS as $column) {
            Assert::assertArrayHasKey($column, $row);
            $columns[$column] = $row[$column];
        }

        return $columns;
    }

    /**
     * No reference: every column null.
     *
     * @return array<string, null>
     */
    public static function none(): array
    {
        return array_fill_keys(self::COLUMNS, null);
    }

    /**
     * The expected reference columns of a GitLab note fixture about the
     * target of $targetKind with the `iid` $targetIid, in the order of
     * {@see self::COLUMNS}.
     *
     * @return array<string, string>
     */
    public static function gitlabNote(string $fixture, string $targetKind, int $targetIid): array
    {
        $note = GitlabFixtures::payload($fixture)['object_attributes'];

        return [
            'project_kind' => Reference::PROJECT,
            'project_id' => (string) GitlabFixtures::PROJECT_ID,
            'target_kind' => $targetKind,
            'target_id' => (string) $targetIid,
            'note_kind' => Reference::NOTE,
            'note_id' => (string) $note['id'],
            'discussion_kind' => Reference::DISCUSSION,
            'discussion_id' => (string) $note['discussion_id'],
        ];
    }

    /**
     * None of the reference columns contains a text of the GitLab fixture's
     * payload (note body, titles, descriptions).
     *
     * @param array<string, mixed> $references
     */
    public static function assertNoGitlabText(array $references, string $fixture): void
    {
        $texts = GitlabFixtures::texts(GitlabFixtures::payload($fixture));
        Assert::assertNotSame([], $texts, $fixture.' has texts to check');
        foreach ($references as $column => $value) {
            foreach ($texts as $text) {
                Assert::assertStringNotContainsString($text, \is_scalar($value) ? (string) $value : '', $column);
            }
        }
    }
}
