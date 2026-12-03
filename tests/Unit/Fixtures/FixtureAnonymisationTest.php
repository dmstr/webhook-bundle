<?php

// file generated with AI assistance: Claude Code - 2026-12-03 22:09:30 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\Tests\Unit\Fixtures;

use Dmstr\Webhook\Tests\Support\GitlabFixtures;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Yaml\Yaml;

/**
 * Guards the anonymisation of the fixtures under `tests/Fixtures/`, which
 * are derived from real deliveries but published with this package.
 *
 * Layer 1, always on: structural rules every fixture file must meet,
 * without naming any real value (the package is public, so the rules may
 * not contain what they guard against): only neutral hosts in URLs, SSH
 * remotes, e-mail addresses and the `X-Gitlab-Instance` header; no
 * placeholder that a source writes for a redacted value; no avatar
 * service; ASCII only; every fixture says whether it is captured or
 * derived; every token is a fixture token.
 *
 * Layer 2, local only: with the environment variable
 * {@see self::CAPTURES_ENV} pointing to a directory of raw captures (files
 * `*.txt` with a `=== HEADERS ===` and a `=== BODY ===` section, the body as
 * JSON), every value of those captures (string values, numbers of four or
 * more digits, UUIDs, SHAs, URL hosts and URL path segments, header values)
 * that is not on {@see self::STRUCTURAL} must not occur in any fixture.
 * Without the variable the test is skipped. Run it in the container with
 * the directory mounted read-only, e.g.
 * `docker compose run --rm -v <dir>:/captures:ro -e WEBHOOK_RAW_CAPTURES_DIR=/captures …`.
 */
final class FixtureAnonymisationTest extends TestCase
{
    public const string CAPTURES_ENV = 'WEBHOOK_RAW_CAPTURES_DIR';

    private const string FIXTURES = __DIR__.'/../../Fixtures';

    /** Hosts a fixture may name; any other host fails. */
    private const array ALLOWED_HOSTS = ['example.com', 'gitlab.example.com'];

    /**
     * Values of the captures that are structural constants of the source
     * (event names, enum values, product strings, field defaults), not data
     * of a person, a project or an installation. Shorter values than
     * {@see self::MIN_LENGTH} are not compared at all.
     */
    private const array STRUCTURAL = [
        'application/json', 'GitLab/15.11.13',
        'Note Hook', 'Confidential Note Hook', 'Merge Request Hook', 'Tag Push Hook',
        'note', 'confidential_note', 'merge_request', 'tag_push',
        'MergeRequest', 'Issue', 'DiscussionNote', 'ProjectLabel',
        'open', 'opened', 'update', 'approved', 'unknown',
        'preparing', 'unchecked', 'checking', 'cannot_be_merged', 'broken_status',
        '0000000000000000000000000000000000000000',
        // URL path keywords of the source.
        'avatar', 'merge_requests', 'issues', 'commit',
    ];
    private const int MIN_LENGTH = 4;

    /**
     * @return iterable<string, array{string}>
     */
    public static function fixtureFiles(): iterable
    {
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(self::FIXTURES, \FilesystemIterator::SKIP_DOTS));
        $files = [];
        foreach ($iterator as $file) {
            if ($file instanceof \SplFileInfo && $file->isFile()) {
                $files[] = $file->getPathname();
            }
        }
        sort($files);
        foreach ($files as $file) {
            yield substr($file, \strlen(self::FIXTURES) + 1) => [$file];
        }
    }

    public function testThereAreGitlabFixtures(): void
    {
        self::assertGreaterThanOrEqual(19, \count(GitlabFixtures::names()));
    }

    #[DataProvider('fixtureFiles')]
    public function testLayer1StructuralRules(string $file): void
    {
        $content = (string) file_get_contents($file);
        self::assertSame([], self::structuralViolations($content), basename($file));
    }

    #[DataProvider('fixtureFiles')]
    public function testLayer1GitlabFixtureShape(string $file): void
    {
        if (!str_starts_with(basename(\dirname($file)), 'gitlab') || !str_ends_with($file, '.yaml')) {
            self::markTestSkipped('Not a GitLab fixture.');
        }
        $content = (string) file_get_contents($file);
        self::assertMatchesRegularExpression('/\A# file generated with AI assistance: Claude Code - \d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2} UTC\n/', $content);

        $data = Yaml::parse($content);
        self::assertIsArray($data);
        self::assertSame(['origin', 'headers', 'body'], array_keys($data));
        self::assertMatchesRegularExpression('/^(captured|derived from [a-z0-9-]+ \(.+\))$/', $data['origin']);
        if (str_starts_with($data['origin'], 'derived from ')) {
            $source = explode(' ', $data['origin'])[2];
            self::assertFileExists(\dirname($file).'/'.$source.'.yaml', 'derived from an existing fixture');
        }
        self::assertSame(GitlabFixtures::TOKEN, $data['headers']['X-Gitlab-Token'] ?? null);
        self::assertSame('https://gitlab.example.com', $data['headers']['X-Gitlab-Instance'] ?? null);
        self::assertMatchesRegularExpression('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/', $data['headers']['X-Gitlab-Event-UUID'] ?? '');
        self::assertIsArray(json_decode($data['body'], true, 512, \JSON_THROW_ON_ERROR));
    }

    /**
     * The structural rules catch what they must: proven on samples that
     * break each rule once (none of them a real value).
     */
    public function testLayer1RulesFireOnBrokenSamples(): void
    {
        $samples = [
            'redaction placeholder' => '"email": "[REDACTED]"',
            'avatar service' => '"avatar_url": "https://www.gravatar.com/avatar/0?s=80"',
            'other host' => '"web_url": "https://git.other-host.test/group/project"',
            'other ssh host' => '"url": "git@code.other-host.test:group/project.git"',
            'other e-mail domain' => '"email": "someone@mail.other-host.test"',
            'other instance' => "X-Gitlab-Instance: 'https://gitlab.other-host.test'",
            'not ASCII' => '"name": "J'."\u{fc}".'rgen"',
        ];
        foreach ($samples as $name => $sample) {
            self::assertNotSame([], self::structuralViolations($sample), $name);
        }
        self::assertSame([], self::structuralViolations('"web_url": "https://gitlab.example.com/a/b", "email": "ann@example.com", "note": "@agent-example hi"'));
    }

    public function testLayer2NoValueOfTheRawCapturesInAnyFixture(): void
    {
        $directory = getenv(self::CAPTURES_ENV);
        if (!\is_string($directory) || '' === $directory) {
            self::markTestSkipped(\sprintf('Set %s to a directory of raw captures (local only, never committed) to compare the fixtures against them.', self::CAPTURES_ENV));
        }
        $captures = glob(rtrim($directory, '/').'/*.txt') ?: [];
        self::assertNotSame([], $captures, 'No raw captures (*.txt) in '.$directory);

        $values = [];
        foreach ($captures as $capture) {
            $values += self::captureValues((string) file_get_contents($capture));
        }
        $fixtures = [];
        foreach (self::fixtureFiles() as [$file]) {
            $fixtures[basename($file)] = (string) file_get_contents($file);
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
     * @return list<string> the broken rules
     */
    private static function structuralViolations(string $content): array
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
            if (!\in_array($host, self::ALLOWED_HOSTS, true)) {
                $violations[] = 'host not on the allow-list: '.$host;
            }
        }

        return $violations;
    }

    /**
     * Every comparable value of one raw capture.
     *
     * @return array<string, true>
     */
    private static function captureValues(string $capture): array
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
                if (\strlen($candidate) < self::MIN_LENGTH || \in_array($candidate, self::STRUCTURAL, true)) {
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
