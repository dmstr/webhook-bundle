<?php

// file generated with AI assistance: Claude Code - 2026-12-03 22:09:30 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\Tests\Unit\Fixtures;

use Dmstr\Webhook\Tests\Support\Basecamp4Fixtures;
use Dmstr\Webhook\Tests\Support\FixtureSet;
use Dmstr\Webhook\Tests\Support\GitlabFixtures;
use Dmstr\Webhook\Tests\Support\GitlabReplyFixtures;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Yaml\Yaml;

/**
 * Guards the anonymisation of the fixtures under `tests/Fixtures/`, which
 * are derived from real deliveries (or, for Basecamp 4, built from the
 * source's documentation) and published with this package. Every
 * source with fixtures is one entry of {@see self::sources()}; every
 * fixture file belongs to one of them.
 *
 * Layer 1, always on: structural rules every fixture file must meet,
 * without naming any real value (the package is public, so the rules may
 * not contain what they guard against): only the source's neutral hosts in
 * URLs, SSH remotes, e-mail addresses and headers such as
 * `X-Gitlab-Instance`; no placeholder that a source writes for a redacted
 * value; no avatar service; ASCII only; every fixture says whether it is
 * captured, documented or derived; the source's headers carry fixture values only
 * (e.g. every token is a fixture token).
 *
 * Layer 2, local only: with the source's environment variable
 * (`capturesEnv`, for GitLab `WEBHOOK_RAW_CAPTURES_DIR`) pointing to a
 * directory of raw captures (files `*.txt` with a `=== HEADERS ===` and a
 * `=== BODY ===` section, the body as JSON), every value of those captures
 * (string values, numbers of four or more digits, UUIDs, SHAs, URL hosts
 * and URL path segments, header values) that is not one of the source's
 * `structural` values must not occur in any fixture. Without the variable
 * the test of that source is skipped. Run it in the container with the
 * directory mounted read-only, e.g.
 * `docker compose run --rm -v <dir>:/captures:ro -e WEBHOOK_RAW_CAPTURES_DIR=/captures …`.
 */
final class FixtureAnonymisationTest extends TestCase
{
    private const string FIXTURES = __DIR__.'/../../Fixtures';

    /** Shorter values of a capture are not compared at all. */
    private const int MIN_LENGTH = 4;

    /**
     * The sources with fixtures; adding a source means adding one entry:
     *  - `fixtures`: its {@see FixtureSet},
     *  - `minFixtures`: the least number of fixture files,
     *  - `allowedHosts`: the hosts a fixture may name; any other host fails,
     *  - `headers`: headers every fixture carries with exactly this value,
     *  - `headerPatterns`: headers every fixture carries matching this
     *    regular expression,
     *  - `cleanSample`: a fixture line the structural rules accept,
     *  - `capturesEnv`: the environment variable of the raw captures
     *    directory (layer 2),
     *  - `structural`: values of the captures that are structural constants
     *    of the source (event names, enum values, product strings, field
     *    defaults, URL path keywords), not data of a person, a project or
     *    an installation.
     *
     * @return array<string, array{fixtures: FixtureSet, minFixtures: int, allowedHosts: list<string>, headers: array<string, string>, headerPatterns: array<string, string>, cleanSample: string, capturesEnv: string, structural: list<string>}>
     */
    private static function sources(): array
    {
        return [
            'gitlab' => [
                'fixtures' => GitlabFixtures::set(),
                'minFixtures' => 19,
                'allowedHosts' => ['example.com', 'gitlab.example.com'],
                'headers' => [
                    'X-Gitlab-Token' => GitlabFixtures::TOKEN,
                    'X-Gitlab-Instance' => 'https://gitlab.example.com',
                ],
                'headerPatterns' => [
                    'X-Gitlab-Event-UUID' => '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/',
                ],
                'cleanSample' => '"web_url": "https://gitlab.example.com/a/b", "email": "ann@example.com", "note": "@agent-example hi"',
                'capturesEnv' => 'WEBHOOK_RAW_CAPTURES_DIR',
                'structural' => [
                    'application/json', 'GitLab/15.11.13',
                    'Note Hook', 'Confidential Note Hook', 'Merge Request Hook', 'Tag Push Hook',
                    'note', 'confidential_note', 'merge_request', 'tag_push',
                    'MergeRequest', 'Issue', 'DiscussionNote', 'ProjectLabel',
                    'open', 'opened', 'update', 'approved', 'unknown',
                    'preparing', 'unchecked', 'checking', 'cannot_be_merged', 'broken_status',
                    '0000000000000000000000000000000000000000',
                    // URL path keywords of the source.
                    'avatar', 'merge_requests', 'issues', 'commit',
                ],
            ],
            // REST API responses of the reply client, built from the GitLab
            // v15.11.0 documentation and source code: every fixture is
            // documented, every value invented; layer 2 runs only once
            // captures exist.
            'gitlab-reply' => [
                'fixtures' => GitlabReplyFixtures::set(),
                'minFixtures' => 8,
                'allowedHosts' => ['example.com', 'gitlab.example.com'],
                'headers' => [
                    'Content-Type' => 'application/json',
                ],
                'headerPatterns' => [],
                'cleanSample' => '"web_url": "https://gitlab.example.com/agent-example", "email": "agent-example@example.com", "body": "Sample reply of the agent."',
                'capturesEnv' => 'WEBHOOK_RAW_CAPTURES_DIR_GITLAB_REPLY',
                'structural' => [
                    'application/json', 'MergeRequest', 'Issue', 'DiscussionNote', 'active',
                    '404 Discussion Not Found', '400 Bad request - Discussion can not be replied to.',
                    // URL path keywords of the source.
                    'avatar', 'uploads', 'system', 'user', 'merge_requests', 'issues', 'discussions', 'notes',
                ],
            ],
            // No recorded deliveries: every fixture is documented or derived,
            // every value invented; layer 2 runs only once captures exist.
            'basecamp4' => [
                'fixtures' => Basecamp4Fixtures::set(),
                'minFixtures' => 17,
                'allowedHosts' => ['basecamp.example.com', 'example.com'],
                'headers' => [
                    'Content-Type' => 'application/json',
                    'User-Agent' => 'Basecamp3 Webhook',
                ],
                'headerPatterns' => [
                    'X-Request-Id' => '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/',
                ],
                'cleanSample' => '"app_url": "https://basecamp.example.com/4107733/buckets/70200001/messages/62000001", "avatar_url": "https://basecamp.example.com/4107733/people/88000031/avatar", "email_address": "ann@example.com", "content": "<div>Sample <a href=\\"https://example.com/a\\">link</a></div>"',
                'capturesEnv' => 'WEBHOOK_RAW_CAPTURES_DIR_BASECAMP4',
                'structural' => [
                    'application/json', 'Basecamp3 Webhook',
                    'Message', 'Comment', 'Kanban::Card', 'Kanban::Column', 'Kanban::Step', 'Message::Board',
                    'Todo', 'Todolist', 'Document', 'Upload', 'Question', 'Schedule::Entry', 'Vault',
                    'Project', 'User', 'Agent', 'active', 'archived', 'trashed', 'Etc/UTC',
                    'message_created', 'message_content_updated', 'message_title_updated', 'message_trashed',
                    'comment_created', 'kanban_card_created', 'kanban_card_moved', 'todo_created', 'todo_completed',
                    'notified_recipient_ids',
                    // URL path keywords of the source.
                    'buckets', 'messages', 'message_boards', 'comments', 'card_tables', 'cards', 'columns',
                    'recordings', 'subscription', 'people', 'avatar', 'todos', 'todolists', 'webhooks',
                ],
            ],
        ];
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function sourceNames(): iterable
    {
        foreach (array_keys(self::sources()) as $source) {
            yield $source => [$source];
        }
    }

    /**
     * Every fixture file of every source, by its path under `tests/Fixtures/`.
     *
     * @return iterable<string, array{string, string}>
     */
    public static function fixtureFiles(): iterable
    {
        $root = (string) realpath(self::FIXTURES);
        foreach (self::sources() as $source => $definition) {
            foreach (self::filesUnder($definition['fixtures']->dir) as $file) {
                yield substr($file, \strlen($root) + 1) => [$source, $file];
            }
        }
    }

    public function testEveryFixtureFileBelongsToASource(): void
    {
        $owned = array_map(static fn (array $row): string => $row[1], iterator_to_array(self::fixtureFiles(), false));
        sort($owned);

        self::assertSame(self::filesUnder(self::FIXTURES), $owned);
    }

    #[DataProvider('sourceNames')]
    public function testThereAreFixtures(string $source): void
    {
        $definition = self::sources()[$source];
        self::assertGreaterThanOrEqual($definition['minFixtures'], \count($definition['fixtures']->names()));
    }

    #[DataProvider('fixtureFiles')]
    public function testLayer1StructuralRules(string $source, string $file): void
    {
        $content = (string) file_get_contents($file);
        self::assertSame([], self::structuralViolations($content, self::sources()[$source]['allowedHosts']), basename($file));
    }

    #[DataProvider('fixtureFiles')]
    public function testLayer1FixtureShape(string $source, string $file): void
    {
        if (!str_ends_with($file, '.yaml')) {
            self::markTestSkipped('Not a YAML fixture.');
        }
        $definition = self::sources()[$source];
        $content = (string) file_get_contents($file);
        self::assertMatchesRegularExpression('/\A# file generated with AI assistance: Claude Code - \d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2} UTC\n/', $content);

        $data = Yaml::parse($content);
        self::assertIsArray($data);
        self::assertSame(FixtureSet::KEYS, array_keys($data));
        self::assertMatchesRegularExpression(FixtureSet::ORIGIN_PATTERN, $data['origin']);
        $derivedFrom = FixtureSet::derivedFrom($data['origin']);
        if (null !== $derivedFrom) {
            self::assertFileExists(\dirname($file).'/'.$derivedFrom.'.yaml', 'derived from an existing fixture');
        }
        foreach ($definition['headers'] as $header => $value) {
            self::assertSame($value, $data['headers'][$header] ?? null, $header);
        }
        foreach ($definition['headerPatterns'] as $header => $pattern) {
            self::assertMatchesRegularExpression($pattern, $data['headers'][$header] ?? '', $header);
        }
        self::assertIsArray(json_decode($data['body'], true, 512, \JSON_THROW_ON_ERROR));
    }

    /**
     * The structural rules catch what they must: proven on samples that
     * break each rule once (none of them a real value), with the hosts of
     * each source.
     */
    #[DataProvider('sourceNames')]
    public function testLayer1RulesFireOnBrokenSamples(string $source): void
    {
        $definition = self::sources()[$source];
        $samples = [
            'redaction placeholder' => '"email": "[REDACTED]"',
            'avatar service' => '"avatar_url": "https://www.gravatar.com/avatar/0?s=80"',
            'other host' => '"web_url": "https://git.other-host.test/group/project"',
            'other ssh host' => '"url": "git@code.other-host.test:group/project.git"',
            'other e-mail domain' => '"email": "someone@mail.other-host.test"',
            'other instance' => "X-Gitlab-Instance: 'https://gitlab.other-host.test'",
            'not ASCII' => '"name": "J'."\u{fc}".'rgen"',
            // Basecamp forms: avatar and app URLs, e-mail address fields, HTML content.
            'avatar on another host' => '"avatar_url": "https://assets.other-host.test/4107733/people/1/avatar"',
            'app URL on another host' => '"app_url": "https://app.other-host.test/4107733/buckets/1/messages/2"',
            'API URL on another host' => '"url": "https://api.other-host.test/4107733/buckets/1/messages/2.json"',
            'e-mail address field' => '"email_address": "someone@other-host.test"',
            'link in HTML content' => '"content": "<div><a href=\\"https://www.other-host.test/x\\">x</a></div>"',
            'e-mail in HTML content' => '"content": "<div>Write to someone@other-host.test</div>"',
            'not ASCII in HTML content' => '"content": "<div>Caf'."\u{e9}".'</div>"',
        ];
        foreach ($samples as $name => $sample) {
            self::assertNotSame([], self::structuralViolations($sample, $definition['allowedHosts']), $name);
        }
        self::assertSame([], self::structuralViolations($definition['cleanSample'], $definition['allowedHosts']));
    }

    /**
     * The captures of one source against the fixtures of every source.
     */
    #[DataProvider('sourceNames')]
    public function testLayer2NoValueOfTheRawCapturesInAnyFixture(string $source): void
    {
        $definition = self::sources()[$source];
        $directory = getenv($definition['capturesEnv']);
        if (!\is_string($directory) || '' === $directory) {
            self::markTestSkipped(\sprintf('Set %s to a directory of raw captures (local only, never committed) to compare the fixtures against them.', $definition['capturesEnv']));
        }
        $captures = glob(rtrim($directory, '/').'/*.txt') ?: [];
        self::assertNotSame([], $captures, 'No raw captures (*.txt) in '.$directory);

        $values = [];
        foreach ($captures as $capture) {
            $values += self::captureValues((string) file_get_contents($capture), $definition['structural']);
        }
        // By path under tests/Fixtures/: sources may use the same file names.
        $root = (string) realpath(self::FIXTURES);
        $fixtures = [];
        foreach (self::filesUnder(self::FIXTURES) as $file) {
            $fixtures[substr($file, \strlen($root) + 1)] = (string) file_get_contents($file);
        }

        $found = [];
        foreach (array_keys($values) as $value) {
            $value = (string) $value;
            // A whole token: a captured "capture" does not match "captured".
            $pattern = ctype_digit($value)
                ? '/(?<![0-9])'.$value.'(?![0-9])/'
                : '/(?<![A-Za-z0-9_])'.preg_quote($value, '/').'(?![A-Za-z0-9_])/i';
            foreach ($fixtures as $name => $content) {
                if (1 === preg_match($pattern, $content)) {
                    $found[] = $name.': '.$value;
                }
            }
        }

        self::assertSame([], $found, 'Values of the raw captures in fixtures');
        self::assertGreaterThan(50, \count($values), 'values compared');
    }

    /**
     * The files under a directory, recursively, as real paths, sorted.
     *
     * @return list<string>
     */
    private static function filesUnder(string $directory): array
    {
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator((string) realpath($directory), \FilesystemIterator::SKIP_DOTS));
        $files = [];
        foreach ($iterator as $file) {
            if ($file instanceof \SplFileInfo && $file->isFile()) {
                $files[] = $file->getPathname();
            }
        }
        sort($files);

        return $files;
    }

    /**
     * @param list<string> $allowedHosts
     *
     * @return list<string> the broken rules
     */
    private static function structuralViolations(string $content, array $allowedHosts): array
    {
        $violations = [];
        if (str_contains($content, '[REDACTED]')) {
            $violations[] = 'redaction placeholder instead of a neutral value';
        }
        if (1 === preg_match('/gravatar/i', $content)) {
            $violations[] = 'avatar service URL';
        }
        if (1 === preg_match('/[^\x00-\x7F]/', $content)) {
            $violations[] = 'non-ASCII text (fixtures use neutral English values)';
        }
        $hosts = [];
        preg_match_all('~[a-z][a-z0-9+.-]*://(?:[^@/\s"\']*@)?([^/:\s"\'?#]+)~i', $content, $urls);
        preg_match_all('~\bgit@([^:\s"\']+):~i', $content, $ssh);
        preg_match_all('~[A-Za-z0-9._%+-]+@([A-Za-z0-9-]+(?:\.[A-Za-z0-9-]+)*\.[A-Za-z]{2,})~', $content, $mails);
        foreach ([...$urls[1], ...$ssh[1], ...$mails[1]] as $host) {
            $hosts[strtolower($host)] = true;
        }
        foreach (array_keys($hosts) as $host) {
            if (!\in_array($host, $allowedHosts, true)) {
                $violations[] = 'host not on the allow-list: '.$host;
            }
        }

        return $violations;
    }

    /**
     * Every comparable value of one raw capture.
     *
     * @param list<string> $structural the source's structural values, not compared
     *
     * @return array<string, true>
     */
    private static function captureValues(string $capture, array $structural): array
    {
        $headers = '';
        $body = $capture;
        if (preg_match('/=== HEADERS ===\R(.*?)\R=== BODY ===\R(.*)\z/s', $capture, $match)) {
            [, $headers, $body] = $match;
        }

        $strings = [];
        foreach (preg_split('/\R/', $headers) ?: [] as $line) {
            if (str_contains($line, ':')) {
                $strings[] = trim(explode(':', $line, 2)[1]);
            }
        }
        $decoded = json_decode($body, true);
        if (\is_array($decoded)) {
            array_walk_recursive($decoded, static function (mixed $value) use (&$strings): void {
                if (\is_string($value) || \is_int($value)) {
                    $strings[] = (string) $value;
                }
            });
        }

        $values = [];
        foreach ($strings as $string) {
            $candidates = [$string];
            // Parts that identify on their own: URL hosts and path segments,
            // UUIDs, SHAs, numbers of four or more digits, e-mail parts.
            if (preg_match('~^[a-z][a-z0-9+.-]*://([^/:?#]+)(/[^?#]*)?~i', $string, $url)) {
                $candidates[] = $url[1];
                foreach (explode('/', $url[2] ?? '') as $segment) {
                    $candidates[] = $segment;
                }
            }
            if (preg_match('~^[^@\s]+@([^:\s]+):(.+)$~', $string, $ssh)) {
                $candidates[] = $ssh[1];
                $candidates = [...$candidates, ...explode('/', $ssh[2])];
            }
            preg_match_all('/[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}|\b[0-9a-f]{40}\b|(?<![\w.-])@[\w.-]*\w/i', $string, $parts);
            $candidates = [...$candidates, ...$parts[0], ...array_map(static fn (string $mention): string => substr($mention, 1), array_filter($parts[0], static fn (string $part): bool => str_starts_with($part, '@')))];
            // Numbers inside a string, except the parts of a timestamp (the
            // whole timestamp is compared as a string).
            if (1 !== preg_match('/^\d{4}-\d{2}-\d{2}/', $string)) {
                preg_match_all('/(?<![0-9])[0-9]{4,}(?![0-9])/', $string, $numbers);
                $candidates = [...$candidates, ...$numbers[0]];
            }

            foreach ($candidates as $candidate) {
                $candidate = trim($candidate);
                $candidate = preg_replace('/\.git$/', '', $candidate) ?? $candidate;
                if (\strlen($candidate) < self::MIN_LENGTH || \in_array($candidate, $structural, true)) {
                    continue;
                }
                if (ctype_digit($candidate) && \strlen($candidate) < 4) {
                    continue;
                }
                $values[$candidate] = true;
            }
        }

        return $values;
    }
}

// - revised 2026-12-03 (sources as entries of one definition per source)
// - revised 2026-12-03 (Basecamp 4 source: documented fixtures, its headers, hosts and broken samples)
// - revised 2026-12-04 (GitLab reply source: documented REST API responses of the reply client)
