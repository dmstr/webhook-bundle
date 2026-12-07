<?php

// file generated with AI assistance: Claude Code - 2026-12-07 11:54:23 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\Tests\Unit\Adapter;

use Dmstr\Webhook\Adapter\GitlabParser;
use Dmstr\Webhook\Adapter\TriggeringNoteTextInterface;
use Dmstr\Webhook\Tests\Support\GitlabFixtures;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The capability {@see TriggeringNoteTextInterface} of the GitLab adapter:
 * the raw note text of a stored note payload, null for everything else.
 */
final class GitlabTriggeringNoteTextTest extends TestCase
{
    public function testTheAdapterHasTheCapability(): void
    {
        self::assertInstanceOf(TriggeringNoteTextInterface::class, new GitlabParser());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function noteFixtures(): iterable
    {
        yield 'merge request note' => ['note-merge-request-mention'];
        yield 'issue note' => ['note-issue-mention'];
        yield 'thread reply' => ['note-thread-reply'];
    }

    #[DataProvider('noteFixtures')]
    public function testReturnsTheRawNoteTextOfANote(string $fixture): void
    {
        $expected = GitlabFixtures::payload($fixture)['object_attributes']['note'];

        self::assertIsString($expected);
        self::assertSame($expected, new GitlabParser()->triggeringNoteText(GitlabFixtures::body($fixture)));
    }

    public function testTheTextIsUnmodified(): void
    {
        $text = "  @agent-example   what does\n\n  `/close` do?  \n";

        self::assertSame($text, new GitlabParser()->triggeringNoteText(self::notePayload($text)));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function withoutText(): iterable
    {
        yield 'invalid JSON' => ['{"object_kind": "note", '];
        yield 'empty payload' => [''];
        yield 'JSON scalar' => ['"note"'];
        yield 'JSON list' => ['[1, 2]'];
        yield 'merge request hook' => [GitlabFixtures::body('merge-request-open')];
        yield 'tag push hook' => [GitlabFixtures::body('tag-push-create')];
        yield 'push hook' => [GitlabFixtures::body('push')];
        yield 'note without object_attributes' => [json_encode(['object_kind' => 'note'], \JSON_THROW_ON_ERROR)];
        yield 'object_attributes not an object' => [json_encode(['object_kind' => 'note', 'object_attributes' => 'x'], \JSON_THROW_ON_ERROR)];
        yield 'missing note text' => [json_encode(['object_kind' => 'note', 'object_attributes' => ['id' => 1]], \JSON_THROW_ON_ERROR)];
        yield 'null note text' => [self::notePayload(null)];
        yield 'empty note text' => [self::notePayload('')];
        yield 'whitespace-only note text' => [self::notePayload(" \n\t ")];
        yield 'Unicode whitespace-only note text' => [self::notePayload("\u{00A0}\u{2003}\u{200B}")];
        yield 'note text not a string' => [self::notePayload(42)];
        yield 'text under another kind' => [json_encode(['object_kind' => 'issue', 'object_attributes' => ['note' => 'hello']], \JSON_THROW_ON_ERROR)];
        yield 'deeply nested JSON' => [str_repeat('[', 600).str_repeat(']', 600)];
    }

    #[DataProvider('withoutText')]
    public function testReturnsNullWithoutANoteText(string $payload): void
    {
        self::assertNull(new GitlabParser()->triggeringNoteText($payload));
    }

    private static function notePayload(mixed $note): string
    {
        $payload = GitlabFixtures::payload('note-merge-request-mention');
        $payload['object_attributes']['note'] = $note;

        return json_encode($payload, \JSON_THROW_ON_ERROR);
    }
}
