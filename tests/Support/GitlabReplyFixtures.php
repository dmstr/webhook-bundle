<?php

// file generated with AI assistance: Claude Code - 2026-12-04 16:36:53 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\Tests\Support;

use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * The GitLab 15.11 REST API responses the reply client gets, under
 * `tests/Fixtures/gitlab-reply/`, one YAML file per response, loaded through
 * a {@see FixtureSet} (`headers` are the response headers, `body` the
 * response body):
 *
 *     # file generated with AI assistance: …
 *     # GitLab 15.11 REST API response, documented: <request, status, what it is>
 *     origin: documented (GitLab v15.11.0 REST API documentation and source code, not captured)
 *     headers: {Content-Type: application/json}
 *     body: |
 *       { pretty-printed JSON in the shape of the API entity }
 *
 * None is captured: the shapes follow the documentation and the source code
 * (`lib/api/notes.rb`, `lib/api/discussions.rb`, `lib/api/entities/note.rb`,
 * `lib/api/entities/user_public.rb`) of GitLab tag `v15.11.0`, every value is
 * invented. The HTTP status of each response is {@see self::STATUS}; the
 * identities below are the ones the files and the reply tests use.
 */
final class GitlabReplyFixtures
{
    public const string DIR = __DIR__.'/../Fixtures/gitlab-reply';

    /** The `base_url` of the reply connection. */
    public const string BASE_URL = 'https://gitlab.example.com';

    /** The plain token of the reply connection; distinctive, so a leak is found by substring. */
    public const string TOKEN = 'fixture-token-gitlab-reply-Zq8Wv3Kd7Tn2Lr5Xm9Ph4';

    /** The token's user: the endpoint's bot. */
    public const int BOT_ID = 900;
    public const string BOT_HANDLE = 'agent-example';

    public const int PROJECT_ID = 101;
    public const string PROJECT_PATH = 'example-group/sample-project';
    public const int MERGE_REQUEST_IID = 12;
    public const int ISSUE_IID = 3;

    /** A thread (several notes). */
    public const string DISCUSSION_ID = '3c8e1f4a9b2d7e6f0a5c1b8d4e7f2a9c6b3d0e1f';
    /** A single note without a thread (`individual_note: true`). */
    public const string INDIVIDUAL_NOTE_DISCUSSION_ID = '7f2a9c6b3d0e1f3c8e1f4a9b2d7e6f0a5c1b8d4e';

    /** The HTTP status of each fixture. */
    public const array STATUS = [
        'current-user' => 200,
        'discussion-not-found' => 404,
        'discussion-not-repliable' => 400,
        'discussion-reply-individual-note' => 201,
        'discussion-reply-issue' => 201,
        'discussion-reply-merge-request' => 201,
        'note-issue' => 201,
        'note-merge-request' => 201,
    ];

    private static ?FixtureSet $set = null;

    /** The fixture files of {@see self::DIR}. */
    public static function set(): FixtureSet
    {
        return self::$set ??= new FixtureSet(self::DIR, 'GitLab reply');
    }

    /**
     * The decoded body.
     *
     * @return array<mixed>
     */
    public static function payload(string $name): array
    {
        return self::set()->payload($name);
    }

    /** The fixture as a response of the HTTP fake, with its status and headers. */
    public static function response(string $name): MockResponse
    {
        $headers = [];
        foreach (self::set()->headers($name) as $header => $value) {
            $headers[] = $header.': '.$value;
        }

        return new MockResponse(self::set()->body($name), [
            'http_code' => self::STATUS[$name] ?? throw new \OutOfBoundsException(\sprintf('No status for the GitLab reply fixture "%s".', $name)),
            'response_headers' => $headers,
        ]);
    }
}
