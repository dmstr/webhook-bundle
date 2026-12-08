<?php

// file generated with AI assistance: Claude Code - 2026-12-08 10:20:26 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\DependencyInjection\Compiler;

use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * The container checks shared by the bundle's resolve passes
 * ({@see ResolveAnswerWorkerPass}, {@see ResolveClassifierPass}): whether
 * an id is a usable service, and the removal of definitions together with
 * every alias that leads to them.
 */
final class ServiceResolution
{
    private function __construct()
    {
    }

    /**
     * Whether $id is a service: a concrete definition, or an alias (chain)
     * that ends at one. Not the abstract marker Symfony keeps for a class
     * excluded from resource discovery (e.g. everything under `src/Answer/`,
     * `src/Classifier/` and `src/Reply/` that is not registered).
     */
    public static function resolves(ContainerBuilder $container, string $id): bool
    {
        $seen = [];
        while ($container->hasAlias($id) && !isset($seen[$id])) {
            $seen[$id] = true;
            $id = (string) $container->getAlias($id);
        }

        return $container->hasDefinition($id) && !$container->getDefinition($id)->isAbstract();
    }

    /**
     * Removes the definitions and every alias that leads to one of them,
     * also through other aliases.
     *
     * @param list<string> $ids
     */
    public static function remove(ContainerBuilder $container, array $ids): void
    {
        $removed = [];
        foreach ($ids as $id) {
            if ($container->hasDefinition($id)) {
                $container->removeDefinition($id);
                $removed[$id] = true;
            }
        }

        do {
            $changed = false;
            foreach ($container->getAliases() as $aliasId => $alias) {
                if (isset($removed[(string) $alias])) {
                    $container->removeAlias($aliasId);
                    $removed[$aliasId] = true;
                    $changed = true;
                }
            }
        } while ($changed);
    }

    /**
     * Removes the service $id (with its aliases, {@see self::remove()}) when
     * it is a service and one of the services it takes, $dependencies, is
     * not.
     *
     * @param list<string> $dependencies
     */
    public static function removeUnlessDependenciesResolve(ContainerBuilder $container, string $id, array $dependencies): void
    {
        if (!self::resolves($container, $id)) {
            return;
        }
        foreach ($dependencies as $dependency) {
            if (!self::resolves($container, $dependency)) {
                self::remove($container, [$id]);

                return;
            }
        }
    }
}
