<?php

// file generated with AI assistance: Claude Code - 2026-11-30 21:46:11 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\Tests\Integration\Command;

use Dmstr\Webhook\Entity\WebhookEndpoint;
use Dmstr\Webhook\Entity\WebhookEvent;
use Dmstr\Webhook\Secret\WebhookEndpointSecrets;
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
 * detail never show the payload.
 *
 * Endpoints carry the slug prefix {@see PREFIX} and are removed by SQL,
 * together with their audit entries and (by cascade) their events.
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

        foreach (['webhook:endpoint:list', 'webhook:endpoint:show', 'webhook:endpoint:create', 'webhook:endpoint:update', 'webhook:endpoint:delete', 'webhook:event:list', 'webhook:event:show'] as $name) {
            self::assertTrue($application->has($name), $name);
        }
    }

    public function testCreateRotateAndAuditWithoutTheSecret(): void
    {
        $slug = self::PREFIX.'lifecycle';

        $create = self::runCommand('webhook:endpoint:create', ['slug' => $slug, '--secret' => self::SECRET, '--ip-allowlist' => '192.0.2.0/24']);
        self::assertSame(Command::SUCCESS, $create->getStatusCode(), $create->getDisplay());
        self::assertStringContainsString(WebhookEndpoint::MASK, $create->getDisplay());
        self::assertStringNotContainsString(self::SECRET, $create->getDisplay());

        $row = self::dbal()->fetchAssociative('SELECT id, secret_ciphertext, secret_changed_at FROM webhook_endpoint WHERE slug = ?', [$slug]);
        self::assertIsArray($row);
        $id = (string) $row['id'];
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

        $after = self::dbal()->fetchAssociative('SELECT secret_ciphertext, secret_changed_at, rate_limit FROM webhook_endpoint WHERE id = ?', [$id]);
        self::assertIsArray($after);
        self::assertNotSame($row['secret_changed_at'], $after['secret_changed_at']);
        self::assertSame(5, (int) $after['rate_limit']);
        self::assertSame(self::ROTATED, self::secretOf($id));
        $second = (string) $after['secret_ciphertext'];

        $keep = self::runCommand('webhook:endpoint:update', ['endpoint' => $id, '--secret' => WebhookEndpoint::MASK, '--actor-handle' => 'bot']);
        self::assertSame(Command::SUCCESS, $keep->getStatusCode(), $keep->getDisplay());
        self::assertSame($second, self::dbal()->fetchOne('SELECT secret_ciphertext FROM webhook_endpoint WHERE id = ?', [$id]));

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

        $show = self::runCommand('webhook:endpoint:show', ['endpoint' => $slug]);
        self::assertSame(Command::SUCCESS, $show->getStatusCode());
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
        self::assertSame(Command::SUCCESS, self::runCommand('webhook:endpoint:create', ['slug' => $slug, '--secret' => self::SECRET])->getStatusCode());

        $duplicate = self::runCommand('webhook:endpoint:create', ['slug' => $slug, '--secret' => self::ROTATED]);
        self::assertSame(Command::FAILURE, $duplicate->getStatusCode());
        self::assertStringContainsString('slug:', $duplicate->getDisplay());
        self::assertStringNotContainsString(self::ROTATED, $duplicate->getDisplay());

        $invalid = self::runCommand('webhook:endpoint:update', ['endpoint' => $slug, '--body-cap' => '1048577', '--source-type' => 'gitlab']);
        self::assertSame(Command::FAILURE, $invalid->getStatusCode());
        self::assertStringContainsString('bodyCap', $invalid->getDisplay());
        self::assertStringContainsString('sourceType', $invalid->getDisplay());
        self::assertSame(
            ['body_cap' => null, 'source_type' => 'passthrough'],
            self::dbal()->fetchAssociative('SELECT body_cap, source_type FROM webhook_endpoint WHERE slug = ?', [$slug]),
        );
    }

    public function testDeleteTakesTheEventsAndTheEventCommandsHideThePayload(): void
    {
        $slug = self::PREFIX.'events';
        self::assertSame(Command::SUCCESS, self::runCommand('webhook:endpoint:create', ['slug' => $slug, '--secret' => self::SECRET])->getStatusCode());
        $endpointId = (string) self::dbal()->fetchOne('SELECT id FROM webhook_endpoint WHERE slug = ?', [$slug]);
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
        self::assertFalse(self::dbal()->fetchOne('SELECT 1 FROM webhook_endpoint WHERE id = ?', [$endpointId]));
        self::assertSame(0, (int) self::dbal()->fetchOne('SELECT count(*) FROM webhook_event WHERE endpoint_id = ?', [$endpointId]));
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

    /** One event row inserted through DBAL, as the intake does; its id. */
    private static function insertEvent(string $endpointId, string $dedupeKey): string
    {
        $id = Uuid::v7();
        self::dbal()->insert(WebhookEvent::TABLE, [
            'id' => $id,
            'endpoint_id' => Uuid::fromString($endpointId),
            'source' => '/webhook/'.$endpointId,
            'type' => 'webhook.passthrough',
            'event_time' => null,
            'status' => WebhookEvent::STATUS_RECEIVED,
            'dedupe_key' => $dedupeKey,
            'payload' => self::PAYLOAD,
            'received_at' => new \DateTimeImmutable(),
        ], [
            'id' => 'uuid',
            'endpoint_id' => 'uuid',
            'event_time' => Types::DATETIMETZ_IMMUTABLE,
            'received_at' => Types::DATETIMETZ_IMMUTABLE,
        ]);

        return $id->toRfc4122();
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
        $database = self::dbal();
        $database->executeStatement(
            'DELETE FROM dmstr_log_entries WHERE object_class = ? AND object_id IN (SELECT id::text FROM webhook_endpoint WHERE slug LIKE ?)',
            [WebhookEndpoint::class, self::PREFIX.'%'],
        );
        // Events go with their endpoint (ON DELETE CASCADE).
        $database->executeStatement('DELETE FROM webhook_endpoint WHERE slug LIKE ?', [self::PREFIX.'%']);
        // Entries of endpoints deleted by a command.
        $database->executeStatement(
            'DELETE FROM dmstr_log_entries WHERE object_class = ? AND object_id NOT IN (SELECT id::text FROM webhook_endpoint)',
            [WebhookEndpoint::class],
        );
        static::ensureKernelShutdown();
    }
}
