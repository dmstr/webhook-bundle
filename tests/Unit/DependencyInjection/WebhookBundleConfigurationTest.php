<?php

// file generated with AI assistance: Claude Code - 2026-11-30 21:46:11 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\Tests\Unit\DependencyInjection;

use Dmstr\Webhook\Answer\AnswerHandler;
use Dmstr\Webhook\Answer\ErrorAnswerHandler;
use Dmstr\Webhook\Process\Start\ProcessStartCatchUp;
use Dmstr\Webhook\Process\Start\ProcessStartCatchUpResult;
use Dmstr\Webhook\Process\Start\ProcessStarter;
use Dmstr\Webhook\Retention\PruneWebhookEvents;
use Dmstr\Webhook\Retention\WebhookEventPruneResult;
use Dmstr\Webhook\Retention\WebhookEventPruner;
use Dmstr\Webhook\WebhookBundle;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\DependencyInjection\Reference;

/**
 * The bundle configuration `dmstr_webhook` and the container parameters it
 * publishes: only `passthrough` is enabled by default, the body cap
 * defaults to and is capped at 1 MiB, the rate limit defaults to 60 per
 * minute, the window of the process start catch-up defaults to 300 seconds
 * (minimum age) to 86400 seconds (age limit), and the age limit must exceed
 * the minimum age and the lease of a start claim. The settings of the answer
 * worker (`answer`) default to the handlers' defaults with an empty tool map,
 * arrive at the handlers' arguments with tool names kept verbatim, and
 * reject an invalid lease, attempt limit, retry delay or tool map. The
 * retention of events (`retention.days`) defaults to 90 days, arrives at
 * the pruner and is rejected outside 1 to 36500. Loads the
 * extension into a bare ContainerBuilder; no kernel, no database.
 */
final class WebhookBundleConfigurationTest extends TestCase
{
    public function testDefaults(): void
    {
        $container = self::load([]);

        self::assertSame(['passthrough' => true], $container->getParameter('dmstr_webhook.adapters'));
        self::assertSame(['passthrough'], $container->getParameter('dmstr_webhook.enabled_adapters'));
        self::assertSame(1048576, $container->getParameter('dmstr_webhook.body_cap'));
        self::assertSame(60, $container->getParameter('dmstr_webhook.rate_limit'));
        self::assertSame(300, $container->getParameter('dmstr_webhook.catch_up.min_age'));
        self::assertSame(86400, $container->getParameter('dmstr_webhook.catch_up.max_age'));
        self::assertSame(300, ProcessStartCatchUp::DEFAULT_MIN_AGE);
        self::assertSame(86400, ProcessStartCatchUp::DEFAULT_MAX_AGE);
        self::assertSame(90, $container->getParameter('dmstr_webhook.retention.days'));
    }

    public function testTheRetentionArrivesAtThePruner(): void
    {
        $container = self::load(['retention' => ['days' => 30]]);

        self::assertSame(30, $container->getParameter('dmstr_webhook.retention.days'));
        $definition = $container->getDefinition(WebhookEventPruner::class);
        self::assertSame('%dmstr_webhook.retention.days%', $definition->getArgument('$defaultDays'));
        $clock = $definition->getArgument('$clock');
        self::assertInstanceOf(Reference::class, $clock);
        self::assertSame('clock', (string) $clock);
        self::assertSame(ContainerInterface::IGNORE_ON_INVALID_REFERENCE, $clock->getInvalidBehavior());
        self::assertTrue($definition->isAutowired());
        self::assertFalse($definition->hasTag('container.excluded'));

        // The message and the result are value objects: no definition, or
        // only the abstract `container.excluded` marker.
        foreach ([PruneWebhookEvents::class, WebhookEventPruneResult::class] as $class) {
            $valueObject = $container->hasDefinition($class) ? $container->getDefinition($class) : null;
            self::assertTrue(null === $valueObject || ($valueObject->isAbstract() && $valueObject->hasTag('container.excluded')), $class);
        }
    }

    public function testTheRetentionAcceptsItsBounds(): void
    {
        self::assertSame(1, self::load(['retention' => ['days' => 1]])->getParameter('dmstr_webhook.retention.days'));
        self::assertSame(WebhookEventPruner::MAX_DAYS, self::load(['retention' => ['days' => WebhookEventPruner::MAX_DAYS]])->getParameter('dmstr_webhook.retention.days'));
    }

    /** @return iterable<string, array{mixed}> */
    public static function invalidRetentions(): iterable
    {
        yield 'zero' => [0];
        yield 'negative' => [-1];
        yield 'beyond the maximum' => [WebhookEventPruner::MAX_DAYS + 1];
        yield 'not an integer' => ['90 days'];
    }

    #[DataProvider('invalidRetentions')]
    public function testAnInvalidRetentionIsRejected(mixed $days): void
    {
        $this->expectException(InvalidConfigurationException::class);
        self::load(['retention' => ['days' => $days]]);
    }

    public function testTheCatchUpServiceGetsTheWindowFromTheConfiguration(): void
    {
        $container = self::load(['catch_up' => ['min_age' => 60, 'max_age' => 3600]]);

        self::assertSame(60, $container->getParameter('dmstr_webhook.catch_up.min_age'));
        self::assertSame(3600, $container->getParameter('dmstr_webhook.catch_up.max_age'));
        $definition = $container->getDefinition(ProcessStartCatchUp::class);
        self::assertSame('%dmstr_webhook.catch_up.min_age%', $definition->getArgument('$minAgeSeconds'));
        self::assertSame('%dmstr_webhook.catch_up.max_age%', $definition->getArgument('$maxAgeSeconds'));
        $clock = $definition->getArgument('$clock');
        self::assertInstanceOf(Reference::class, $clock);
        self::assertSame('clock', (string) $clock);
        self::assertSame(ContainerInterface::IGNORE_ON_INVALID_REFERENCE, $clock->getInvalidBehavior());
        self::assertTrue($definition->isAutowired());
        self::assertFalse($definition->hasTag('container.excluded'));

        // The result is a value object: no definition, or only the abstract
        // `container.excluded` marker of an uncompiled container.
        $result = $container->hasDefinition(ProcessStartCatchUpResult::class) ? $container->getDefinition(ProcessStartCatchUpResult::class) : null;
        self::assertTrue(null === $result || ($result->isAbstract() && $result->hasTag('container.excluded')));
    }

    public function testOneBoundOfTheCatchUpWindowKeepsTheOtherDefault(): void
    {
        $container = self::load(['catch_up' => ['min_age' => 120]]);

        self::assertSame(120, $container->getParameter('dmstr_webhook.catch_up.min_age'));
        self::assertSame(86400, $container->getParameter('dmstr_webhook.catch_up.max_age'));
    }

    /** @return iterable<string, array{array<string, mixed>}> */
    public static function invalidCatchUpWindows(): iterable
    {
        yield 'minimum age zero' => [['min_age' => 0]];
        yield 'negative minimum age' => [['min_age' => -1]];
        yield 'age limit zero' => [['max_age' => 0]];
        yield 'age limit below the minimum age' => [['min_age' => 3600, 'max_age' => 1800]];
        yield 'age limit equal to the minimum age' => [['min_age' => 3600, 'max_age' => 3600]];
        yield 'age limit equal to the lease' => [['min_age' => 60, 'max_age' => ProcessStarter::LEASE_SECONDS]];
        yield 'age limit below the default minimum age' => [['max_age' => 200]];
        yield 'not an integer' => [['min_age' => '5 minutes']];
    }

    /**
     * @param array<string, mixed> $catchUp
     */
    #[DataProvider('invalidCatchUpWindows')]
    public function testAnInvalidCatchUpWindowIsRejected(array $catchUp): void
    {
        $this->expectException(InvalidConfigurationException::class);
        self::load(['catch_up' => $catchUp]);
    }

    public function testAnAgeLimitJustAboveTheLeaseIsAccepted(): void
    {
        $container = self::load(['catch_up' => ['min_age' => 60, 'max_age' => ProcessStarter::LEASE_SECONDS + 1]]);

        self::assertSame(ProcessStarter::LEASE_SECONDS + 1, $container->getParameter('dmstr_webhook.catch_up.max_age'));
    }

    public function testTheAnswerSettingsDefault(): void
    {
        $container = self::load([]);

        $handler = $container->getDefinition(AnswerHandler::class);
        self::assertSame(AnswerHandler::DEFAULT_CLAIM_LEASE, $handler->getArgument('$claimLease'));
        self::assertSame(AnswerHandler::DEFAULT_MAX_ATTEMPTS, $handler->getArgument('$maxAttempts'));
        self::assertSame(AnswerHandler::DEFAULT_RETRY_DELAY, $handler->getArgument('$retryDelay'));
        self::assertSame([], $handler->getArgument('$toolProjectArguments'), 'no tool names shipped: every tool call is refused');
        self::assertSame(AnswerHandler::DEFAULT_CLAIM_LEASE, $container->getDefinition(ErrorAnswerHandler::class)->getArgument('$claimLease'));
        self::assertSame([600, 3, 30], [AnswerHandler::DEFAULT_CLAIM_LEASE, AnswerHandler::DEFAULT_MAX_ATTEMPTS, AnswerHandler::DEFAULT_RETRY_DELAY]);
    }

    public function testTheAnswerSettingsArriveAtTheHandlers(): void
    {
        $tools = ['gitlab-mcp.get_issue' => 'project_id', 'Search.Notes-v2' => 'project-path', 'share%d' => 'p%s'];
        $container = self::load(['answer' => ['claim_lease' => 1, 'max_attempts' => 7, 'retry_delay' => 0, 'tool_project_arguments' => $tools]]);

        $handler = $container->getDefinition(AnswerHandler::class);
        self::assertSame(1, $handler->getArgument('$claimLease'));
        self::assertSame(7, $handler->getArgument('$maxAttempts'));
        self::assertSame(0, $handler->getArgument('$retryDelay'));
        // Keys verbatim (no `-` to `_`, no lower-casing); a `%` escaped, so
        // the container resolves no parameter in it.
        self::assertSame(['gitlab-mcp.get_issue' => 'project_id', 'Search.Notes-v2' => 'project-path', 'share%%d' => 'p%%s'], $handler->getArgument('$toolProjectArguments'));
        self::assertSame(1, $container->getDefinition(ErrorAnswerHandler::class)->getArgument('$claimLease'));
    }

    /** @return iterable<string, array{array<string, mixed>}> */
    public static function invalidAnswerSettings(): iterable
    {
        yield 'lease zero' => [['claim_lease' => 0]];
        yield 'attempts zero' => [['max_attempts' => 0]];
        yield 'negative retry delay' => [['retry_delay' => -1]];
        yield 'lease not an integer' => [['claim_lease' => '10 minutes']];
        yield 'empty tool name' => [['tool_project_arguments' => ['' => 'project_id']]];
        yield 'empty argument name' => [['tool_project_arguments' => ['gitlab.get_issue' => '']]];
        yield 'integer argument name' => [['tool_project_arguments' => ['gitlab.get_issue' => 1]]];
        yield 'boolean argument name' => [['tool_project_arguments' => ['gitlab.get_issue' => true]]];
        yield 'null argument name' => [['tool_project_arguments' => ['gitlab.get_issue' => null]]];
        yield 'list instead of a map' => [['tool_project_arguments' => ['project_id']]];
        yield 'array as argument name' => [['tool_project_arguments' => ['gitlab.get_issue' => ['project_id']]]];
    }

    /**
     * @param array<string, mixed> $answer
     */
    #[DataProvider('invalidAnswerSettings')]
    public function testInvalidAnswerSettingsAreRejected(array $answer): void
    {
        $this->expectException(InvalidConfigurationException::class);
        self::load(['answer' => $answer]);
    }

    public function testTheWriteToolsDefaultToNoneAndThe0100ConfigurationBuildsUnchanged(): void
    {
        self::assertSame([], self::load([])->getDefinition(AnswerHandler::class)->getArgument('$writeTools'));

        $tools = ['gitlab-mcp.get_issue' => 'project_id', 'search_notes' => 'project-path'];
        $handler = self::load(['answer' => ['tool_project_arguments' => $tools]])->getDefinition(AnswerHandler::class);
        self::assertSame($tools, $handler->getArgument('$toolProjectArguments'));
        self::assertSame([], $handler->getArgument('$writeTools'), 'every mapped tool stays a read tool');
    }

    public function testTheWriteToolsArriveAtTheHandlerWithTheirNamesVerbatim(): void
    {
        $tools = ['create_issue' => 'project_id', 'Move-Issue.v2' => 'project-id', 'share%d' => 'p'];
        $writeTools = [
            'create_issue' => ['free_text_arguments' => ['title', 'description'], 'allowed_arguments' => ['confidential']],
            'Move-Issue.v2' => ['additional_project_arguments' => ['target-project_id'], 'free_text_arguments' => ['Body-Text'], 'allowed_arguments' => ['Due.Date']],
            'share%d' => ['additional_project_arguments' => ['t%s'], 'free_text_arguments' => ['x%y'], 'allowed_arguments' => ['a%b']],
        ];

        $handler = self::load(['answer' => ['tool_project_arguments' => $tools, 'write_tools' => $writeTools]])->getDefinition(AnswerHandler::class);

        // Keys and names verbatim (no `-` to `_`, no lower-casing), the
        // optional list filled in, and every `%` escaped.
        self::assertSame([
            'create_issue' => ['free_text_arguments' => ['title', 'description'], 'allowed_arguments' => ['confidential'], 'additional_project_arguments' => []],
            'Move-Issue.v2' => ['additional_project_arguments' => ['target-project_id'], 'free_text_arguments' => ['Body-Text'], 'allowed_arguments' => ['Due.Date']],
            'share%%d' => ['additional_project_arguments' => ['t%%s'], 'free_text_arguments' => ['x%%y'], 'allowed_arguments' => ['a%%b']],
        ], $handler->getArgument('$writeTools'));
    }

    public function testAnEmptyFreeTextDeclarationIsValid(): void
    {
        $handler = self::load(['answer' => [
            'tool_project_arguments' => ['close_issue' => 'project_id'],
            'write_tools' => ['close_issue' => ['free_text_arguments' => [], 'allowed_arguments' => ['state_event']]],
        ]])->getDefinition(AnswerHandler::class);

        self::assertSame(['close_issue' => ['free_text_arguments' => [], 'allowed_arguments' => ['state_event'], 'additional_project_arguments' => []]], $handler->getArgument('$writeTools'));
    }

    /**
     * `allowed_arguments: []` is a declaration (no further arguments) and
     * builds; the key missing fails the build ({@see self::invalidWriteTools()}).
     */
    public function testAnEmptyAllowedDeclarationIsValidAndDiffersFromAMissingOne(): void
    {
        $handler = self::load(['answer' => [
            'tool_project_arguments' => ['close_issue' => 'project_id'],
            'write_tools' => ['close_issue' => ['free_text_arguments' => ['title'], 'allowed_arguments' => []]],
        ]])->getDefinition(AnswerHandler::class);
        self::assertSame(['close_issue' => ['free_text_arguments' => ['title'], 'allowed_arguments' => [], 'additional_project_arguments' => []]], $handler->getArgument('$writeTools'));

        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage('allowed_arguments');
        self::load(['answer' => [
            'tool_project_arguments' => ['close_issue' => 'project_id'],
            'write_tools' => ['close_issue' => ['free_text_arguments' => ['title']]],
        ]]);
    }

    /** @return iterable<string, array{array<string, mixed>, string}> */
    public static function invalidWriteTools(): iterable
    {
        $tools = ['create_issue' => 'project_id'];
        $none = ['allowed_arguments' => []];
        yield 'free text missing' => [['tool_project_arguments' => $tools, 'write_tools' => ['create_issue' => $none]], 'free_text_arguments'];
        yield 'free text missing next to additional arguments' => [['tool_project_arguments' => $tools, 'write_tools' => ['create_issue' => ['additional_project_arguments' => ['target_project_id']] + $none]], 'free_text_arguments'];
        yield 'entry null' => [['tool_project_arguments' => $tools, 'write_tools' => ['create_issue' => null]], 'free_text_arguments'];
        yield 'free text null' => [['tool_project_arguments' => $tools, 'write_tools' => ['create_issue' => ['free_text_arguments' => null] + $none]], 'free_text_arguments'];
        yield 'free text true' => [['tool_project_arguments' => $tools, 'write_tools' => ['create_issue' => ['free_text_arguments' => true] + $none]], 'free_text_arguments'];
        yield 'free text a string' => [['tool_project_arguments' => $tools, 'write_tools' => ['create_issue' => ['free_text_arguments' => 'title'] + $none]], 'free_text_arguments'];
        yield 'allowed missing' => [['tool_project_arguments' => $tools, 'write_tools' => ['create_issue' => ['free_text_arguments' => []]]], 'allowed_arguments'];
        yield 'allowed missing next to additional arguments' => [['tool_project_arguments' => $tools, 'write_tools' => ['create_issue' => ['additional_project_arguments' => ['target_project_id'], 'free_text_arguments' => ['title']]]], 'allowed_arguments'];
        yield 'allowed null' => [['tool_project_arguments' => $tools, 'write_tools' => ['create_issue' => ['free_text_arguments' => [], 'allowed_arguments' => null]]], 'allowed_arguments'];
        yield 'allowed true' => [['tool_project_arguments' => $tools, 'write_tools' => ['create_issue' => ['free_text_arguments' => [], 'allowed_arguments' => true]]], 'allowed_arguments'];
        yield 'allowed a string' => [['tool_project_arguments' => $tools, 'write_tools' => ['create_issue' => ['free_text_arguments' => [], 'allowed_arguments' => 'confidential']]], 'allowed_arguments'];
        yield 'additional null' => [['tool_project_arguments' => $tools, 'write_tools' => ['create_issue' => ['additional_project_arguments' => null, 'free_text_arguments' => []] + $none]], 'additional_project_arguments'];
        yield 'tool not in the tool map' => [['tool_project_arguments' => $tools, 'write_tools' => ['delete_issue' => ['free_text_arguments' => []] + $none]], 'not in tool_project_arguments'];
        yield 'write tools without a tool map' => [['write_tools' => ['create_issue' => ['free_text_arguments' => []] + $none]], 'not in tool_project_arguments'];
        yield 'empty tool name' => [['tool_project_arguments' => $tools, 'write_tools' => ['' => ['free_text_arguments' => []] + $none]], 'non-empty tool names'];
        yield 'integer free-text name' => [['tool_project_arguments' => $tools, 'write_tools' => ['create_issue' => ['free_text_arguments' => [1]] + $none]], 'non-empty argument names'];
        yield 'boolean free-text name' => [['tool_project_arguments' => $tools, 'write_tools' => ['create_issue' => ['free_text_arguments' => [true]] + $none]], 'non-empty argument names'];
        yield 'empty free-text name' => [['tool_project_arguments' => $tools, 'write_tools' => ['create_issue' => ['free_text_arguments' => ['']] + $none]], 'non-empty argument names'];
        yield 'null additional name' => [['tool_project_arguments' => $tools, 'write_tools' => ['create_issue' => ['additional_project_arguments' => [null], 'free_text_arguments' => []] + $none]], 'non-empty argument names'];
        yield 'free text as a map' => [['tool_project_arguments' => $tools, 'write_tools' => ['create_issue' => ['free_text_arguments' => ['a' => 'title']] + $none]], 'non-empty argument names'];
        yield 'integer allowed name' => [['tool_project_arguments' => $tools, 'write_tools' => ['create_issue' => ['free_text_arguments' => [], 'allowed_arguments' => [1]]]], 'non-empty argument names'];
        yield 'boolean allowed name' => [['tool_project_arguments' => $tools, 'write_tools' => ['create_issue' => ['free_text_arguments' => [], 'allowed_arguments' => [false]]]], 'non-empty argument names'];
        yield 'empty allowed name' => [['tool_project_arguments' => $tools, 'write_tools' => ['create_issue' => ['free_text_arguments' => [], 'allowed_arguments' => ['']]]], 'non-empty argument names'];
        yield 'null allowed name' => [['tool_project_arguments' => $tools, 'write_tools' => ['create_issue' => ['free_text_arguments' => [], 'allowed_arguments' => [null]]]], 'non-empty argument names'];
        yield 'allowed as a map' => [['tool_project_arguments' => $tools, 'write_tools' => ['create_issue' => ['free_text_arguments' => [], 'allowed_arguments' => ['a' => 'confidential']]]], 'non-empty argument names'];
        yield 'additional equals the mapped argument' => [['tool_project_arguments' => $tools, 'write_tools' => ['create_issue' => ['additional_project_arguments' => ['project_id'], 'free_text_arguments' => []] + $none]], 'is its project argument'];
        yield 'free text equals the mapped argument' => [['tool_project_arguments' => $tools, 'write_tools' => ['create_issue' => ['free_text_arguments' => ['project_id']] + $none]], 'is its project argument'];
        yield 'allowed equals the mapped argument' => [['tool_project_arguments' => $tools, 'write_tools' => ['create_issue' => ['free_text_arguments' => [], 'allowed_arguments' => ['project_id']]]], 'the argument "project_id" of the write tool "create_issue" is its project argument'];
        yield 'argument both additional and free text' => [['tool_project_arguments' => $tools, 'write_tools' => ['create_issue' => ['additional_project_arguments' => ['target'], 'free_text_arguments' => ['title', 'target']] + $none]], 'is both'];
        yield 'allowed equals an additional project argument' => [['tool_project_arguments' => $tools, 'write_tools' => ['create_issue' => ['additional_project_arguments' => ['target'], 'free_text_arguments' => [], 'allowed_arguments' => ['target']]]], 'the argument "target" of the write tool "create_issue" is both an allowed argument and an additional project argument'];
        yield 'allowed equals a free-text argument' => [['tool_project_arguments' => $tools, 'write_tools' => ['create_issue' => ['free_text_arguments' => ['title'], 'allowed_arguments' => ['confidential', 'title']]]], 'the argument "title" of the write tool "create_issue" is both an allowed argument and a free-text argument'];
        yield 'unknown key' => [['tool_project_arguments' => $tools, 'write_tools' => ['create_issue' => ['free_text_arguments' => [], 'raw_arguments' => []] + $none]], 'raw_arguments'];
    }

    /**
     * @param array<string, mixed> $answer
     */
    #[DataProvider('invalidWriteTools')]
    public function testInvalidWriteToolsFailTheBuild(array $answer, string $reason): void
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage($reason);
        self::load(['answer' => $answer]);
    }

    public function testAdaptersAreSwitchedPerSource(): void
    {
        $container = self::load(['adapters' => ['gitlab' => true, 'basecamp' => false, 'passthrough' => false]]);

        self::assertSame(['basecamp' => false, 'gitlab' => true, 'passthrough' => false], $container->getParameter('dmstr_webhook.adapters'));
        self::assertSame(['gitlab'], $container->getParameter('dmstr_webhook.enabled_adapters'));
    }

    public function testLimitsAreConfigurable(): void
    {
        $container = self::load(['body_cap' => 65536, 'rate_limit' => 10]);

        self::assertSame(65536, $container->getParameter('dmstr_webhook.body_cap'));
        self::assertSame(10, $container->getParameter('dmstr_webhook.rate_limit'));
    }

    public function testBodyCapAboveOneMebibyteIsRejected(): void
    {
        $this->expectException(InvalidConfigurationException::class);
        self::load(['body_cap' => 1048577]);
    }

    public function testRateLimitBelowOneIsRejected(): void
    {
        $this->expectException(InvalidConfigurationException::class);
        self::load(['rate_limit' => 0]);
    }

    /**
     * @param array<string, mixed> $config
     */
    private static function load(array $config): ContainerBuilder
    {
        $container = new ContainerBuilder();
        $container->setParameter('kernel.environment', 'test');
        $container->setParameter('kernel.build_dir', sys_get_temp_dir());
        $extension = (new WebhookBundle())->getContainerExtension();
        self::assertNotNull($extension);
        self::assertSame('dmstr_webhook', $extension->getAlias());
        $extension->load([$config], $container);

        return $container;
    }
}

// - revised 2026-12-06 (window of the process start catch-up)
// - revised 2026-12-07 (settings of the answer worker)
// - revised 2026-12-08 (retention of events)
