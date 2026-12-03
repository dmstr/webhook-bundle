<?php

// file generated with AI assistance: Claude Code - 2026-12-03 22:54:37 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\Tests\Support;

use Dmstr\Webhook\Intake\WebhookIntake;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Yaml\Yaml;

/**
 * The anonymised deliveries of one source under `tests/Fixtures/<source>/`,
 * one YAML file per delivery, with the keys {@see self::KEYS}:
 *
 *     # file generated with AI assistance: …
 *     # <source and version> delivery, anonymised: <what it is>
 *     origin: captured | documented (<source of the shape>) | derived from <fixture> (<what changed>)
 *     headers: {Content-Type: …, …}
 *     body: |
 *       { pretty-printed JSON, the field names, nesting and types of a real delivery }
 *
 * `captured` files keep the structure of a real delivery with neutral
 * values; `documented` files follow the payload a source documents, every
 * value invented, for sources without recorded deliveries; `derived` files
 * change single values of another fixture of the same source ({@see self::ORIGIN_PATTERN}, {@see self::derivedFrom()}).
 * A source's own class (e.g. {@see GitlabFixtures}) holds one instance and
 * the identities its files use.
 */
final class FixtureSet
{
    /** The keys of a fixture file, in this order. */
    public const array KEYS = ['origin', 'headers', 'body'];

    /** The `origin` of a fixture: captured, documented (built from the source's documentation), or derived from another fixture of the same source. */
    public const string ORIGIN_PATTERN = '/^(captured|documented \(.+\)|derived from [a-z0-9-]+ \(.+\))$/';

    /** @var array<string, array{origin: string, headers: array<string, string>, body: string}> by file path */
    private static array $loaded = [];

    /**
     * @param string $dir   the fixture directory of the source
     * @param string $label the source's name in messages, e.g. `GitLab`
     */
    public function __construct(
        public readonly string $dir,
        public readonly string $label,
    ) {
    }

    /**
     * The fixture names (file names without `.yaml`), sorted.
     *
     * @return list<string>
     */
    public function names(): array
    {
        $names = array_map(static fn (string $file): string => basename($file, '.yaml'), glob($this->dir.'/*.yaml') ?: []);
        sort($names);

        return $names;
    }

    /**
     * @return array{origin: string, headers: array<string, string>, body: string}
     */
    public function load(string $name): array
    {
        $file = $this->dir.'/'.$name.'.yaml';
        if (!isset(self::$loaded[$file])) {
            $data = Yaml::parseFile($file);
            if (!\is_array($data) || !\is_string($data['origin'] ?? null) || !\is_array($data['headers'] ?? null) || !\is_string($data['body'] ?? null)) {
                throw new \UnexpectedValueException(\sprintf('The %s fixture "%s" needs the keys origin, headers and body.', $this->label, $name));
            }
            self::$loaded[$file] = [
                'origin' => $data['origin'],
                'headers' => array_map(strval(...), $data['headers']),
                'body' => $data['body'],
            ];
        }

        return self::$loaded[$file];
    }

    public function body(string $name): string
    {
        return $this->load($name)['body'];
    }

    /**
     * The decoded body.
     *
     * @return array<mixed>
     */
    public function payload(string $name): array
    {
        $payload = json_decode($this->body($name), true, 512, \JSON_THROW_ON_ERROR);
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
    public function headers(string $name, array $overrides = []): array
    {
        return array_filter(array_merge($this->load($name)['headers'], $overrides), static fn (?string $value): bool => null !== $value);
    }

    /**
     * The delivery as a request to the parser, with the endpoint handle and
     * the secret path segment as the intake passes them.
     *
     * @param string                     $uri        the request URI, e.g. `/webhook/gitlab`
     * @param array<string, string|null> $headers    header overrides
     * @param string|null                $body       another raw body
     * @param string|null                $pathSecret the secret path segment; null: none
     */
    public function request(string $name, string $uri, ?string $handle, array $headers = [], ?string $body = null, ?string $pathSecret = null): Request
    {
        $request = Request::create($uri, 'POST', content: $body ?? $this->body($name));
        foreach ($this->headers($name, $headers) as $header => $value) {
            $request->headers->set($header, $value);
        }
        $request->attributes->set(WebhookIntake::ENDPOINT_HANDLE_ATTRIBUTE, $handle);
        if (null !== $pathSecret) {
            $request->attributes->set(WebhookIntake::PATH_SECRET_ATTRIBUTE, $pathSecret);
        }

        return $request;
    }

    /**
     * The free texts of a payload under the given keys (at any depth, at
     * least four characters, trimmed, unique): what must never leave the
     * stored payload.
     *
     * @param array<mixed> $payload
     * @param list<string> $keys    the source's text fields, e.g. `note`, `title`
     *
     * @return list<string>
     */
    public static function texts(array $payload, array $keys): array
    {
        $texts = [];
        array_walk_recursive($payload, static function (mixed $value, int|string $key) use (&$texts, $keys): void {
            if (\in_array($key, $keys, true) && \is_string($value) && \strlen(trim($value)) >= 4) {
                $texts[] = trim($value);
            }
        });

        return array_values(array_unique($texts));
    }

    /** The fixture an `origin` is derived from; null for a captured or documented one. */
    public static function derivedFrom(string $origin): ?string
    {
        return str_starts_with($origin, 'derived from ') ? explode(' ', $origin)[2] : null;
    }
}

// - revised 2026-12-03 (origin `documented` for fixtures built from a source's documentation)
