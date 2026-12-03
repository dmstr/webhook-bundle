<?php

// file generated with AI assistance: Claude Code - 2026-12-03 18:42:09 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\Tests\Unit\Command;

use Dmstr\Webhook\Command\AbstractRouteCommand;
use Dmstr\Webhook\Command\RouteCreateCommand;
use Dmstr\Webhook\Command\RouteDeleteCommand;
use Dmstr\Webhook\Command\RouteListCommand;
use Dmstr\Webhook\Command\RouteShowCommand;
use Dmstr\Webhook\Command\RouteUpdateCommand;
use Dmstr\Webhook\Entity\WebhookRoute;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * Kernel- and database-free: the `webhook:route:*` console twins against
 * {@see InMemoryRouteStore} with the entity's real constraints and the real
 * check of the filters against the adapter declaration (the test adapter
 * `test_filters`). Create, update, delete, list and show; addressing by
 * UUID or by name with `--endpoint`; the typing rule of `--filter` and
 * `--variable`; the validation errors of the API, including a duplicate
 * name per endpoint. The audit entries and the flush against the database
 * are covered by {@see \Dmstr\Webhook\Tests\Integration\Command\WebhookCommandsDatabaseTest}
 * (group `database`).
 */
final class RouteCommandsTest extends TestCase
{
    private InMemoryRouteStore $store;

    protected function setUp(): void
    {
        $this->store = new InMemoryRouteStore();
    }

    public function testCreateStoresEveryField(): void
    {
        $endpoint = $this->store->endpoint('gitlab-main');
        $tester = $this->tester(RouteCreateCommand::class);

        $exitCode = $tester->execute([
            'name' => ' mention ',
            '--endpoint' => 'gitlab-main',
            '--event-type' => 'note',
            '--filter' => ['noteable_type=MergeRequest', 'project_id=42', 'confidential=false'],
            '--process-definition-key' => 'answer-mention',
            '--variable' => ['language=en', 'depth=2', 'dryRun=true', 'ref="42"', 'flag="true"'],
            '--agent' => '/api/agents/reviewer',
            '--priority' => '-5',
            '--active' => 'false',
        ]);

        self::assertSame(Command::SUCCESS, $exitCode, $tester->getDisplay());
        self::assertCount(1, $this->store->routes);
        $route = array_values($this->store->routes)[0];
        self::assertSame($endpoint, $route->getEndpoint());
        self::assertSame('mention', $route->getName());
        self::assertSame('note', $route->getEventType());
        self::assertSame(['noteable_type' => 'MergeRequest', 'project_id' => 42, 'confidential' => false], $route->getFilters());
        self::assertSame('answer-mention', $route->getProcessDefinitionKey());
        self::assertSame(['language' => 'en', 'depth' => 2, 'dryRun' => true, 'ref' => '42', 'flag' => 'true'], $route->getVariables());
        self::assertSame('/api/agents/reviewer', $route->getAgent());
        self::assertSame(-5, $route->getPriority());
        self::assertFalse($route->isActive());
        self::assertSame(1, $this->store->flushes);

        $display = self::flat($tester->getDisplay());
        self::assertStringContainsString('Webhook route "mention" created', $display);
        self::assertStringContainsString('noteable_type="MergeRequest", project_id=42, confidential=false', $display);
        self::assertStringContainsString('ref="42", flag="true"', $display);
        self::assertStringContainsString('gitlab-main ('.$endpoint->getId().')', $display);
    }

    public function testCreateTakesTheDefaults(): void
    {
        $endpoint = $this->store->endpoint('plain');
        $tester = $this->tester(RouteCreateCommand::class);

        self::assertSame(Command::SUCCESS, $tester->execute(['name' => 'catch-all', '--endpoint' => (string) $endpoint->getId(), '--process-definition-key' => 'triage']), $tester->getDisplay());

        $route = array_values($this->store->routes)[0];
        self::assertNull($route->getEventType());
        self::assertSame([], $route->getFilters());
        self::assertSame([], $route->getVariables());
        self::assertNull($route->getAgent());
        self::assertSame(0, $route->getPriority());
        self::assertTrue($route->isActive());
        self::assertMatchesRegularExpression('/eventType\s+any/', $tester->getDisplay());
    }

    /**
     * @return iterable<string, array{array<string, mixed>, string}>
     */
    public static function invalidCreations(): iterable
    {
        yield 'undeclared attribute' => [['--filter' => ['labels=bug']], 'filters[labels]: The adapter "test_filters" declares no filter attribute "labels"; declared: confidential, noteable_type, project_id.'];
        yield 'integer given as string' => [['--filter' => ['project_id="42"']], 'filters[project_id]: The filter attribute "project_id" of the adapter "test_filters" expects a value of the kind integer, not string.'];
        yield 'boolean given as string' => [['--filter' => ['confidential="false"']], 'filters[confidential]: The filter attribute "confidential" of the adapter "test_filters" expects a value of the kind boolean, not string.'];
        yield 'filter name not snake case' => [['--filter' => ['NoteableType=Issue']], 'filters: A filter name is a lower snake_case attribute name'];
        yield 'variable name with a dash' => [['--variable' => ['dry-run=true']], 'variables: A variable name consists of'];
        yield 'missing process definition key' => [['--process-definition-key' => null], 'processDefinitionKey:'];
        yield 'blank name' => [['name' => ' '], 'name:'];
        yield 'priority out of range' => [['--priority' => '1000001'], 'priority:'];
    }

    /**
     * @param array<string, mixed> $override null leaves the option out
     */
    #[DataProvider('invalidCreations')]
    public function testCreateValidatesLikeTheApi(array $override, string $message): void
    {
        $this->store->endpoint('rules');
        $input = array_filter($override + ['name' => 'rule', '--endpoint' => 'rules', '--process-definition-key' => 'process'], static fn (mixed $value): bool => null !== $value);
        $tester = $this->tester(RouteCreateCommand::class);

        self::assertSame(Command::FAILURE, $tester->execute($input));

        $display = self::flat($tester->getDisplay());
        self::assertStringContainsString('is invalid', $display);
        self::assertStringContainsString($message, $display);
        self::assertSame([], $this->store->routes);
        self::assertSame(0, $this->store->flushes);
    }

    public function testFiltersOnAnEndpointWithoutEnabledAdapterAreRejected(): void
    {
        $this->store->endpoint('legacy', 'gitlab');
        $tester = $this->tester(RouteCreateCommand::class);

        self::assertSame(Command::FAILURE, $tester->execute(['name' => 'rule', '--endpoint' => 'legacy', '--process-definition-key' => 'p', '--filter' => ['project_id=1']]));
        self::assertStringContainsString('filters: The source type "gitlab" of the endpoint is not an enabled adapter', self::flat($tester->getDisplay()));

        self::assertSame(Command::SUCCESS, $tester->execute(['name' => 'rule', '--endpoint' => 'legacy', '--process-definition-key' => 'p']), $tester->getDisplay());
    }

    public function testADuplicateNamePerEndpointIsRejected(): void
    {
        $first = $this->store->endpoint('first');
        $this->store->endpoint('second');
        $this->store->route($first, 'mention');
        $tester = $this->tester(RouteCreateCommand::class);

        self::assertSame(Command::FAILURE, $tester->execute(['name' => 'mention', '--endpoint' => 'first', '--process-definition-key' => 'p']));
        self::assertStringContainsString('name: The endpoint already has a route with this name.', self::flat($tester->getDisplay()));
        self::assertCount(1, $this->store->routes);

        self::assertSame(Command::SUCCESS, $tester->execute(['name' => 'mention', '--endpoint' => 'second', '--process-definition-key' => 'p']), $tester->getDisplay());
        self::assertCount(2, $this->store->routes);
    }

    /**
     * @return iterable<string, array{array<string, mixed>, string}>
     */
    public static function unparsableOptions(): iterable
    {
        yield 'no endpoint' => [['--endpoint' => null], '--endpoint is required'];
        yield 'unknown endpoint' => [['--endpoint' => 'nowhere'], 'Webhook endpoint "nowhere" not found.'];
        yield 'filter without =' => [['--filter' => ['project_id']], '--filter must be name=value, "project_id" given.'];
        yield 'filter without name' => [['--filter' => ['=42']], '--filter must be name=value'];
        yield 'filter twice' => [['--filter' => ['project_id=1', 'project_id=2']], '--filter: "project_id" is given more than once.'];
        yield 'filter null' => [['--filter' => ['project_id=null']], '--filter project_id: the value must be a string, an integer or a boolean'];
        yield 'filter float' => [['--filter' => ['project_id=1.5']], '--filter project_id: the value must be'];
        yield 'variable array' => [['--variable' => ['ids=[1,2]']], '--variable ids: the value must be'];
        yield 'priority' => [['--priority' => 'high'], '--priority must be an integer.'];
        yield 'active' => [['--active' => 'maybe'], '--active must be true or false.'];
    }

    /**
     * @param array<string, mixed> $override null leaves the option out
     */
    #[DataProvider('unparsableOptions')]
    public function testUnparsableOptionsFailWithoutWriting(array $override, string $message): void
    {
        $this->store->endpoint('rules');
        $input = array_filter($override + ['name' => 'rule', '--endpoint' => 'rules', '--process-definition-key' => 'process'], static fn (mixed $value): bool => null !== $value);
        $tester = $this->tester(RouteCreateCommand::class);

        self::assertSame(Command::FAILURE, $tester->execute($input));

        self::assertStringContainsString($message, self::flat($tester->getDisplay()));
        self::assertSame([], $this->store->routes);
        self::assertSame(0, $this->store->flushes);
    }

    public function testUpdateByNameChangesOnlyTheGivenFieldsAndReplacesMaps(): void
    {
        $endpoint = $this->store->endpoint('gitlab-main');
        $route = $this->store->route($endpoint, 'mention')
            ->setEventType('note')
            ->setFilters(['project_id' => 1, 'confidential' => false])
            ->setVariables(['language' => 'en'])
            ->setAgent('/api/agents/a');
        $tester = $this->tester(RouteUpdateCommand::class);

        self::assertSame(Command::SUCCESS, $tester->execute([
            'route' => 'mention',
            '--endpoint' => 'gitlab-main',
            '--name' => 'mention-mr',
            '--filter' => ['noteable_type=MergeRequest'],
            '--priority' => '3',
        ]), $tester->getDisplay());

        self::assertSame('mention-mr', $route->getName());
        self::assertSame(['noteable_type' => 'MergeRequest'], $route->getFilters());
        self::assertSame(3, $route->getPriority());
        self::assertSame('note', $route->getEventType());
        self::assertSame(['language' => 'en'], $route->getVariables());
        self::assertSame('/api/agents/a', $route->getAgent());
        self::assertSame($endpoint, $route->getEndpoint());
        self::assertSame(1, $this->store->flushes);
        self::assertStringContainsString('Webhook route "mention-mr" updated', self::flat($tester->getDisplay()));
    }

    public function testUpdateByUuidClearsOptionalFieldsAndMaps(): void
    {
        $route = $this->store->route($this->store->endpoint('clear'), 'rule')
            ->setEventType('note')
            ->setFilters(['project_id' => 1])
            ->setVariables(['language' => 'en'])
            ->setAgent('/api/agents/a');
        $tester = $this->tester(RouteUpdateCommand::class);

        self::assertSame(Command::SUCCESS, $tester->execute([
            'route' => (string) $route->getId(),
            '--event-type' => '',
            '--filter' => [''],
            '--variable' => [''],
            '--agent' => '',
            '--active' => 'false',
        ]), $tester->getDisplay());

        self::assertNull($route->getEventType());
        self::assertSame([], $route->getFilters());
        self::assertSame([], $route->getVariables());
        self::assertNull($route->getAgent());
        self::assertFalse($route->isActive());
    }

    public function testARejectedUpdateRefreshesAndDoesNotFlush(): void
    {
        $route = $this->store->route($this->store->endpoint('reject'), 'rule');
        $tester = $this->tester(RouteUpdateCommand::class);

        self::assertSame(Command::FAILURE, $tester->execute(['route' => (string) $route->getId(), '--filter' => ['labels=bug']]));
        self::assertStringContainsString('filters[labels]', self::flat($tester->getDisplay()));

        self::assertSame(Command::FAILURE, $tester->execute(['route' => (string) $route->getId(), '--priority' => 'first']));
        self::assertStringContainsString('--priority must be an integer.', self::flat($tester->getDisplay()));

        self::assertSame(2, $this->store->refreshes);
        self::assertSame(0, $this->store->flushes);
    }

    public function testAddressing(): void
    {
        $first = $this->store->endpoint('first');
        $second = $this->store->endpoint('second');
        $route = $this->store->route($first, 'shared');
        $this->store->route($second, 'shared');
        $tester = $this->tester(RouteShowCommand::class);

        // By UUID, with or without its own endpoint.
        foreach ([['route' => (string) $route->getId()], ['route' => (string) $route->getId(), '--endpoint' => 'first']] as $input) {
            self::assertSame(Command::SUCCESS, $tester->execute($input), $tester->getDisplay());
            self::assertStringContainsString((string) $route->getId(), $tester->getDisplay());
        }

        // By name and endpoint (slug or UUID).
        foreach (['first', (string) $first->getId()] as $endpoint) {
            self::assertSame(Command::SUCCESS, $tester->execute(['route' => 'shared', '--endpoint' => $endpoint]), $tester->getDisplay());
            self::assertStringContainsString((string) $route->getId(), $tester->getDisplay());
        }

        // A UUID of another endpoint's route, a name without endpoint, unknown names and endpoints.
        $failures = [
            [['route' => (string) $route->getId(), '--endpoint' => 'second'], 'not found at endpoint "second"'],
            [['route' => 'shared'], 'address a route by its UUID, or by its name with --endpoint'],
            [['route' => 'missing', '--endpoint' => 'first'], 'Webhook route "missing" not found at endpoint "first".'],
            [['route' => 'shared', '--endpoint' => 'nowhere'], 'Webhook endpoint "nowhere" not found.'],
            [['route' => '0193a5c4-7e2b-7c1d-9f3e-2a4b6c8d0e1f'], 'Webhook route "0193a5c4-7e2b-7c1d-9f3e-2a4b6c8d0e1f" not found.'],
        ];
        foreach ($failures as [$input, $message]) {
            self::assertSame(Command::FAILURE, $tester->execute($input));
            self::assertStringContainsString($message, self::flat($tester->getDisplay()));
        }
    }

    public function testShowPrintsEveryField(): void
    {
        $route = $this->store->route($this->store->endpoint('shown'), 'rule')
            ->setFilters(['project_id' => 42, 'noteable_type' => 'Issue'])
            ->setVariables(['ref' => '42', 'dryRun' => true]);
        $tester = $this->tester(RouteShowCommand::class);

        self::assertSame(Command::SUCCESS, $tester->execute(['route' => (string) $route->getId()]));

        $display = $tester->getDisplay();
        foreach (['id', 'endpoint', 'name', 'eventType', 'filters', 'processDefinitionKey', 'variables', 'agent', 'priority', 'active', 'createdAt', 'updatedAt'] as $field) {
            self::assertMatchesRegularExpression('/^\s*'.$field.'\s/m', $display);
        }
        self::assertStringContainsString('project_id=42, noteable_type="Issue"', $display);
        self::assertStringContainsString('ref="42", dryRun=true', $display);
    }

    public function testListOrdersByPriorityAndFilters(): void
    {
        $first = $this->store->endpoint('first');
        $second = $this->store->endpoint('second');
        $this->store->route($first, 'later', 10);
        $this->store->route($first, 'earlier', -1)->setActive(false);
        $this->store->route($second, 'other')->setEventType('note');
        $tester = $this->tester(RouteListCommand::class);

        self::assertSame(Command::SUCCESS, $tester->execute([]));
        $display = $tester->getDisplay();
        self::assertStringContainsString('3 row(s).', $display);
        self::assertLessThan(strpos($display, 'other'), strpos($display, 'earlier'));
        self::assertLessThan(strpos($display, 'later'), strpos($display, 'other'));

        self::assertSame(Command::SUCCESS, $tester->execute(['--endpoint' => 'first']));
        self::assertStringContainsString('2 row(s).', $tester->getDisplay());
        self::assertStringNotContainsString('other', $tester->getDisplay());

        self::assertSame(Command::SUCCESS, $tester->execute(['--endpoint' => 'first', '--active' => 'false']));
        self::assertStringContainsString('1 row(s).', $tester->getDisplay());
        self::assertStringContainsString('earlier', $tester->getDisplay());

        self::assertSame(Command::SUCCESS, $tester->execute(['--event-type' => 'note']));
        self::assertStringContainsString('1 row(s).', $tester->getDisplay());
        self::assertStringContainsString('other', $tester->getDisplay());

        self::assertSame(Command::SUCCESS, $tester->execute(['--name' => 'missing']));
        self::assertStringContainsString('No webhook routes found.', $tester->getDisplay());

        self::assertSame(Command::FAILURE, $tester->execute(['--endpoint' => 'nowhere']));
        self::assertSame(Command::FAILURE, $tester->execute(['--limit' => '0']));
        self::assertSame(Command::FAILURE, $tester->execute(['--active' => 'maybe']));
    }

    public function testDeleteRemovesTheRoute(): void
    {
        $endpoint = $this->store->endpoint('doomed');
        $route = $this->store->route($endpoint, 'rule');
        $kept = $this->store->route($endpoint, 'kept');

        $tester = $this->tester(RouteDeleteCommand::class);
        self::assertSame(Command::SUCCESS, $tester->execute(['route' => 'rule', '--endpoint' => 'doomed', '--force' => true]));

        self::assertSame([(string) $kept->getId() => $kept], $this->store->routes);
        self::assertSame(1, $this->store->flushes);
        self::assertStringContainsString(\sprintf('Webhook route "rule" (%s) of endpoint "doomed" deleted.', $route->getId()), self::flat($tester->getDisplay()));
    }

    public function testDeleteAsksAndKeepsTheRouteWithoutConfirmation(): void
    {
        $route = $this->store->route($this->store->endpoint('kept'), 'rule');
        $id = (string) $route->getId();

        $tester = $this->tester(RouteDeleteCommand::class);
        $tester->setInputs(['no']);
        self::assertSame(Command::FAILURE, $tester->execute(['route' => $id], ['interactive' => true]));
        self::assertStringContainsString('Nothing deleted.', $tester->getDisplay());

        self::assertSame(Command::FAILURE, $tester->execute(['route' => $id], ['interactive' => false]));
        self::assertCount(1, $this->store->routes);
        self::assertSame(0, $this->store->flushes);

        $tester->setInputs(['yes']);
        self::assertSame(Command::SUCCESS, $tester->execute(['route' => $id], ['interactive' => true]));
        self::assertSame([], $this->store->routes);

        self::assertSame(Command::FAILURE, $tester->execute(['route' => $id, '--force' => true]));
    }

    /**
     * @return iterable<string, array{string, string|int|bool}>
     */
    public static function mapValues(): iterable
    {
        yield 'true' => ['true', true];
        yield 'false' => ['false', false];
        yield 'integer' => ['42', 42];
        yield 'negative integer' => [' -7 ', -7];
        yield 'quoted integer' => ['"42"', '42'];
        yield 'quoted boolean' => ['"true"', 'true'];
        yield 'quoted with spaces' => ['" a b "', ' a b '];
        yield 'plain string' => ['MergeRequest', 'MergeRequest'];
        yield 'leading zero' => ['042', '042'];
        yield 'upper-case boolean' => ['True', 'True'];
        yield 'empty' => ['', ''];
        yield 'url' => ['https://example.com/a=b', 'https://example.com/a=b'];
    }

    #[DataProvider('mapValues')]
    public function testTheTypingRuleOfMapValues(string $value, string|int|bool $expected): void
    {
        self::assertSame($expected, AbstractRouteCommand::parseMapValue($value, 'filter', 'name'));
        self::assertSame(['name', $expected], AbstractRouteCommand::parseMapEntry('name='.$value, 'filter'));
    }

    public function testMapsAreFormattedInTheNotationOfTheOptions(): void
    {
        $map = ['a' => 'x', 'b' => 42, 'c' => true, 'd' => '42', 'e' => 'path/ü'];

        self::assertSame('a="x", b=42, c=true, d="42", e="path/ü"', AbstractRouteCommand::formatMap($map));
        self::assertSame('-', AbstractRouteCommand::formatMap([]));
        $entries = array_map(trim(...), explode(',', AbstractRouteCommand::formatMap($map)));
        self::assertSame($map, AbstractRouteCommand::parseMap($entries, 'filter'));
        self::assertSame([], AbstractRouteCommand::parseMap([' '], 'filter'));
    }

    public function testEveryWriteCommandDocumentsTheTypingRule(): void
    {
        foreach ([RouteCreateCommand::class, RouteUpdateCommand::class] as $class) {
            $help = $this->command($class)->getHelp();
            self::assertStringContainsString('read as', $help, $class);
            self::assertStringContainsString('JSON', $help, $class);
        }
        self::assertSame(['Default', 'webhook_route_filters'], WebhookRoute::VALIDATION_GROUPS);
    }

    /**
     * @param class-string<RouteCreateCommand|RouteUpdateCommand|RouteShowCommand|RouteListCommand|RouteDeleteCommand> $class
     */
    private function tester(string $class): CommandTester
    {
        return new CommandTester($this->command($class));
    }

    /**
     * @param class-string<RouteCreateCommand|RouteUpdateCommand|RouteShowCommand|RouteListCommand|RouteDeleteCommand> $class
     */
    private function command(string $class): Command
    {
        $entityManager = $this->store->entityManager($this);

        return match ($class) {
            RouteCreateCommand::class, RouteUpdateCommand::class => new $class($entityManager, $this->store->validator),
            default => new $class($entityManager),
        };
    }

    /** The output without the line breaks and frame of SymfonyStyle blocks. */
    private static function flat(string $display): string
    {
        return (string) preg_replace('/\s*\n\s*(?:\[ERROR\]\s*)?/', ' ', $display);
    }
}
