<?php

// file generated with AI assistance: Claude Code - 2026-12-03 21:58:02 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\Tests\Support;

use Dmstr\Webhook\Adapter\GitlabParser;
use Symfony\Component\HttpFoundation\Request;

/**
 * The anonymised GitLab 15.11 deliveries under `tests/Fixtures/gitlab/`,
 * one YAML file per delivery, loaded through a {@see FixtureSet}:
 *
 *     # file generated with AI assistance: …
 *     # GitLab 15.11 delivery, anonymised: <what it is>
 *     origin: captured | derived from <fixture> (<what changed>)
 *     headers: {Content-Type: …, X-Gitlab-Event: …, X-Gitlab-Token: …, X-Gitlab-Event-UUID: …}
 *     body: |
 *       { pretty-printed JSON, the field names, nesting and types of a real delivery }
 *
 * `captured` files keep the structure of a real delivery with neutral
 * values; `derived` files change single values of a captured one, for cases
 * GitLab 15.11 does not deliver (edits, system notes, the bot's own note)
 * or that need another actor. The identities below are the ones the files
 * use.
 */
final class GitlabFixtures
{
    public const string DIR = __DIR__.'/../Fixtures/gitlab';

    /** The `X-Gitlab-Token` of every fixture (the endpoint secret of the matrix). */
    public const string TOKEN = 'fixture-token-gitlab-7Qm2Xv9Lr4Tn8Kp3Wd6Hs1';

    /** The endpoint's own identity: the bot user. */
    public const string BOT_ID = '900';
    public const string BOT_HANDLE = 'agent-example';

    /** The author of the captured deliveries (on the allowlist of the matrix). */
    public const string ANN_ID = '31';
    /** Another user, never the author of a fixture. */
    public const string OTHER_ID = '32';

    public const int PROJECT_ID = 101;
    public const string PROJECT_PATH = 'example-group/sample-project';
    public const int MERGE_REQUEST_IID = 12;
    public const int ISSUE_IID = 3;

    /** The free-text fields of a GitLab payload ({@see self::texts()}). */
    public const array TEXT_KEYS = ['note', 'description', 'title', 'message'];

    private static ?FixtureSet $set = null;

    /** The fixture files of {@see self::DIR}. */
    public static function set(): FixtureSet
    {
        return self::$set ??= new FixtureSet(self::DIR, 'GitLab');
    }

    /**
     * The fixture names (file names without `.yaml`), sorted.
     *
     * @return list<string>
     */
    public static function names(): array
    {
        return self::set()->names();
    }

    /**
     * @return array{origin: string, headers: array<string, string>, body: string}
     */
    public static function load(string $name): array
    {
        return self::set()->load($name);
    }

    public static function body(string $name): string
    {
        return self::set()->body($name);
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

    /**
     * The headers of a fixture; an override with the value null removes the
     * header.
     *
     * @param array<string, string|null> $overrides
     *
     * @return array<string, string>
     */
    public static function headers(string $name, array $overrides = []): array
    {
        return self::set()->headers($name, $overrides);
    }

    /**
     * The delivery as a request to the parser, with the endpoint handle as
     * the intake passes it.
     *
     * @param array<string, string|null> $headers header overrides
     * @param string|null                $body    another raw body
     */
    public static function request(string $name, ?string $handle = self::BOT_HANDLE, array $headers = [], ?string $body = null): Request
    {
        return self::set()->request($name, '/webhook/gitlab', $handle, $headers, $body);
    }

    /**
     * The free texts of a payload (note bodies, titles, descriptions, commit
     * messages): what must never leave the stored payload.
     *
     * @param array<mixed> $payload
     *
     * @return list<string>
     */
    public static function texts(array $payload): array
    {
        return FixtureSet::texts($payload, self::TEXT_KEYS);
    }

    /** The `X-Gitlab-Event` of a fixture. */
    public static function hook(string $name): string
    {
        return self::load($name)['headers'][GitlabParser::EVENT_HEADER];
    }
}

// - revised 2026-12-03 (loading through the source-neutral FixtureSet)
