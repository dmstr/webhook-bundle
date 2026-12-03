<?php

// file generated with AI assistance: Claude Code - 2026-12-03 18:42:09 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\Validator;

use Symfony\Component\Validator\Constraint;

/**
 * Every filter of a route ({@see \Dmstr\Webhook\Entity\WebhookRoute}) names
 * an attribute that the adapter of the route's endpoint declares
 * ({@see \Dmstr\Webhook\Adapter\WebhookAdapterInterface::filterAttributes()}),
 * with a value of the declared kind. A route with filters on an endpoint
 * whose source type is not an enabled adapter is rejected, since its rule
 * cannot be checked.
 *
 * Class constraint in the validation group {@see self::GROUP}, which the
 * writes of the admin API and the `webhook:route:*` console twins validate
 * together with `Default`; the entity's own constraints (`Default`) check
 * names, value types and sizes of the maps without an adapter.
 */
#[\Attribute(\Attribute::TARGET_CLASS)]
final class DeclaredRouteFilters extends Constraint
{
    /** Validation group of the check against the adapter declaration. */
    public const string GROUP = 'webhook_route_filters';

    public const string UNDECLARED_ERROR = '7d0f3e1a-52c4-4b8e-9f6d-2a1c8b3e4f50';
    public const string WRONG_KIND_ERROR = '8e1a4f2b-63d5-4c9f-8a7e-3b2d9c4f5a61';
    public const string UNKNOWN_SOURCE_ERROR = '9f2b5a3c-74e6-4daf-9b8f-4c3e0d5a6b72';

    public string $undeclaredMessage = 'The adapter "{{ source }}" declares no filter attribute "{{ name }}"; declared: {{ declared }}.';
    public string $wrongKindMessage = 'The filter attribute "{{ name }}" of the adapter "{{ source }}" expects a value of the kind {{ kind }}, not {{ given }}.';
    public string $unknownSourceMessage = 'The source type "{{ source }}" of the endpoint is not an enabled adapter, so filters cannot be checked against its attributes; remove the filters or enable the adapter.';

    public function getTargets(): string
    {
        return self::CLASS_CONSTRAINT;
    }
}
