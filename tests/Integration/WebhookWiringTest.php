<?php

// file generated with AI assistance: Claude Code - 2026-11-30 21:46:11 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\Tests\Integration;

use Dmstr\Webhook\Classifier\ClassifyEvent;
use Dmstr\Webhook\Entity\WebhookEndpoint;
use Dmstr\Webhook\Entity\WebhookRoute;
use Dmstr\Webhook\Process\Start\StartProcess;
use Dmstr\Webhook\Retention\PruneWebhookEvents;
use Dmstr\Webhook\Retention\PruneWebhookEventsHandler;
use Dmstr\Webhook\Retention\WebhookEventPruner;
use Dmstr\Webhook\Secret\WebhookEndpointSecrets;
use Dmstr\Webhook\Security\WebhookPermissions;
use Dmstr\Webhook\Tests\Kernel\FilterAttributesTestAdapter;
use Dmstr\Webhook\Tests\Kernel\TestKernel;
use Dmstr\Webhook\Tests\Kernel\TestPermissionVoter;
use Dmstr\Webhook\Tests\Kernel\TestRoles;
use Dmstr\Webhook\Validator\DeclaredRouteFilters;
use Dmstr\Webhook\Validator\EnabledSourceType;
use Dmstr\Webhook\Validator\IpAllowlist;
use Dmstr\Webhook\Validator\WebhookSecret;
use Dmstr\Webhook\WebhookBundle;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Routing\RouterInterface;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;
use Symfony\Component\Security\Core\User\InMemoryUser;
use Symfony\Component\Validator\ConstraintViolationListInterface;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/**
 * Wiring of dmstr/webhook-bundle in the test kernel, without database: the
 * configuration parameters, the permissions (registered at the tag
 * `za7_core.permission` and decided by the host's voter; the test kernel
 * maps them to ROLE_WEBHOOK_ADMIN, which only ROLE_ADMIN reaches; without a
 * voter they are denied), the admin routes and their discovery through the
 * registered bundle, no route of FrameworkBundle's
 * webhook controller, the log channel, the secret service, and the property
 * validation of an endpoint (secret format, IP allowlist, body cap, source
 * type), the route admin resource and the check of route filters against
 * the adapter declaration; exactly five permissions of the bundle.
 */
final class WebhookWiringTest extends KernelTestCase
{
    private const string SECRET = 'wiring-secret-0123456789abcdefghijklmnop';

    public function testConfigurationParameters(): void
    {
        $container = self::getContainer();

        // The test kernel also enables the Basecamp 4, GitLab, path and Standard
        // Webhooks adapters (TestKernel::ADAPTERS), so the intake tests can
        // prove every verification strategy and run the GitLab fixtures,
        // and the test-only adapter with
        // filter attributes for the route rules and the two test-only
        // adapters of the intake mode tests; the bundle default
        // (passthrough only) is WebhookBundleConfigurationTest.
        self::assertSame(TestKernel::ADAPTERS, $container->getParameter('dmstr_webhook.adapters'));
        self::assertSame(['basecamp4' => true, 'gitlab' => true, 'passthrough' => true, 'passthrough_path' => true, 'standard_webhooks' => true, 'test_actorless' => true, 'test_context' => true, 'test_filters' => true], $container->getParameter('dmstr_webhook.adapters'));
        self::assertSame(['basecamp4', 'gitlab', 'passthrough', 'passthrough_path', 'standard_webhooks', 'test_actorless', 'test_context', 'test_filters'], $container->getParameter('dmstr_webhook.enabled_adapters'));
        self::assertSame(WebhookBundle::MAX_BODY_CAP, $container->getParameter('dmstr_webhook.body_cap'));
        self::assertSame(60, $container->getParameter('dmstr_webhook.rate_limit'));
    }

    /**
     * The retention: the pruner with the configured default, a handler of
     * {@see PruneWebhookEvents}, and no routing of that message by the
     * bundle (the application routes it).
     */
    public function testTheRetentionIsWired(): void
    {
        $container = self::getContainer();

        self::assertSame(WebhookEventPruner::DEFAULT_DAYS, $container->getParameter('dmstr_webhook.retention.days'));
        $pruner = $container->get(WebhookEventPruner::class);
        self::assertInstanceOf(WebhookEventPruner::class, $pruner);
        self::assertSame(WebhookEventPruner::DEFAULT_DAYS, $pruner->defaultDays());
        // The kernel's frozen clock: 90 days before 2026-11-27 10:00 UTC.
        self::assertSame('2026-08-29T10:00:00+00:00', $pruner->cutoff()->format(\DATE_ATOM));
        self::assertTrue($container->has(PruneWebhookEventsHandler::class));
        // Only the bundle's own asynchronous messages are routed.
        self::assertSame([StartProcess::class => WebhookBundle::TRANSPORT, ClassifyEvent::class => WebhookBundle::TRANSPORT], WebhookBundle::messengerConfig([])['routing']);
        self::assertArrayNotHasKey(PruneWebhookEvents::class, WebhookBundle::messengerConfig([])['routing']);
    }

    public function testPermissionsAreRegisteredAtTheTag(): void
    {
        self::assertSame('za7_core.permission', TestKernel::PERMISSION_TAG);
        self::assertSame(['webhook:endpoint:manage', 'webhook:route:manage', 'webhook:event:read', 'webhook:event:read_payload', 'webhook:event:prune', 'webhook:mcp:read'], WebhookPermissions::ALL);

        $container = self::getContainer();
        $registered = $container->getParameter(TestKernel::PERMISSIONS_REGISTERED_PARAMETER);
        self::assertIsArray($registered);
        foreach (WebhookPermissions::ALL as $permission) {
            self::assertContains($permission, $registered);
        }
        // Exactly these six: the route resource brings no permission of
        // its own; the payload and the prune operation have one each, and
        // the four MCP tools share one.
        self::assertSame(
            ['webhook:endpoint:manage', 'webhook:event:prune', 'webhook:event:read', 'webhook:event:read_payload', 'webhook:mcp:read', 'webhook:route:manage'],
            array_values(array_filter($registered, static fn (mixed $permission): bool => \is_string($permission) && str_starts_with($permission, 'webhook:'))),
        );
        self::assertSame(TestRoles::PERMISSIONS, $container->getParameter(TestKernel::PERMISSION_MAP_PARAMETER));
        self::assertTrue($container->has(TestPermissionVoter::class));
    }

    /**
     * @return iterable<string, array{list<string>, string, bool}>
     */
    public static function decisions(): iterable
    {
        foreach (WebhookPermissions::ALL as $permission) {
            yield $permission.' no role' => [[], $permission, false];
            yield $permission.' user' => [[TestRoles::USER], $permission, false];
            yield $permission.' editor' => [[TestRoles::EDITOR], $permission, false];
            yield $permission.' developer' => [[TestRoles::DEVELOPER], $permission, false];
            yield $permission.' webhook admin' => [[TestRoles::WEBHOOK_ADMIN], $permission, true];
            // The event reader holds the list and the detail only: no
            // payload, no prune.
            yield $permission.' event reader' => [[TestRoles::EVENT_READER], $permission, WebhookPermissions::EVENT_READ === $permission];
            // The MCP reader holds the MCP tools only, the endpoint manager
            // the endpoint admin API only.
            yield $permission.' mcp reader' => [[TestRoles::MCP_READER], $permission, WebhookPermissions::MCP_READ === $permission];
            yield $permission.' endpoint manager' => [[TestRoles::ENDPOINT_MANAGER], $permission, WebhookPermissions::ENDPOINT_MANAGE === $permission];
            yield $permission.' admin' => [[TestRoles::ADMIN], $permission, true];
        }
    }

    /**
     * @param list<string> $roles
     */
    #[DataProvider('decisions')]
    public function testDecision(array $roles, string $permission, bool $expected): void
    {
        $container = self::getContainer();
        $container->get(TokenStorageInterface::class)->setToken(
            new UsernamePasswordToken(new InMemoryUser('alice', null, $roles), 'api', $roles),
        );

        self::assertSame($expected, $container->get(AuthorizationCheckerInterface::class)->isGranted($permission));
    }

    /**
     * Without a voter that knows the permission strings every voter
     * abstains, so `is_granted()` denies them for everyone.
     *
     * @param list<string> $roles
     */
    #[DataProvider('decisions')]
    public function testEverythingIsDeniedWithoutAVoter(array $roles, string $permission, bool $grantedWithVoter): void
    {
        unset($grantedWithVoter);
        self::bootKernel(['environment' => TestKernel::ENV_NO_VOTER]);
        $container = self::getContainer();
        self::assertFalse($container->has(TestPermissionVoter::class));
        $roles = [...$roles, TestRoles::ADMIN];
        $container->get(TokenStorageInterface::class)->setToken(
            new UsernamePasswordToken(new InMemoryUser('alice', null, $roles), 'api', $roles),
        );

        self::assertFalse($container->get(AuthorizationCheckerInterface::class)->isGranted($permission));
    }

    public function testAdminRoutesExistAndNoFrameworkWebhookRoute(): void
    {
        /** @var RouterInterface $router */
        $router = self::getContainer()->get('router');
        $routes = iterator_to_array($router->getRouteCollection());
        $paths = array_map(static fn ($route): string => $route->getPath(), $routes);

        self::assertContains('/api/admin/webhook_endpoints.{_format}', $paths);
        self::assertContains('/api/admin/webhook_endpoints/{id}.{_format}', $paths);
        self::assertContains('/api/admin/webhook_events.{_format}', $paths);
        self::assertContains('/api/admin/webhook_events/{id}.{_format}', $paths);
        // The custom operations: route name = operation name, no format suffix.
        self::assertSame('/api/admin/webhook_events/{id}/payload', $paths['webhook_event_payload'] ?? null);
        self::assertSame('/api/admin/webhook_events/prune', $paths['webhook_event_prune'] ?? null);
        self::assertContains('/api/admin/webhook_routes.{_format}', $paths);
        self::assertContains('/api/admin/webhook_routes/{id}.{_format}', $paths);
        foreach ($routes as $name => $route) {
            self::assertNotSame('_webhook_controller', $name);
            self::assertStringNotContainsString('WebhookController', (string) $route->getDefault('_controller'), $name);
        }

        // The event resource is read-only except for the prune operation;
        // the route resource has the same operations as the endpoint
        // resource.
        $routeMethods = [];
        foreach ($routes as $name => $route) {
            if (str_starts_with($route->getPath(), '/api/admin/webhook_events')) {
                $prune = 'webhook_event_prune' === $name;
                self::assertSame([$prune ? 'POST' : 'GET'], $route->getMethods(), $name);
            }
            if (str_starts_with($route->getPath(), '/api/admin/webhook_routes')) {
                $routeMethods = [...$routeMethods, ...$route->getMethods()];
            }
        }
        sort($routeMethods);
        self::assertSame(['DELETE', 'GET', 'GET', 'PATCH', 'POST'], $routeMethods);
    }

    /**
     * The check of route filters against the adapter declaration is wired
     * into the container's validator, in its own group, which the API and
     * the console validate with `Default` ({@see WebhookRoute::VALIDATION_GROUPS}).
     * Only that group here: `Default` holds `UniqueEntity`, which needs the
     * database.
     */
    public function testRouteFiltersAreValidatedAgainstTheAdapter(): void
    {
        $validator = $this->validator();
        $endpoint = new WebhookEndpoint()->setSlug('rules')->setMode('process')->setSourceType(FilterAttributesTestAdapter::SOURCE);
        $route = new WebhookRoute()->setEndpoint($endpoint)->setName('rule')->setProcessDefinitionKey('process')
            ->setFilters(['noteable_type' => 'MergeRequest', 'project_id' => '42', 'labels' => 'bug']);

        self::assertSame(['Default', DeclaredRouteFilters::GROUP], WebhookRoute::VALIDATION_GROUPS);

        $violations = $validator->validate($route, null, [DeclaredRouteFilters::GROUP]);
        self::assertSame(['filters[project_id]', 'filters[labels]'], self::paths($violations));
        self::assertSame([DeclaredRouteFilters::WRONG_KIND_ERROR, DeclaredRouteFilters::UNDECLARED_ERROR], self::codes($violations));
        self::assertStringContainsString('declared: confidential, noteable_type, project_id', (string) $violations[1]->getMessage());

        $route->setFilters(['noteable_type' => 'Issue', 'project_id' => 42, 'confidential' => false]);
        self::assertSame([], self::codes($validator->validate($route, null, [DeclaredRouteFilters::GROUP])));

        $endpoint->setSourceType('passthrough');
        $violations = $validator->validate($route, null, [DeclaredRouteFilters::GROUP]);
        self::assertSame(['filters[noteable_type]', 'filters[project_id]', 'filters[confidential]'], self::paths($violations));
        self::assertStringContainsString('declared: none', (string) $violations[0]->getMessage());

        $endpoint->setSourceType('not_enabled');
        $violations = $validator->validate($route, null, [DeclaredRouteFilters::GROUP]);
        self::assertSame(['filters'], self::paths($violations));
        self::assertSame([DeclaredRouteFilters::UNKNOWN_SOURCE_ERROR], self::codes($violations));
    }

    /**
     * The admin routes above come from the bundle's `src/Entity`, which API
     * Platform scans for every registered bundle. The bundle sets no
     * `api_platform.mapping.paths` (WebhookBundlePrependTest), and the test
     * kernel's project directory has no `src/Entity`, so no host default can
     * stand in for that discovery.
     */
    public function testResourcesAreDiscoveredThroughTheRegisteredBundle(): void
    {
        $container = self::getContainer();
        $entityDir = (new WebhookBundle())->getPath().'/src/Entity';
        self::assertDirectoryExists($entityDir);

        $projectDir = $container->getParameter('kernel.project_dir');
        self::assertIsString($projectDir);
        self::assertDirectoryDoesNotExist($projectDir.'/src/Entity');
        self::assertDirectoryDoesNotExist($projectDir.'/src/ApiResource');
        self::assertDirectoryDoesNotExist($projectDir.'/config/api_platform');

        $directories = $container->getParameter('api_platform.resource_class_directories');
        self::assertIsArray($directories);
        self::assertContains($entityDir, $directories);
    }

    public function testLogChannelIsRegistered(): void
    {
        self::assertTrue(self::getContainer()->has('monolog.logger.'.WebhookBundle::LOG_CHANNEL));
    }

    public function testSecretServiceIsWired(): void
    {
        $secrets = self::getContainer()->get(WebhookEndpointSecrets::class);
        $endpoint = new WebhookEndpoint()->setSecret(self::SECRET);

        $secrets->storeNewSecret($endpoint);

        self::assertSame(self::SECRET, $secrets->secret($endpoint));
    }

    /**
     * @return iterable<string, array{list<string>, list<string>}>
     */
    public static function allowlists(): iterable
    {
        yield 'empty' => [[], []];
        yield 'ipv4 and ipv6 addresses and ranges' => [['192.0.2.10', '192.0.2.0/24', '2001:db8::1', '2001:db8::/32'], []];
        yield 'invalid entries' => [['192.0.2.0/24', '192.0.2.0/33', 'gitlab.example.com', '2001:db8::/129'], ['ipAllowlist[1]', 'ipAllowlist[2]', 'ipAllowlist[3]']];
    }

    /**
     * @param list<string> $entries
     * @param list<string> $expectedPaths
     */
    #[DataProvider('allowlists')]
    public function testIpAllowlistValidation(array $entries, array $expectedPaths): void
    {
        $violations = $this->validator()->validateProperty(new WebhookEndpoint()->setIpAllowlist($entries), 'ipAllowlist');

        self::assertSame($expectedPaths, self::paths($violations));
        foreach ($violations as $violation) {
            self::assertSame(IpAllowlist::INVALID_ENTRY_ERROR, $violation->getCode());
        }
    }

    /**
     * @return iterable<string, array{int|null, bool}>
     */
    public static function bodyCaps(): iterable
    {
        yield 'null takes the default' => [null, true];
        yield 'one byte' => [1, true];
        yield 'one mebibyte' => [1048576, true];
        yield 'above one mebibyte' => [1048577, false];
        yield 'zero' => [0, false];
    }

    #[DataProvider('bodyCaps')]
    public function testBodyCapValidation(?int $bodyCap, bool $valid): void
    {
        $violations = $this->validator()->validateProperty(new WebhookEndpoint()->setBodyCap($bodyCap), 'bodyCap');

        self::assertSame($valid, 0 === $violations->count());
    }

    public function testSecretValidation(): void
    {
        $validator = $this->validator();

        $missing = $validator->validateProperty(new WebhookEndpoint(), 'secret');
        self::assertSame([WebhookSecret::REQUIRED_ERROR], self::codes($missing));

        $masked = $validator->validateProperty(new WebhookEndpoint()->setSecret(WebhookEndpoint::MASK), 'secret');
        self::assertSame([WebhookSecret::REQUIRED_ERROR], self::codes($masked));

        $short = $validator->validateProperty(new WebhookEndpoint()->setSecret('too-short'), 'secret');
        self::assertSame([WebhookSecret::FORMAT_ERROR], self::codes($short));
        foreach ($short as $violation) {
            self::assertStringNotContainsString('too-short', (string) $violation->getMessage());
            self::assertNull($violation->getInvalidValue());
        }

        self::assertSame([], self::codes($validator->validateProperty(new WebhookEndpoint()->setSecret(self::SECRET), 'secret')));
        self::assertSame([], self::codes($validator->validateProperty(new WebhookEndpoint()->setSecret('whsec_MfKQ9r8GKYqrTwjUPD8ILPZIo2LaLaSw'), 'secret')));

        // A stored secret: omitting or masking keeps it, null is rejected.
        $stored = new WebhookEndpoint()->setSecret(self::SECRET);
        self::getContainer()->get(WebhookEndpointSecrets::class)->storeNewSecret($stored);
        self::assertSame([], self::codes($validator->validateProperty($stored, 'secret')));
        self::assertSame([], self::codes($validator->validateProperty($stored->setSecret(WebhookEndpoint::MASK), 'secret')));
        self::assertSame([WebhookSecret::REMOVAL_ERROR], self::codes($validator->validateProperty($stored->setSecret(null), 'secret')));
    }

    public function testSourceTypeMustBeAnEnabledAdapter(): void
    {
        $validator = $this->validator();

        self::assertSame([], self::codes($validator->validateProperty(new WebhookEndpoint()->setSourceType('passthrough'), 'sourceType')));
        self::assertSame([EnabledSourceType::NOT_ENABLED_ERROR], self::codes($validator->validateProperty(new WebhookEndpoint()->setSourceType('not_enabled'), 'sourceType')));
    }

    private function validator(): ValidatorInterface
    {
        /** @var ValidatorInterface $validator */
        $validator = self::getContainer()->get(ValidatorInterface::class);

        return $validator;
    }

    /**
     * @return list<string>
     */
    private static function paths(ConstraintViolationListInterface $violations): array
    {
        $paths = [];
        foreach ($violations as $violation) {
            $paths[] = $violation->getPropertyPath();
        }

        return $paths;
    }

    /**
     * @return list<string|null>
     */
    private static function codes(ConstraintViolationListInterface $violations): array
    {
        $codes = [];
        foreach ($violations as $violation) {
            $codes[] = $violation->getCode();
        }

        return $codes;
    }
}

// - revised 2026-12-01 (resources discovered through the registered bundle)
// - revised 2026-12-03 (route resource, route filter validation, exactly three permissions)
// - revised 2026-12-03 (test-only adapters test_context and test_actorless)
// - revised 2026-12-03 (GitLab adapter enabled in the test kernel)
// - revised 2026-12-03 (a source that is never enabled for the disabled-adapter case, gitlab is a shipped adapter now)
// - revised 2026-12-03 (Basecamp 4 adapter enabled in the test kernel)
// - revised 2026-12-08 (five permissions, event reader, payload and prune routes)
// - revised 2026-12-08 (the bundle routes ClassifyEvent besides StartProcess, never PruneWebhookEvents)
