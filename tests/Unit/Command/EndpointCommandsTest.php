<?php

// file generated with AI assistance: Claude Code - 2026-11-30 21:46:11 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\Tests\Unit\Command;

use Dmstr\ApiConfiguration\Entity\ApiConfiguration;
use Dmstr\Webhook\Command\AbstractEndpointCommand;
use Dmstr\Webhook\Command\EndpointCreateCommand;
use Dmstr\Webhook\Command\EndpointDeleteCommand;
use Dmstr\Webhook\Command\EndpointListCommand;
use Dmstr\Webhook\Command\EndpointShowCommand;
use Dmstr\Webhook\Command\EndpointUpdateCommand;
use Dmstr\Webhook\Entity\WebhookEndpoint;
use Dmstr\Webhook\Entity\WebhookEvent;
use Dmstr\Webhook\Model\EndpointMode;
use Dmstr\Webhook\Tests\Support\InMemoryWebhookStore;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * Kernel- and database-free: the `webhook:endpoint:*` console twins against
 * {@see InMemoryWebhookStore} with the entity's real constraints and the
 * real secret encryption. Create, update, delete, list and show; the
 * validation errors of the API; the secret never in the output (only the
 * mask); a rotation stamping and reporting `secretChangedAt`; omitted or
 * masked secret keeping the stored one; the mode required on create and
 * changeable on update; the classifier rate limit validated like the
 * actor rate limit and kept when not given. Uniqueness of the slug, the audit
 * entries and the flush against PostgreSQL are covered by
 * {@see \Dmstr\Webhook\Tests\Integration\Command\WebhookCommandsDatabaseTest}
 * (group `database`).
 */
final class EndpointCommandsTest extends TestCase
{
    private const string SECRET = 'console-secret-0123456789abcdefghijklmn';
    private const string ROTATED = 'rotated-console-0123456789abcdefghijklm';
    private const string WHSEC = 'whsec_MfKQ9r8GKYqrTwjUPD8ILPZIo2LaLaSw';

    private InMemoryWebhookStore $store;

    protected function setUp(): void
    {
        $this->store = new InMemoryWebhookStore();
    }

    public function testCreateStoresEveryFieldAndPrintsOnlyTheMask(): void
    {
        $flowable = $this->connection('flowable-main');
        $reply = $this->connection('gitlab-reply');
        $tester = $this->tester(EndpointCreateCommand::class);

        $exitCode = $tester->execute([
            'slug' => 'gitlab-main',
            '--mode' => 'process',
            '--secret' => self::SECRET,
            '--active' => 'false',
            '--actor-id' => '4711',
            '--actor-handle' => 'test-bot',
            '--allowed-actor-ids' => '42, 43,42',
            '--actor-rate-limit' => '5',
            '--ip-allowlist' => '192.0.2.0/24,2001:db8::/32',
            '--flowable-connection' => (string) $flowable->getId(),
            '--reply-connection' => 'gitlab-reply',
            '--classifier-agent' => '/api/agents/classifier',
            '--classifier-rate-limit' => '7',
            '--body-cap' => '4096',
            '--rate-limit' => '30',
        ]);

        self::assertSame(Command::SUCCESS, $exitCode, $tester->getDisplay());
        self::assertCount(1, $this->store->endpoints);
        $endpoint = array_values($this->store->endpoints)[0];
        self::assertSame('gitlab-main', $endpoint->getSlug());
        self::assertSame('passthrough', $endpoint->getSourceType());
        self::assertSame('process', $endpoint->getMode());
        self::assertTrue($endpoint->isProcessMode());
        self::assertFalse($endpoint->isActive());
        self::assertSame('4711', $endpoint->getActorId());
        self::assertSame('test-bot', $endpoint->getActorHandle());
        self::assertSame(['42', '43'], $endpoint->getAllowedActorIds());
        self::assertSame(5, $endpoint->getActorRateLimit());
        self::assertSame(['192.0.2.0/24', '2001:db8::/32'], $endpoint->getIpAllowlist());
        self::assertSame($flowable, $endpoint->getFlowableConnection());
        self::assertSame($reply, $endpoint->getReplyConnection());
        self::assertSame('/api/agents/classifier', $endpoint->getClassifierAgent());
        self::assertSame(7, $endpoint->getClassifierRateLimit());
        self::assertSame(4096, $endpoint->getBodyCap());
        self::assertSame(30, $endpoint->getRateLimit());
        self::assertSame(1, $this->store->flushes);

        self::assertSame(self::SECRET, $this->store->secrets->secret($endpoint));
        self::assertNull($endpoint->peekNewSecret());
        self::assertNotNull($endpoint->getSecretChangedAt());

        $display = $tester->getDisplay();
        self::assertStringContainsString('created', $display);
        self::assertStringContainsString(WebhookEndpoint::MASK, $display);
        self::assertStringContainsString('Secret set; secretChangedAt '.$endpoint->getSecretChangedAt()->format(\DATE_ATOM), $display);
        self::assertSecretAbsent($display, $endpoint);
    }

    public function testCreateTakesTheDefaults(): void
    {
        $tester = $this->tester(EndpointCreateCommand::class);

        self::assertSame(Command::SUCCESS, $tester->execute(['slug' => 'plain', '--mode' => 'handler', '--secret' => self::WHSEC]), $tester->getDisplay());

        $endpoint = array_values($this->store->endpoints)[0];
        self::assertSame('handler', $endpoint->getMode());
        self::assertTrue($endpoint->isHandlerMode());
        self::assertTrue($endpoint->isActive());
        self::assertSame([], $endpoint->getIpAllowlist());
        self::assertSame(WebhookEndpoint::DEFAULT_ACTOR_RATE_LIMIT, $endpoint->getActorRateLimit());
        self::assertSame(WebhookEndpoint::DEFAULT_CLASSIFIER_RATE_LIMIT, $endpoint->getClassifierRateLimit());
        self::assertMatchesRegularExpression('/^\s*classifierRateLimit\s+20\s*$/m', $tester->getDisplay());
        self::assertNull($endpoint->getBodyCap());
        self::assertNull($endpoint->getRateLimit());
        self::assertStringContainsString('default (1048576)', $tester->getDisplay());
        self::assertStringContainsString('default (60)', $tester->getDisplay());
        self::assertStringNotContainsString(self::WHSEC, $tester->getDisplay());
    }

    public function testTheSecretCanBeEnteredAtTheHiddenPrompt(): void
    {
        $tester = $this->tester(EndpointCreateCommand::class);
        $tester->setInputs([self::SECRET]);

        self::assertSame(Command::SUCCESS, $tester->execute(['slug' => 'prompted', '--mode' => 'process', '--ask-secret' => true], ['interactive' => true]), $tester->getDisplay());

        $endpoint = array_values($this->store->endpoints)[0];
        self::assertSame(self::SECRET, $this->store->secrets->secret($endpoint));
        self::assertSecretAbsent($tester->getDisplay(), $endpoint);
    }

    public function testAskSecretWithoutTerminalOrWithSecretFails(): void
    {
        $tester = $this->tester(EndpointCreateCommand::class);

        self::assertSame(Command::FAILURE, $tester->execute(['slug' => 'no-tty', '--ask-secret' => true], ['interactive' => false]));
        self::assertStringContainsString('interactive terminal', $tester->getDisplay());

        self::assertSame(Command::FAILURE, $tester->execute(['slug' => 'both', '--ask-secret' => true, '--secret' => self::SECRET]));
        self::assertStringContainsString('either --secret or --ask-secret', $tester->getDisplay());
        self::assertSame([], $this->store->endpoints);
    }

    /**
     * @return iterable<string, array{array<string, ?string>, string}>
     */
    public static function invalidCreations(): iterable
    {
        yield 'missing secret' => [['--secret' => null], 'secret: An endpoint needs a secret.'];
        yield 'missing mode' => [['--mode' => null], 'mode: Choose the mode of the endpoint: process or handler.'];
        yield 'empty mode' => [['--mode' => ''], 'mode: The mode must be process or handler.'];
        yield 'unknown mode' => [['--mode' => 'route'], 'mode: The mode must be process or handler.'];
        yield 'mode in upper case' => [['--mode' => 'Process'], 'mode: The mode must be process or handler.'];
        yield 'empty secret' => [['--secret' => ''], 'secret: The secret must be'];
        yield 'short secret' => [['--secret' => 'short'], 'secret: The secret must be'];
        yield 'secret with invalid characters' => [['--secret' => str_repeat('a', 32).'!'], 'secret: The secret must be'];
        yield 'invalid ipv4 cidr' => [['--ip-allowlist' => '192.0.2.0/33'], 'ipAllowlist[0]'];
        yield 'invalid ipv6 cidr' => [['--ip-allowlist' => '2001:db8::1,2001:db8::/129'], 'ipAllowlist[1]'];
        yield 'hostname in the allowlist' => [['--ip-allowlist' => 'gitlab.example.com'], 'ipAllowlist[0]'];
        yield 'body cap above 1 MiB' => [['--body-cap' => '1048577'], 'bodyCap'];
        yield 'rate limit zero' => [['--rate-limit' => '0'], 'rateLimit'];
        yield 'actor rate limit zero' => [['--actor-rate-limit' => '0'], 'actorRateLimit'];
        yield 'classifier rate limit zero' => [['--classifier-rate-limit' => '0'], 'classifierRateLimit: This value should be between 1 and 10000.'];
        yield 'negative classifier rate limit' => [['--classifier-rate-limit' => '-1'], 'classifierRateLimit: This value should be between 1 and 10000.'];
        yield 'classifier rate limit above the maximum' => [['--classifier-rate-limit' => (string) (WebhookEndpoint::MAX_RATE_LIMIT + 1)], 'classifierRateLimit: This value should be between 1 and 10000.'];
        yield 'disabled source type' => [['--source-type' => 'gitlab'], 'sourceType'];
        yield 'invalid slug' => [['slug' => 'Not A Slug'], 'slug'];
    }

    /**
     * @param array<string, ?string> $override null leaves the option out
     */
    #[DataProvider('invalidCreations')]
    public function testCreateValidatesLikeTheApi(array $override, string $message): void
    {
        $input = array_filter($override + ['slug' => 'invalid', '--mode' => 'process', '--secret' => self::SECRET], static fn (?string $value): bool => null !== $value);
        $tester = $this->tester(EndpointCreateCommand::class);

        self::assertSame(Command::FAILURE, $tester->execute($input));

        $display = self::flat($tester->getDisplay());
        self::assertStringContainsString('is invalid', $display);
        self::assertStringContainsString($message, $display);
        self::assertStringNotContainsString(self::SECRET, $display);
        self::assertSame([], $this->store->endpoints);
        self::assertSame(0, $this->store->flushes);
    }

    /**
     * @return iterable<string, array{array<string, string>, string}>
     */
    public static function unparsableOptions(): iterable
    {
        yield 'active' => [['--active' => 'maybe'], '--active must be true or false.'];
        yield 'body cap' => [['--body-cap' => '1MB'], '--body-cap must be an integer.'];
        yield 'rate limit' => [['--rate-limit' => '1.5'], '--rate-limit must be an integer.'];
        yield 'actor rate limit' => [['--actor-rate-limit' => ''], '--actor-rate-limit must be an integer.'];
        yield 'empty classifier rate limit' => [['--classifier-rate-limit' => ''], '--classifier-rate-limit must be an integer.'];
        yield 'non-numeric classifier rate limit' => [['--classifier-rate-limit' => 'many'], '--classifier-rate-limit must be an integer.'];
        yield 'fractional classifier rate limit' => [['--classifier-rate-limit' => '1.5'], '--classifier-rate-limit must be an integer.'];
        yield 'classifier rate limit "default"' => [['--classifier-rate-limit' => 'default'], '--classifier-rate-limit must be an integer.'];
        yield 'unknown connection' => [['--flowable-connection' => 'nowhere'], '--flowable-connection: unknown connection "nowhere".'];
    }

    /**
     * @param array<string, string> $override
     */
    #[DataProvider('unparsableOptions')]
    public function testUnparsableOptionsFailWithoutWriting(array $override, string $message): void
    {
        $tester = $this->tester(EndpointCreateCommand::class);

        self::assertSame(Command::FAILURE, $tester->execute($override + ['slug' => 'unparsable', '--mode' => 'process', '--secret' => self::SECRET]));

        self::assertStringContainsString($message, self::flat($tester->getDisplay()));
        self::assertSame([], $this->store->endpoints);
        self::assertSame(0, $this->store->flushes);
    }

    public function testAnAmbiguousConnectionNameFails(): void
    {
        $this->connection('twin');
        $this->connection('twin');
        $tester = $this->tester(EndpointCreateCommand::class);

        self::assertSame(Command::FAILURE, $tester->execute(['slug' => 'ambiguous', '--mode' => 'process', '--secret' => self::SECRET, '--reply-connection' => 'twin']));
        self::assertStringContainsString('is ambiguous', self::flat($tester->getDisplay()));
    }

    public function testUpdateChangesOnlyTheGivenFieldsAndKeepsTheSecret(): void
    {
        $changedAt = new \DateTimeImmutable('2026-01-01 00:00:00');
        $endpoint = $this->store->stored('keep', self::SECRET, $changedAt)->setIpAllowlist(['192.0.2.1'])->setRateLimit(10);
        $ciphertext = $endpoint->getSecretCiphertext();

        foreach ([['--actor-handle' => 'bot'], ['--secret' => WebhookEndpoint::MASK, '--active' => 'false']] as $options) {
            $tester = $this->tester(EndpointUpdateCommand::class);
            self::assertSame(Command::SUCCESS, $tester->execute(['endpoint' => 'keep'] + $options), $tester->getDisplay());
            self::assertStringNotContainsString('Secret rotated', $tester->getDisplay());
            self::assertSecretAbsent($tester->getDisplay(), $endpoint);
        }

        self::assertSame('bot', $endpoint->getActorHandle());
        self::assertFalse($endpoint->isActive());
        self::assertSame(['192.0.2.1'], $endpoint->getIpAllowlist());
        self::assertSame(10, $endpoint->getRateLimit());
        self::assertSame($ciphertext, $endpoint->getSecretCiphertext());
        self::assertSame($changedAt, $endpoint->getSecretChangedAt());
        self::assertSame(self::SECRET, $this->store->secrets->secret($endpoint));
    }

    public function testUpdateChangesTheClassifierRateLimitOnlyWhenGiven(): void
    {
        $endpoint = $this->store->stored('classifier-budget', self::SECRET)->setClassifierRateLimit(5)->setActorRateLimit(3);

        $tester = $this->tester(EndpointUpdateCommand::class);
        self::assertSame(Command::SUCCESS, $tester->execute(['endpoint' => 'classifier-budget', '--actor-rate-limit' => '4']), $tester->getDisplay());
        self::assertSame(5, $endpoint->getClassifierRateLimit());
        self::assertSame(4, $endpoint->getActorRateLimit());
        self::assertMatchesRegularExpression('/^\s*classifierRateLimit\s+5\s*$/m', $tester->getDisplay());

        $tester = $this->tester(EndpointUpdateCommand::class);
        self::assertSame(Command::SUCCESS, $tester->execute(['endpoint' => 'classifier-budget', '--classifier-rate-limit' => ' 120 ']), $tester->getDisplay());
        self::assertSame(120, $endpoint->getClassifierRateLimit());
        self::assertSame(4, $endpoint->getActorRateLimit());
        self::assertMatchesRegularExpression('/^\s*classifierRateLimit\s+120\s*$/m', $tester->getDisplay());
        self::assertSame(2, $this->store->flushes);
    }

    public function testARejectedClassifierRateLimitOnUpdateRefreshesAndDoesNotFlush(): void
    {
        $this->store->stored('classifier-reject', self::SECRET);

        foreach (['0' => 'classifierRateLimit: This value should be between 1 and 10000.', '10001' => 'classifierRateLimit: This value should be between 1 and 10000.', 'x' => '--classifier-rate-limit must be an integer.'] as $value => $message) {
            $tester = $this->tester(EndpointUpdateCommand::class);
            self::assertSame(Command::FAILURE, $tester->execute(['endpoint' => 'classifier-reject', '--classifier-rate-limit' => (string) $value]));
            self::assertStringContainsString($message, self::flat($tester->getDisplay()));
        }
        self::assertSame(3, $this->store->refreshes);
        self::assertSame(0, $this->store->flushes);
    }

    public function testTheClassifierAgentAcceptsAnyStringAndAnEmptyValueClearsIt(): void
    {
        $endpoint = $this->store->stored('agent', self::SECRET);

        foreach (['classifier-7', '/api/agents/0190f1d2-0000-7000-8000-000000000000', 'any text, with spaces'] as $agent) {
            $tester = $this->tester(EndpointUpdateCommand::class);
            self::assertSame(Command::SUCCESS, $tester->execute(['endpoint' => 'agent', '--classifier-agent' => ' '.$agent.' ']), $tester->getDisplay());
            self::assertSame($agent, $endpoint->getClassifierAgent());
        }

        $tester = $this->tester(EndpointUpdateCommand::class);
        self::assertSame(Command::SUCCESS, $tester->execute(['endpoint' => 'agent', '--classifier-agent' => '']), $tester->getDisplay());
        self::assertNull($endpoint->getClassifierAgent());
    }

    public function testUpdateByUuidRotatesTheSecretAndReportsSecretChangedAt(): void
    {
        $before = new \DateTimeImmutable('2026-01-01 00:00:00');
        $endpoint = $this->store->stored('rotate', self::SECRET, $before);
        $tester = $this->tester(EndpointUpdateCommand::class);

        self::assertSame(Command::SUCCESS, $tester->execute(['endpoint' => (string) $endpoint->getId(), '--secret' => self::ROTATED]), $tester->getDisplay());

        self::assertSame(self::ROTATED, $this->store->secrets->secret($endpoint));
        self::assertNotNull($endpoint->getSecretChangedAt());
        self::assertGreaterThan($before, $endpoint->getSecretChangedAt());
        $display = $tester->getDisplay();
        self::assertStringContainsString('Secret rotated; secretChangedAt '.$endpoint->getSecretChangedAt()->format(\DATE_ATOM), $display);
        self::assertStringNotContainsString(self::ROTATED, $display);
        self::assertSecretAbsent($display, $endpoint);
    }

    public function testUpdateClearsOptionalFields(): void
    {
        $endpoint = $this->store->stored('clear', self::SECRET)
            ->setActorId('7')
            ->setIpAllowlist(['192.0.2.1'])
            ->setAllowedActorIds(['42'])
            ->setBodyCap(100)
            ->setRateLimit(5)
            ->setReplyConnection($this->connection('reply'));
        $tester = $this->tester(EndpointUpdateCommand::class);

        self::assertSame(Command::SUCCESS, $tester->execute([
            'endpoint' => 'clear',
            '--actor-id' => '',
            '--ip-allowlist' => '',
            '--allowed-actor-ids' => '',
            '--body-cap' => 'default',
            '--rate-limit' => '',
            '--reply-connection' => 'none',
        ]), $tester->getDisplay());

        self::assertNull($endpoint->getActorId());
        self::assertSame([], $endpoint->getIpAllowlist());
        self::assertSame([], $endpoint->getAllowedActorIds());
        self::assertNull($endpoint->getBodyCap());
        self::assertNull($endpoint->getRateLimit());
        self::assertNull($endpoint->getReplyConnection());
    }

    public function testARejectedUpdateRefreshesAndDoesNotFlush(): void
    {
        $endpoint = $this->store->stored('reject', self::SECRET);
        $ciphertext = $endpoint->getSecretCiphertext();
        $tester = $this->tester(EndpointUpdateCommand::class);

        self::assertSame(Command::FAILURE, $tester->execute(['endpoint' => 'reject', '--secret' => 'short', '--ip-allowlist' => 'nope']));

        $display = self::flat($tester->getDisplay());
        self::assertStringContainsString('secret: The secret must be', $display);
        self::assertStringContainsString('ipAllowlist[0]', $display);
        self::assertStringNotContainsString('short', $display);
        self::assertStringNotContainsString(self::SECRET, $display);
        self::assertSame(1, $this->store->refreshes);
        self::assertSame(0, $this->store->flushes);
        self::assertNull($endpoint->peekNewSecret());
        self::assertSame($ciphertext, $endpoint->getSecretCiphertext());
    }

    public function testUpdateChangesTheMode(): void
    {
        $endpoint = $this->store->stored('switch', self::SECRET, null, EndpointMode::Process);
        $tester = $this->tester(EndpointUpdateCommand::class);

        self::assertSame(Command::SUCCESS, $tester->execute(['endpoint' => 'switch', '--mode' => ' handler ']), $tester->getDisplay());

        self::assertSame('handler', $endpoint->getMode());
        self::assertTrue($endpoint->isHandlerMode());
        self::assertFalse($endpoint->isProcessMode());
        self::assertSame(1, $this->store->flushes);
        self::assertMatchesRegularExpression('/mode\s+handler/', $tester->getDisplay());
    }

    public function testAnUnknownModeIsRejectedOnUpdate(): void
    {
        $this->store->stored('kept-mode', self::SECRET, null, EndpointMode::Process);
        $tester = $this->tester(EndpointUpdateCommand::class);

        foreach (['', 'none'] as $mode) {
            self::assertSame(Command::FAILURE, $tester->execute(['endpoint' => 'kept-mode', '--mode' => $mode]));
            self::assertStringContainsString('mode: The mode must be process or handler.', self::flat($tester->getDisplay()));
        }
        self::assertSame(2, $this->store->refreshes);
        self::assertSame(0, $this->store->flushes);
    }

    public function testUpdateOfAnUnknownEndpointFails(): void
    {
        $tester = $this->tester(EndpointUpdateCommand::class);

        self::assertSame(Command::FAILURE, $tester->execute(['endpoint' => 'missing', '--active' => 'true']));
        self::assertStringContainsString('Webhook endpoint "missing" not found.', $tester->getDisplay());
    }

    public function testShowPrintsEveryFieldButNeverTheSecret(): void
    {
        $endpoint = $this->store->stored('shown', self::SECRET, new \DateTimeImmutable('2026-03-04 05:06:07+00:00'))
            ->setIpAllowlist(['192.0.2.0/24'])
            ->setFlowableConnection($this->connection('engine'))
            ->setClassifierRateLimit(33);

        foreach (['shown', (string) $endpoint->getId()] as $reference) {
            $tester = $this->tester(EndpointShowCommand::class);
            self::assertSame(Command::SUCCESS, $tester->execute(['endpoint' => $reference]));

            $display = $tester->getDisplay();
            foreach (['slug', 'sourceType', 'mode', 'active', 'secret', 'secretChangedAt', 'actorId', 'actorHandle', 'allowedActorIds', 'actorRateLimit', 'ipAllowlist', 'flowableConnection', 'replyConnection', 'classifierAgent', 'classifierRateLimit', 'bodyCap', 'rateLimit'] as $field) {
                self::assertStringContainsString($field, $display);
            }
            self::assertMatchesRegularExpression('/^\s*classifierRateLimit\s+33\s*$/m', $display);
            self::assertMatchesRegularExpression('/mode\s+handler/', $display);
            self::assertStringContainsString('2026-03-04T05:06:07+00:00', $display);
            self::assertStringContainsString('192.0.2.0/24', $display);
            self::assertStringContainsString('engine', $display);
            self::assertSecretAbsent($display, $endpoint);
        }

        $tester = $this->tester(EndpointShowCommand::class);
        self::assertSame(Command::FAILURE, $tester->execute(['endpoint' => 'missing']));
    }

    public function testListOrdersBySlugFiltersAndMasks(): void
    {
        $this->store->stored('b-second', self::SECRET, null, EndpointMode::Process);
        $this->store->stored('a-first', self::ROTATED)->setActive(false);
        $tester = $this->tester(EndpointListCommand::class);

        self::assertSame(Command::SUCCESS, $tester->execute([]));
        $display = $tester->getDisplay();
        self::assertStringContainsString('Mode', $display);
        self::assertMatchesRegularExpression('/a-first\s+passthrough\s+handler\s/', $display);
        self::assertMatchesRegularExpression('/b-second\s+passthrough\s+process\s/', $display);
        self::assertLessThan(strpos($display, 'b-second'), strpos($display, 'a-first'));
        self::assertStringContainsString('2 row(s).', $display);
        self::assertStringContainsString(WebhookEndpoint::MASK, $display);
        self::assertStringNotContainsString(self::SECRET, $display);
        self::assertStringNotContainsString(self::ROTATED, $display);

        self::assertSame(Command::SUCCESS, $tester->execute(['--active' => 'false']));
        self::assertStringContainsString('a-first', $tester->getDisplay());
        self::assertStringNotContainsString('b-second', $tester->getDisplay());

        self::assertSame(Command::SUCCESS, $tester->execute(['--source-type' => 'gitlab']));
        self::assertStringContainsString('No webhook endpoints found.', $tester->getDisplay());

        self::assertSame(Command::FAILURE, $tester->execute(['--limit' => '0']));
    }

    public function testDeleteRemovesTheEndpointWithItsEvents(): void
    {
        $endpoint = $this->store->stored('doomed', self::SECRET);
        $this->store->events[] = new WebhookEvent($endpoint, 'key-1', '{}', '/webhook/doomed', 'webhook.passthrough');
        $this->store->events[] = new WebhookEvent($endpoint, 'key-2', '{}', '/webhook/doomed', 'webhook.passthrough');

        $tester = $this->tester(EndpointDeleteCommand::class);
        self::assertSame(Command::SUCCESS, $tester->execute(['endpoint' => 'doomed', '--force' => true]));

        self::assertSame([], $this->store->endpoints);
        self::assertSame([], $this->store->events);
        self::assertSame(1, $this->store->flushes);
        self::assertStringContainsString('deleted with 2 event(s)', self::flat($tester->getDisplay()));
    }

    public function testDeleteAsksAndKeepsTheEndpointWithoutConfirmation(): void
    {
        $this->store->stored('kept', self::SECRET);

        $tester = $this->tester(EndpointDeleteCommand::class);
        $tester->setInputs(['no']);
        self::assertSame(Command::FAILURE, $tester->execute(['endpoint' => 'kept'], ['interactive' => true]));
        self::assertStringContainsString('Nothing deleted.', $tester->getDisplay());

        self::assertSame(Command::FAILURE, $tester->execute(['endpoint' => 'kept'], ['interactive' => false]));
        self::assertCount(1, $this->store->endpoints);
        self::assertSame(0, $this->store->flushes);

        $tester->setInputs(['yes']);
        self::assertSame(Command::SUCCESS, $tester->execute(['endpoint' => 'kept'], ['interactive' => true]));
        self::assertSame([], $this->store->endpoints);
    }

    public function testParsers(): void
    {
        self::assertSame(['a', 'b'], AbstractEndpointCommand::parseCsv(' a, ,b,a '));
        self::assertSame([], AbstractEndpointCommand::parseCsv(''));
        self::assertTrue(AbstractEndpointCommand::parseBool('Yes', 'active'));
        self::assertFalse(AbstractEndpointCommand::parseBool('0', 'active'));
        self::assertSame(-3, AbstractEndpointCommand::parseInt(' -3 ', 'rate-limit'));
        self::assertNull(AbstractEndpointCommand::parseNullableInt('Default', 'body-cap'));
        self::assertNull(AbstractEndpointCommand::parseNullableInt('', 'body-cap'));
        self::assertSame(512, AbstractEndpointCommand::parseNullableInt('512', 'body-cap'));
    }

    /**
     * @param class-string<EndpointCreateCommand|EndpointUpdateCommand|EndpointShowCommand|EndpointListCommand|EndpointDeleteCommand> $class
     */
    private function tester(string $class): CommandTester
    {
        $entityManager = $this->store->entityManager($this);
        $command = match ($class) {
            EndpointCreateCommand::class, EndpointUpdateCommand::class => new $class($entityManager, $this->store->validator, $this->store->secrets),
            default => new $class($entityManager),
        };

        return new CommandTester($command);
    }

    private function connection(string $name): ApiConfiguration
    {
        $connection = new ApiConfiguration()->setName($name);
        $this->store->connections[(string) $connection->getId()] = $connection;

        return $connection;
    }

    /** The output without the line breaks and frame of SymfonyStyle blocks. */
    private static function flat(string $display): string
    {
        return (string) preg_replace('/\s*\n\s*(?:\[ERROR\]\s*)?/', ' ', $display);
    }

    private static function assertSecretAbsent(string $display, WebhookEndpoint $endpoint): void
    {
        foreach ([self::SECRET, self::ROTATED, self::WHSEC, (string) $endpoint->getSecretCiphertext()] as $forbidden) {
            if ('' !== $forbidden) {
                self::assertStringNotContainsString($forbidden, $display);
            }
        }
    }
}

// - revised 2026-12-03 (endpoint mode: required on create, changeable, shown)
// - revised 2026-12-08 (option --classifier-rate-limit, classifier agent as any string)
