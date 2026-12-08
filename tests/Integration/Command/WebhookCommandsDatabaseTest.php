<?php

// file generated with AI assistance: Claude Code - 2026-11-30 21:46:11 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\Tests\Integration\Command;

use Dmstr\Webhook\Entity\WebhookEndpoint;
use Dmstr\Webhook\Entity\WebhookEvent;
use Dmstr\Webhook\Entity\WebhookRoute;
use Dmstr\Webhook\Secret\WebhookEndpointSecrets;
use Dmstr\Webhook\Tests\Kernel\FilterAttributesTestAdapter;
use Dmstr\Webhook\Tests\Kernel\TestDatabase;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Uid\Uuid;

/**
 * The `webhook:*` console twins in the kernel against the database (group `database`):
 * the commands are registered, a create stores the secret encrypted and
 * prints only the mask, the slug uniqueness of the API applies, a rotation
 * stamps `secretChangedAt`, the audit entries never contain the secret or
 * its ciphertext, a delete takes the events with it, and the event list and
 * detail never show the payload; the classifier rate limit of an endpoint
 * (default, set, kept, rejected) and the route origin, filter attributes
 * (detail only) and the status `classifying` of events. The `webhook:route:*` twins: a route's
 * lifecycle with the filter check against the adapter, the unique name per
 * endpoint and the audit entries; an endpoint delete takes its routes.
 *
 * Endpoints carry the slug prefix {@see PREFIX} and are removed by SQL,
 * together with their audit entries and (by cascade) their events
 * ({@see TestDatabase::removeEndpoints()}, portable between PostgreSQL and
 * MySQL).
 */
#[Group('database')]
final class WebhookCommandsDatabaseTest extends KernelTestCase
{
    private const string PREFIX = 'test-webhook-command-';
    private const string SECRET = 'command-secret-0123456789abcdefghijklmno';
    private const string ROTATED = 'command-rotated-0123456789abcdefghijklmn';
    private const string PAYLOAD = '{"marker":"payload-must-not-be-printed"}';

    protected function setUp(): void
    {
        self::cleanUp();
    }

    protected function tearDown(): void
    {
        self::cleanUp();
        parent::tearDown();
    }

    public function testTheCommandsAreRegistered(): void
    {
        $application = new Application(self::bootKernel());

        foreach (['webhook:endpoint:list', 'webhook:endpoint:show', 'webhook:endpoint:create', 'webhook:endpoint:update', 'webhook:endpoint:delete', 'webhook:event:list', 'webhook:event:show', 'webhook:event:payload', 'webhook:event:prune', 'webhook:route:list', 'webhook:route:show', 'webhook:route:create', 'webhook:route:update', 'webhook:route:delete'] as $name) {
            self::assertTrue($application->has($name), $name);
        }
    }

    public function testCreateRotateAndAuditWithoutTheSecret(): void
    {
        $slug = self::PREFIX.'lifecycle';

        $create = self::runCommand('webhook:endpoint:create', ['slug' => $slug, '--mode' => 'process', '--secret' => self::SECRET, '--ip-allowlist' => '192.0.2.0/24']);
        self::assertSame(Command::SUCCESS, $create->getStatusCode(), $create->getDisplay());
        self::assertStringContainsString(WebhookEndpoint::MASK, $create->getDisplay());
        self::assertStringNotContainsString(self::SECRET, $create->getDisplay());

        $row = self::dbal()->fetchAssociative('SELECT id, secret_ciphertext, secret_changed_at FROM webhook_endpoint WHERE slug = ?', [$slug]);
        self::assertIsArray($row);
        $id = TestDatabase::uuid(self::dbal(), $row['id']);
        $first = (string) $row['secret_ciphertext'];
        self::assertNotSame('', $first);
        self::assertStringNotContainsString(self::SECRET, $first);
        self::assertNotNull($row['secret_changed_at']);
        self::assertSame(self::SECRET, self::secretOf($id));
        self::assertStringNotContainsString($first, $create->getDisplay());

        // secretChangedAt has second precision.
        sleep(1);
        $rotate = self::runCommand('webhook:endpoint:update', ['endpoint' => $slug, '--secret' => self::ROTATED, '--rate-limit' => '5']);
        self::assertSame(Command::SUCCESS, $rotate->getStatusCode(), $rotate->getDisplay());
        self::assertStringContainsString('Secret rotated; secretChangedAt', $rotate->getDisplay());
        self::assertStringNotContainsString(self::ROTATED, $rotate->getDisplay());

        $after = self::dbal()->fetchAssociative('SELECT secret_ciphertext, secret_changed_at, rate_limit FROM webhook_endpoint WHERE id = ?', [$id], ['uuid']);
        self::assertIsArray($after);
        self::assertNotSame($row['secret_changed_at'], $after['secret_changed_at']);
        self::assertSame(5, (int) $after['rate_limit']);
        self::assertSame(self::ROTATED, self::secretOf($id));
        $second = (string) $after['secret_ciphertext'];

        $keep = self::runCommand('webhook:endpoint:update', ['endpoint' => $id, '--secret' => WebhookEndpoint::MASK, '--actor-handle' => 'bot', '--mode' => 'handler']);
        self::assertSame(Command::SUCCESS, $keep->getStatusCode(), $keep->getDisplay());
        self::assertSame($second, self::dbal()->fetchOne('SELECT secret_ciphertext FROM webhook_endpoint WHERE id = ?', [$id], ['uuid']));
        self::assertSame('handler', self::dbal()->fetchOne('SELECT mode FROM webhook_endpoint WHERE id = ?', [$id], ['uuid']));

        $entries = self::dbal()->fetchAllAssociative(
            'SELECT action, data FROM dmstr_log_entries WHERE object_class = ? AND object_id = ? ORDER BY version',
            [WebhookEndpoint::class, $id],
        );
        self::assertSame(['create', 'update', 'update'], array_column($entries, 'action'));
        foreach ($entries as $entry) {
            $data = (string) $entry['data'];
            foreach ([self::SECRET, self::ROTATED, $first, $second, 'secretCiphertext', 'secret_ciphertext'] as $forbidden) {
                self::assertStringNotContainsString($forbidden, $data);
            }
        }
        self::assertStringContainsString('secretChangedAt', (string) $entries[1]['data']);
        self::assertStringContainsString('handler', (string) $entries[2]['data']);

        $show = self::runCommand('webhook:endpoint:show', ['endpoint' => $slug]);
        self::assertSame(Command::SUCCESS, $show->getStatusCode());
        self::assertMatchesRegularExpression('/mode\s+handler/', $show->getDisplay());
        foreach ([self::SECRET, self::ROTATED, $first, $second] as $forbidden) {
            self::assertStringNotContainsString($forbidden, $show->getDisplay());
        }
        $list = self::runCommand('webhook:endpoint:list', []);
        self::assertStringContainsString($slug, $list->getDisplay());
        self::assertStringNotContainsString(self::ROTATED, $list->getDisplay());
    }

    public function testDuplicateSlugAndInvalidValuesAreRejected(): void
    {
        $slug = self::PREFIX.'duplicate';
        self::assertSame(Command::SUCCESS, self::runCommand('webhook:endpoint:create', ['slug' => $slug, '--mode' => 'process', '--secret' => self::SECRET])->getStatusCode());

        $duplicate = self::runCommand('webhook:endpoint:create', ['slug' => $slug, '--mode' => 'process', '--secret' => self::ROTATED]);
        self::assertSame(Command::FAILURE, $duplicate->getStatusCode());
        self::assertStringContainsString('slug:', $duplicate->getDisplay());
        self::assertStringNotContainsString(self::ROTATED, $duplicate->getDisplay());

        $invalid = self::runCommand('webhook:endpoint:update', ['endpoint' => $slug, '--body-cap' => '1048577', '--source-type' => 'not_enabled', '--mode' => 'route']);
        self::assertSame(Command::FAILURE, $invalid->getStatusCode());
        self::assertStringContainsString('bodyCap', $invalid->getDisplay());
        self::assertStringContainsString('sourceType', $invalid->getDisplay());
        self::assertStringContainsString('mode:', $invalid->getDisplay());
        self::assertSame(
            ['body_cap' => null, 'source_type' => 'passthrough', 'mode' => 'process'],
            self::dbal()->fetchAssociative('SELECT body_cap, source_type, mode FROM webhook_endpoint WHERE slug = ?', [$slug]),
        );

        $withoutMode = self::runCommand('webhook:endpoint:create', ['slug' => self::PREFIX.'no-mode', '--secret' => self::SECRET]);
        self::assertSame(Command::FAILURE, $withoutMode->getStatusCode());
        self::assertStringContainsString('mode:', $withoutMode->getDisplay());
        self::assertFalse(self::dbal()->fetchOne('SELECT 1 FROM webhook_endpoint WHERE slug = ?', [self::PREFIX.'no-mode']));
    }

    public function testDeleteTakesTheEventsAndTheEventCommandsHideThePayload(): void
    {
        $slug = self::PREFIX.'events';
        self::assertSame(Command::SUCCESS, self::runCommand('webhook:endpoint:create', ['slug' => $slug, '--mode' => 'process', '--secret' => self::SECRET])->getStatusCode());
        $endpointId = TestDatabase::endpointId(self::dbal(), $slug);
        $eventId = self::insertEvent($endpointId, 'delivery-1');
        self::insertEvent($endpointId, 'delivery-2');

        $list = self::runCommand('webhook:event:list', ['--endpoint' => $slug]);
        self::assertSame(Command::SUCCESS, $list->getStatusCode(), $list->getDisplay());
        self::assertStringContainsString('2 row(s).', $list->getDisplay());
        self::assertStringNotContainsString('payload-must-not-be-printed', $list->getDisplay());

        $show = self::runCommand('webhook:event:show', ['id' => $eventId]);
        self::assertSame(Command::SUCCESS, $show->getStatusCode(), $show->getDisplay());
        self::assertStringContainsString('delivery-1', $show->getDisplay());
        self::assertStringNotContainsString('payload-must-not-be-printed', $show->getDisplay());

        $delete = self::runCommand('webhook:endpoint:delete', ['endpoint' => $slug, '--force' => true]);
        self::assertSame(Command::SUCCESS, $delete->getStatusCode(), $delete->getDisplay());
        self::assertFalse(self::dbal()->fetchOne('SELECT 1 FROM webhook_endpoint WHERE id = ?', [$endpointId], ['uuid']));
        self::assertSame(0, TestDatabase::eventCount(self::dbal(), $endpointId));
    }

    public function testTheClassifierRateLimitIsStoredKeptAndValidated(): void
    {
        $default = self::PREFIX.'classifier-default';
        self::assertSame(Command::SUCCESS, self::runCommand('webhook:endpoint:create', ['slug' => $default, '--mode' => 'process', '--secret' => self::SECRET])->getStatusCode());
        self::assertSame(WebhookEndpoint::DEFAULT_CLASSIFIER_RATE_LIMIT, (int) self::dbal()->fetchOne('SELECT classifier_rate_limit FROM webhook_endpoint WHERE slug = ?', [$default]));

        $slug = self::PREFIX.'classifier';
        $create = self::runCommand('webhook:endpoint:create', ['slug' => $slug, '--mode' => 'process', '--secret' => self::SECRET, '--classifier-agent' => 'classifier-7', '--classifier-rate-limit' => '12']);
        self::assertSame(Command::SUCCESS, $create->getStatusCode(), $create->getDisplay());
        self::assertMatchesRegularExpression('/^\s*classifierRateLimit\s+12\s*$/m', $create->getDisplay());
        self::assertSame(
            ['classifier_agent' => 'classifier-7', 'classifier_rate_limit' => 12],
            self::classifierColumns($slug),
        );

        $keep = self::runCommand('webhook:endpoint:update', ['endpoint' => $slug, '--actor-rate-limit' => '9']);
        self::assertSame(Command::SUCCESS, $keep->getStatusCode(), $keep->getDisplay());
        self::assertSame(['classifier_agent' => 'classifier-7', 'classifier_rate_limit' => 12], self::classifierColumns($slug));

        foreach (['0', '-1', '10001'] as $value) {
            $rejected = self::runCommand('webhook:endpoint:update', ['endpoint' => $slug, '--classifier-rate-limit' => $value]);
            self::assertSame(Command::FAILURE, $rejected->getStatusCode(), $value);
            self::assertStringContainsString('classifierRateLimit:', $rejected->getDisplay(), $value);
        }
        $unparsable = self::runCommand('webhook:endpoint:update', ['endpoint' => $slug, '--classifier-rate-limit' => 'many']);
        self::assertSame(Command::FAILURE, $unparsable->getStatusCode());
        self::assertStringContainsString('--classifier-rate-limit must be an integer.', $unparsable->getDisplay());
        self::assertSame(['classifier_agent' => 'classifier-7', 'classifier_rate_limit' => 12], self::classifierColumns($slug));

        $update = self::runCommand('webhook:endpoint:update', ['endpoint' => $slug, '--classifier-rate-limit' => '40']);
        self::assertSame(Command::SUCCESS, $update->getStatusCode(), $update->getDisplay());
        self::assertSame(['classifier_agent' => 'classifier-7', 'classifier_rate_limit' => 40], self::classifierColumns($slug));

        $show = self::runCommand('webhook:endpoint:show', ['endpoint' => $slug]);
        self::assertSame(Command::SUCCESS, $show->getStatusCode());
        self::assertMatchesRegularExpression('/^\s*classifierRateLimit\s+40\s*$/m', $show->getDisplay());

        $entries = self::dbal()->fetchAllAssociative(
            'SELECT action, data FROM dmstr_log_entries WHERE object_class = ? AND object_id = ? ORDER BY version',
            [WebhookEndpoint::class, TestDatabase::endpointId(self::dbal(), $slug)],
        );
        self::assertStringContainsString('classifierRateLimit', (string) end($entries)['data']);
    }

    public function testTheEventCommandsShowTheRouteOriginAndTheAttributes(): void
    {
        $slug = self::PREFIX.'event-origin';
        self::assertSame(Command::SUCCESS, self::runCommand('webhook:endpoint:create', ['slug' => $slug, '--mode' => 'process', '--secret' => self::SECRET])->getStatusCode());
        $endpointId = TestDatabase::endpointId(self::dbal(), $slug);
        $attributes = ['noteable_type' => 'MergeRequest', 'project_id' => 42, 'confidential' => false];
        $classified = self::insertEvent($endpointId, 'delivery-classified');
        self::dbal()->update(
            WebhookEvent::TABLE,
            ['status' => WebhookEvent::STATUS_ROUTED, 'route' => 'answer-mention', 'route_origin' => WebhookEvent::ROUTE_ORIGIN_CLASSIFIER, 'attributes' => $attributes],
            ['id' => Uuid::fromString($classified)],
            ['attributes' => Types::JSON, 'id' => 'uuid'],
        );
        $classifying = self::insertEvent($endpointId, 'delivery-classifying');
        self::dbal()->update(WebhookEvent::TABLE, ['status' => WebhookEvent::STATUS_CLASSIFYING], ['id' => Uuid::fromString($classifying)], ['id' => 'uuid']);
        $plain = self::insertEvent($endpointId, 'delivery-plain');

        $show = self::runCommand('webhook:event:show', ['id' => $classified]);
        self::assertSame(Command::SUCCESS, $show->getStatusCode(), $show->getDisplay());
        $display = $show->getDisplay();
        self::assertMatchesRegularExpression('/^\s*route\s+answer-mention\s*$/m', $display);
        self::assertMatchesRegularExpression('/^\s*routeOrigin\s+classifier\s*$/m', $display);
        // MySQL returns the keys of a JSON column in its own order.
        self::assertSame(1, preg_match('/^\s*attributes\s+(\{.*\})\s*$/m', $display, $match), $display);
        self::assertJsonMap($attributes, $match[1]);
        self::assertStringNotContainsString('payload-must-not-be-printed', $display);

        $plainShow = self::runCommand('webhook:event:show', ['id' => $plain]);
        self::assertSame(Command::SUCCESS, $plainShow->getStatusCode(), $plainShow->getDisplay());
        self::assertMatchesRegularExpression('/^\s*routeOrigin\s+-\s*$/m', $plainShow->getDisplay());
        self::assertMatchesRegularExpression('/^\s*attributes\s+-\s*$/m', $plainShow->getDisplay());

        $list = self::runCommand('webhook:event:list', ['--endpoint' => $slug]);
        self::assertSame(Command::SUCCESS, $list->getStatusCode(), $list->getDisplay());
        self::assertStringContainsString('3 row(s).', $list->getDisplay());
        self::assertStringNotContainsString('noteable_type', $list->getDisplay());
        self::assertStringNotContainsString('MergeRequest', $list->getDisplay());

        $filtered = self::runCommand('webhook:event:list', ['--endpoint' => $slug, '--status' => 'classifying']);
        self::assertSame(Command::SUCCESS, $filtered->getStatusCode(), $filtered->getDisplay());
        self::assertStringContainsString('delivery-classifying', $filtered->getDisplay());
        self::assertStringNotContainsString('delivery-classified', $filtered->getDisplay());
        self::assertStringContainsString('1 row(s).', $filtered->getDisplay());
    }

    public function testRouteLifecycleIsValidatedAndAudited(): void
    {
        $slug = self::PREFIX.'routes';
        self::assertSame(Command::SUCCESS, self::runCommand('webhook:endpoint:create', ['slug' => $slug, '--mode' => 'process', '--source-type' => FilterAttributesTestAdapter::SOURCE, '--secret' => self::SECRET])->getStatusCode());
        $endpointId = TestDatabase::endpointId(self::dbal(), $slug);

        $create = self::runCommand('webhook:route:create', [
            'name' => 'mention',
            '--endpoint' => $slug,
            '--event-type' => 'note',
            '--filter' => ['noteable_type=MergeRequest', 'project_id=42'],
            '--process-definition-key' => 'answer-mention',
            '--variable' => ['language=en', 'ref="42"'],
        ]);
        self::assertSame(Command::SUCCESS, $create->getStatusCode(), $create->getDisplay());
        $row = self::dbal()->fetchAssociative('SELECT id, filters, variables, event_type FROM webhook_route WHERE endpoint_id = ? AND name = ?', [$endpointId, 'mention'], ['uuid']);
        self::assertIsArray($row);
        $routeId = TestDatabase::uuid(self::dbal(), $row['id']);
        self::assertJsonMap(['noteable_type' => 'MergeRequest', 'project_id' => 42], $row['filters']);
        self::assertJsonMap(['language' => 'en', 'ref' => '42'], $row['variables']);
        self::assertSame('note', $row['event_type']);

        // The filter check against the adapter and the unique name per endpoint.
        $undeclared = self::runCommand('webhook:route:create', ['name' => 'labels', '--endpoint' => $slug, '--process-definition-key' => 'p', '--filter' => ['labels=bug']]);
        self::assertSame(Command::FAILURE, $undeclared->getStatusCode());
        self::assertStringContainsString('filters[labels]', $undeclared->getDisplay());
        $duplicate = self::runCommand('webhook:route:create', ['name' => 'mention', '--endpoint' => $slug, '--process-definition-key' => 'p']);
        self::assertSame(Command::FAILURE, $duplicate->getStatusCode());
        self::assertStringContainsString('name:', $duplicate->getDisplay());
        $rejected = self::runCommand('webhook:route:update', ['route' => $routeId, '--filter' => ['project_id="42"'], '--name' => 'renamed']);
        self::assertSame(Command::FAILURE, $rejected->getStatusCode());
        self::assertStringContainsString('filters[project_id]', $rejected->getDisplay());
        self::assertSame(1, (int) self::dbal()->fetchOne('SELECT count(*) FROM webhook_route WHERE endpoint_id = ?', [$endpointId], ['uuid']));
        self::assertSame('mention', self::dbal()->fetchOne('SELECT name FROM webhook_route WHERE id = ?', [$routeId], ['uuid']));

        $update = self::runCommand('webhook:route:update', ['route' => 'mention', '--endpoint' => $slug, '--priority' => '-3', '--filter' => ['confidential=false']]);
        self::assertSame(Command::SUCCESS, $update->getStatusCode(), $update->getDisplay());
        $after = self::dbal()->fetchAssociative('SELECT priority, filters FROM webhook_route WHERE id = ?', [$routeId], ['uuid']);
        self::assertIsArray($after);
        self::assertSame(-3, (int) $after['priority']);
        self::assertJsonMap(['confidential' => false], $after['filters']);

        $show = self::runCommand('webhook:route:show', ['route' => $routeId]);
        self::assertSame(Command::SUCCESS, $show->getStatusCode());
        self::assertStringContainsString('confidential=false', $show->getDisplay());
        $list = self::runCommand('webhook:route:list', ['--endpoint' => $slug]);
        self::assertStringContainsString('1 row(s).', $list->getDisplay());

        $delete = self::runCommand('webhook:route:delete', ['route' => $routeId, '--force' => true]);
        self::assertSame(Command::SUCCESS, $delete->getStatusCode(), $delete->getDisplay());
        self::assertFalse(self::dbal()->fetchOne('SELECT 1 FROM webhook_route WHERE id = ?', [$routeId], ['uuid']));

        $entries = self::dbal()->fetchAllAssociative(
            'SELECT action, data FROM dmstr_log_entries WHERE object_class = ? AND object_id = ? ORDER BY version',
            [WebhookRoute::class, $routeId],
        );
        self::assertSame(['create', 'update', 'remove'], array_column($entries, 'action'));
        self::assertStringContainsString('answer-mention', (string) $entries[0]['data']);
        self::assertStringContainsString('confidential', (string) $entries[1]['data']);
    }

    public function testDeletingAnEndpointTakesItsRoutes(): void
    {
        $slug = self::PREFIX.'route-cascade';
        self::assertSame(Command::SUCCESS, self::runCommand('webhook:endpoint:create', ['slug' => $slug, '--mode' => 'process', '--secret' => self::SECRET])->getStatusCode());
        $endpointId = TestDatabase::endpointId(self::dbal(), $slug);
        foreach (['first', 'second'] as $name) {
            $create = self::runCommand('webhook:route:create', ['name' => $name, '--endpoint' => $slug, '--process-definition-key' => 'p']);
            self::assertSame(Command::SUCCESS, $create->getStatusCode(), $create->getDisplay());
        }
        self::assertSame(2, (int) self::dbal()->fetchOne('SELECT count(*) FROM webhook_route WHERE endpoint_id = ?', [$endpointId], ['uuid']));

        self::assertSame(Command::SUCCESS, self::runCommand('webhook:endpoint:delete', ['endpoint' => $slug, '--force' => true])->getStatusCode());

        self::assertSame(0, (int) self::dbal()->fetchOne('SELECT count(*) FROM webhook_route WHERE endpoint_id = ?', [$endpointId], ['uuid']));
    }

    /**
     * Runs one command in a fresh kernel, so no entity state leaks between
     * runs.
     *
     * @param array<string, mixed> $input
     */
    private static function runCommand(string $name, array $input): CommandTester
    {
        static::ensureKernelShutdown();
        $application = new Application(static::bootKernel());
        $tester = new CommandTester($application->find($name));
        $tester->execute($input, ['interactive' => false]);
        static::ensureKernelShutdown();

        return $tester;
    }

    private static function secretOf(string $id): ?string
    {
        static::ensureKernelShutdown();
        static::bootKernel();
        /** @var EntityManagerInterface $entityManager */
        $entityManager = static::getContainer()->get('doctrine.orm.entity_manager');
        $endpoint = $entityManager->find(WebhookEndpoint::class, $id);
        self::assertInstanceOf(WebhookEndpoint::class, $endpoint);
        $secret = static::getContainer()->get(WebhookEndpointSecrets::class)->secret($endpoint);
        static::ensureKernelShutdown();

        return $secret;
    }

    /**
     * A JSON map column holds the same entries with identical values
     * (strict), in any key order: MySQL returns the keys of a JSON column
     * in its own order (by length, then bytes), and key order of `filters`
     * and `variables` carries no meaning.
     *
     * @param array<string, mixed> $expected
     */
    private static function assertJsonMap(array $expected, mixed $value): void
    {
        $map = json_decode((string) $value, true, 512, \JSON_THROW_ON_ERROR);
        self::assertIsArray($map);
        ksort($expected);
        ksort($map);
        self::assertSame($expected, $map);
    }

    /**
     * @return array{classifier_agent: ?string, classifier_rate_limit: int}
     */
    private static function classifierColumns(string $slug): array
    {
        $row = self::dbal()->fetchAssociative('SELECT classifier_agent, classifier_rate_limit FROM webhook_endpoint WHERE slug = ?', [$slug]);
        self::assertIsArray($row);

        return ['classifier_agent' => $row['classifier_agent'], 'classifier_rate_limit' => (int) $row['classifier_rate_limit']];
    }

    /** One event row inserted through DBAL, as the intake does; its id. */
    private static function insertEvent(string $endpointId, string $dedupeKey): string
    {
        return TestDatabase::insertEvent(self::dbal(), $endpointId, $dedupeKey, self::PAYLOAD);
    }

    private static function dbal(): Connection
    {
        if (null === static::$kernel) {
            static::bootKernel();
        }
        /** @var Connection $connection */
        $connection = static::getContainer()->get('doctrine.dbal.default_connection');

        return $connection;
    }

    private static function cleanUp(): void
    {
        TestDatabase::migrate(static::$kernel ?? static::bootKernel());
        // Events go with their endpoint (ON DELETE CASCADE); also the
        // audit entries of endpoints deleted by a command.
        TestDatabase::removeEndpoints(self::dbal(), self::PREFIX);
        static::ensureKernelShutdown();
    }
}

// - revised 2026-12-03 (endpoint mode in the console twins)
// - revised 2026-12-03 (webhook:route:* console twins against the database)
// - revised 2026-12-03 (route maps compared with both sides sorted)
// - revised 2026-12-03 (a source that is never enabled for the disabled-adapter case, gitlab is a shipped adapter now)
// - revised 2026-12-08 (webhook:event:payload and webhook:event:prune registered)
// - revised 2026-12-08 (classifier rate limit, route origin, attributes and status classifying in the console twins)
