<?php

// file generated with AI assistance: Claude Code - 2026-11-27 21:41:27 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\Security;

/**
 * The permissions this bundle checks. All are registered at the container
 * tag "za7_core.permission" (config/services.yaml) and decided by the
 * permission voter of the host application; which roles hold them is the
 * application's map (`za7_core.permissions`). The intake `POST
 * /webhook/{slug}` needs none: it authenticates the sender with the
 * endpoint's secret.
 */
final class WebhookPermissions
{
    /** The admin API `/api/admin/webhook_endpoints` (create, read, update, delete). */
    public const string ENDPOINT_MANAGE = 'webhook:endpoint:manage';

    /** The admin API of the routes (later stage). */
    public const string ROUTE_MANAGE = 'webhook:route:manage';

    /** The read-only admin API `/api/admin/webhook_events`. */
    public const string EVENT_READ = 'webhook:event:read';

    /** @var list<string> */
    public const array ALL = [
        self::ENDPOINT_MANAGE,
        self::ROUTE_MANAGE,
        self::EVENT_READ,
    ];
}
