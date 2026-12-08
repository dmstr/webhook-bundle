<?php

// file generated with AI assistance: Claude Code - 2026-12-08 12:25:13 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\Tests\Unit\Metadata;

use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Operation;
use Dmstr\ApiPlatformUtils\Metadata\CustomAction;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Guard of the custom action marker of dmstr/api-platform-utils-bundle.
 *
 * Since utils 0.8 an operation is announced as `schema:Action` in the Hydra
 * documentation only when its `extraProperties` carry
 * `CustomAction::MARKER => true`; the URI template plays no part. This test
 * reads the `#[ApiResource]` attributes of every class under `src/` and
 * checks that exactly the operations below `/resource` or `/resource/{id}`
 * (a deeper or other URI template, such as `/webhook_events/prune`) carry
 * the marker, set per operation and never on the resource, and that the
 * marked set is the known one, so a new custom operation without the marker
 * or a marker on a CRUD operation fails here.
 */
final class CustomActionMarkerTest extends TestCase
{
    /** Names of the custom operations of the bundle */
    private const array CUSTOM_ACTIONS = ['webhook_event_payload', 'webhook_event_prune'];

    /** The resource classes of the bundle, at least */
    private const array RESOURCES = [
        \Dmstr\Webhook\Entity\WebhookEndpoint::class,
        \Dmstr\Webhook\Entity\WebhookEvent::class,
        \Dmstr\Webhook\Entity\WebhookRoute::class,
    ];

    public function testEveryResourceClassIsFound(): void
    {
        $found = array_keys(self::resources());

        foreach (self::RESOURCES as $class) {
            self::assertContains($class, $found);
        }
    }

    public function testExactlyTheCustomOperationsCarryTheMarker(): void
    {
        $marked = [];
        foreach (self::resources() as $class => $resources) {
            foreach ($resources as $resource) {
                self::assertArrayNotHasKey(CustomAction::MARKER, $resource->getExtraProperties() ?? [], $class.': set the marker per operation, not on the resource');
                foreach ($resource->getOperations() ?? [] as $operation) {
                    self::assertInstanceOf(Operation::class, $operation);
                    $label = $class.' '.($operation->getName() ?? $operation->getUriTemplate() ?? $operation::class);
                    $marker = $operation->getExtraProperties()[CustomAction::MARKER] ?? null;
                    if (self::isCustomTemplate($operation->getUriTemplate())) {
                        self::assertTrue($marker, $label.': a custom operation needs the marker `true`');
                        $marked[] = (string) $operation->getName();
                    } else {
                        self::assertNull($marker, $label.': a CRUD operation carries no marker');
                    }
                }
            }
        }

        sort($marked);
        self::assertSame(self::CUSTOM_ACTIONS, $marked);
    }

    /**
     * @return iterable<string, array{?string, bool}>
     */
    public static function templates(): iterable
    {
        yield 'none (the resource default)' => [null, false];
        yield 'collection' => ['/webhook_events', false];
        yield 'item' => ['/webhook_events/{id}', false];
        yield 'collection with format' => ['/webhook_events{._format}', false];
        yield 'item with format' => ['/webhook_events/{id}{._format}', false];
        yield 'collection action' => ['/webhook_events/prune', true];
        yield 'item action' => ['/webhook_events/{id}/payload', true];
        yield 'two literal segments' => ['/webhook_events/latest', true];
        yield 'placeholder first' => ['/{id}', true];
    }

    #[DataProvider('templates')]
    public function testTheTemplateRule(?string $template, bool $custom): void
    {
        self::assertSame($custom, self::isCustomTemplate($template));
    }

    /**
     * Anything but `/resource` and `/resource/{id}` (without the format
     * suffix) is a custom operation; no template is the resource's default.
     */
    private static function isCustomTemplate(?string $template): bool
    {
        if (null === $template) {
            return false;
        }
        $segments = explode('/', trim(str_replace('{._format}', '', $template), '/'));
        $literal = static fn (string $segment): bool => '' !== $segment && !str_starts_with($segment, '{');

        return match (\count($segments)) {
            1 => !$literal($segments[0]),
            2 => !$literal($segments[0]) || $literal($segments[1]),
            default => true,
        };
    }

    /**
     * The `#[ApiResource]` attributes of every class under `src/` that
     * declares one, by class.
     *
     * @return array<class-string, list<ApiResource>>
     */
    private static function resources(): array
    {
        $src = \dirname(__DIR__, 3).'/src';
        $resources = [];
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($src, \FilesystemIterator::SKIP_DOTS));
        foreach ($files as $file) {
            if (!$file instanceof \SplFileInfo || 'php' !== $file->getExtension()) {
                continue;
            }
            if (!str_contains((string) file_get_contents($file->getPathname()), '#[ApiResource')) {
                continue;
            }
            $relative = substr($file->getPathname(), \strlen($src) + 1, -\strlen('.php'));
            $class = 'Dmstr\\Webhook\\'.str_replace('/', '\\', $relative);
            self::assertTrue(class_exists($class), $class);
            $attributes = (new \ReflectionClass($class))->getAttributes(ApiResource::class);
            if ([] === $attributes) {
                continue;
            }
            $resources[$class] = array_map(static fn (\ReflectionAttribute $attribute): ApiResource => $attribute->newInstance(), $attributes);
        }
        ksort($resources);

        return $resources;
    }
}
