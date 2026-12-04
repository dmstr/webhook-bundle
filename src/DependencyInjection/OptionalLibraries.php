<?php

// file generated with AI assistance: Claude Code - 2026-12-04 16:45:30 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\DependencyInjection;

/**
 * Whether a suggested library is installed, decided by a marker class of the
 * library (e.g. `Gitlab\Client` for m4tthumphrey/php-gitlab-api). The one
 * place where the bundle asks for an optional library; {@see \Dmstr\Webhook\WebhookBundle}
 * loads a component on such a library only when this says it is installed.
 *
 * Marker classes passed as `$ignored` count as absent even when they can be
 * autoloaded, so a host (or a test kernel) can keep a component off although
 * its library is installed: `new WebhookBundle(new OptionalLibraries([\Gitlab\Client::class]))`.
 */
final readonly class OptionalLibraries
{
    /**
     * @param list<class-string> $ignored marker classes to treat as not installed
     */
    public function __construct(
        private array $ignored = [],
    ) {
    }

    /**
     * @param class-string $markerClass a class of the library
     */
    public function installed(string $markerClass): bool
    {
        return !\in_array($markerClass, $this->ignored, true) && class_exists($markerClass);
    }
}
