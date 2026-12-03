<?php

// file generated with AI assistance: Claude Code - 2026-12-03 23:10:12 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\Tests\Support;

use Symfony\Component\HttpFoundation\Request;

/**
 * The Basecamp 4 deliveries under `tests/Fixtures/basecamp4/`, one YAML
 * file per delivery, loaded through a {@see FixtureSet}:
 *
 *     # file generated with AI assistance: …
 *     # Basecamp 4 delivery, built from the API documentation: <what it is>
 *     origin: documented (<source of the shape>) | derived from <fixture> (<what changed>)
 *     headers: {Content-Type: …, User-Agent: Basecamp3 Webhook, X-Request-Id: …}
 *     body: |
 *       { pretty-printed JSON in the documented shape }
 *
 * No real Basecamp delivery was recorded: the `documented` files follow
 * the payload and headers of the Basecamp API documentation (bc3-api,
 * `sections/webhooks.md`) with every value invented; `derived` files
 * change single values of one of them (other actor, edit and trash kinds,
 * a missing id, kind or creator, ids as strings). Basecamp sends no secret
 * header: the secret travels in the path ({@see self::SECRET}). The
 * identities below are the ones the files use.
 */
final class Basecamp4Fixtures
{
    public const string DIR = __DIR__.'/../Fixtures/basecamp4';

    /** The secret path segment of every request (the endpoint secret of the matrix). */
    public const string SECRET = 'fixture-secret-basecamp4-Hq7Zr2Wm9Tx4Lc8Np3Vb6K';

    /** The endpoint's own identity: the bot user. */
    public const string BOT_ID = '88000900';
    public const string BOT_NAME = 'Agent Example';

    /** The author of the documented deliveries (on the allowlist of the matrix). */
    public const string ANN_ID = '88000031';
    /** Another user: author of `message-created-other-actor` and `comment-reused-bot-name`. */
    public const string OTHER_ID = '88000032';

    /** The project (`recording.bucket.id`) of every fixture. */
    public const int PROJECT_ID = 70200001;

    /** The free-text fields of a Basecamp payload ({@see self::texts()}). */
    public const array TEXT_KEYS = ['title', 'content', 'bio'];

    private static ?FixtureSet $set = null;

    /** The fixture files of {@see self::DIR}. */
    public static function set(): FixtureSet
    {
        return self::$set ??= new FixtureSet(self::DIR, 'Basecamp 4');
    }

    /**
     * The delivery as a request to the parser, with the secret path segment
     * as the intake passes it.
     *
     * @param array<string, string|null> $headers    header overrides
     * @param string|null                $pathSecret the secret path segment; null: none
     */
    public static function request(string $name, array $headers = [], ?string $pathSecret = self::SECRET): Request
    {
        return self::set()->request($name, '/webhook/basecamp4', null, $headers, pathSecret: $pathSecret);
    }

    /**
     * The free texts of a payload (titles, HTML content, bios): what must
     * never leave the stored payload.
     *
     * @param array<mixed> $payload
     *
     * @return list<string>
     */
    public static function texts(array $payload): array
    {
        return FixtureSet::texts($payload, self::TEXT_KEYS);
    }
}
