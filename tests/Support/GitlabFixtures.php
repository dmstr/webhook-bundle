<?php

// file generated with AI assistance: Claude Code - 2026-12-03 21:58:02 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\Tests\Support;

use Dmstr\Webhook\Adapter\GitlabParser;
use Dmstr\Webhook\Intake\WebhookIntake;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Yaml\Yaml;

/**
 * The anonymised GitLab 15.11 deliveries under `tests/Fixtures/gitlab/`,
 * one YAML file per delivery:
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

    /** @var array<string, array{origin: string, headers: array<string, string>, body: string}> */
    private static array $loaded = [];

    /**
     * The fixture names (file names without `.yaml`), sorted.
     *
     * @return list<string>
     */
    public static function names(): array
    {
        $names = array_map(static fn (string $file): string => basename($file, '.yaml'), glob(self::DIR.'/*.yaml') ?: []);
        sort($names);

        return $names;
    }

    /**
     * @return array{origin: string, headers: array<string, string>, body: string}
     */
    public static function load(string $name): array
    {
        if (!isset(self::$loaded[$name])) {
            $data = Yaml::parseFile(self::DIR.'/'.$name.'.yaml');
            if (!\is_array($data) || !\is_string($data['origin'] ?? null) || !\is_array($data['headers'] ?? null) || !\is_string($data['body'] ?? null)) {
                throw new \UnexpectedValueException(\sprintf('The GitLab fixture "%s" needs the keys origin, headers and body.', $name));
            }
            self::$loaded[$name] = [
                'origin' => $data['origin'],
                'headers' => array_map(strval(...), $data['headers']),
                'body' => $data['body'],
            ];
        }

        return self::$loaded[$name];
    }

    public static function body(string $name): string
    {
        return self::load($name)['body'];
    }

    /**
     * The decoded body.
     *
     * @return array<mixed>
     */
    public static function payload(string $name): array
    {
        $payload = json_decode(self::body($name), true, 512, \JSON_THROW_ON_ERROR);
        \assert(\is_array($payload));

        return $payload;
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
        return array_filter(array_merge(self::load($name)['headers'], $overrides), static fn (?string $value): bool => null !== $value);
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
        $request = Request::create('/webhook/gitlab', 'POST', content: $body ?? self::body($name));
        foreach (self::headers($name, $headers) as $header => $value) {
            $request->headers->set($header, $value);
        }
        $request->attributes->set(WebhookIntake::ENDPOINT_HANDLE_ATTRIBUTE, $handle);

        return $request;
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
        $texts = [];
        array_walk_recursive($payload, static function (mixed $value, int|string $key) use (&$texts): void {
            if (\in_array($key, ['note', 'description', 'title', 'message'], true) && \is_string($value) && \strlen(trim($value)) >= 4) {
                $texts[] = trim($value);
            }
        });

        return array_values(array_unique($texts));
    }

    /** The `X-Gitlab-Event` of a fixture. */
    public static function hook(string $name): string
    {
        return self::load($name)['headers'][GitlabParser::EVENT_HEADER];
    }
}
