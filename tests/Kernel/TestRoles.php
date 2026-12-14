<?php

// file generated with AI assistance: Claude Code - 2026-11-30 21:46:11 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\Tests\Kernel;

use Dmstr\Webhook\Security\WebhookPermissions;

/**
 * Roles of the test kernel and the permission map of a host application.
 *
 * The bundle names no role: it registers its permissions at the container
 * tag `za7_core.permission`, and a host maps them to roles in the parameter
 * `za7_core.permissions` (permission => roles). This class is that host
 * side for the tests: {@see self::PERMISSIONS} is the map,
 * {@see self::HIERARCHY} is `security.role_hierarchy.roles`, and
 * {@see TestPermissionVoter} grants a registered permission when one of the
 * token's reachable roles is mapped to it.
 *
 * | Login role       | Reaches                                                  |
 * |------------------|----------------------------------------------------------|
 * | `ROLE_USER`      | nothing of this bundle                                   |
 * | `ROLE_EDITOR`    | `ROLE_USER`                                              |
 * | `ROLE_DEVELOPER` | `ROLE_USER`                                              |
 * | `ROLE_ADMIN`     | `ROLE_EDITOR`, `ROLE_DEVELOPER`, `ROLE_WEBHOOK_ADMIN`    |
 *
 * Every webhook permission is mapped to `ROLE_WEBHOOK_ADMIN`, so that role
 * and `ROLE_ADMIN` hold them all; `ROLE_WEBHOOK_EVENT_READER` (reached by
 * no other role) holds `webhook:event:read` only, a user who may list
 * events but neither read their payload nor prune them;
 * `ROLE_WEBHOOK_MCP_READER` holds `webhook:mcp:read` only (the MCP tools,
 * no admin API) and `ROLE_WEBHOOK_ENDPOINT_MANAGER` `webhook:endpoint:manage`
 * only, both reached by no other role. The permissions of
 * dmstr/api-configuration-bundle and dmstr/doctrine-audit-log-bundle go to
 * `ROLE_ADMIN`.
 */
final class TestRoles
{
    public const string USER = 'ROLE_USER';
    public const string EDITOR = 'ROLE_EDITOR';
    public const string DEVELOPER = 'ROLE_DEVELOPER';
    public const string ADMIN = 'ROLE_ADMIN';
    public const string WEBHOOK_ADMIN = 'ROLE_WEBHOOK_ADMIN';
    public const string EVENT_READER = 'ROLE_WEBHOOK_EVENT_READER';
    /** Holds `webhook:mcp:read` only. */
    public const string MCP_READER = 'ROLE_WEBHOOK_MCP_READER';
    /** Holds `webhook:endpoint:manage` only. */
    public const string ENDPOINT_MANAGER = 'ROLE_WEBHOOK_ENDPOINT_MANAGER';

    /** `security.role_hierarchy.roles` of the test kernel */
    public const array HIERARCHY = [
        self::EDITOR => [self::USER],
        self::DEVELOPER => [self::USER],
        self::ADMIN => [self::EDITOR, self::DEVELOPER, self::WEBHOOK_ADMIN],
    ];

    /** Permission => roles that hold it (`za7_core.permissions`) */
    public const array PERMISSIONS = [
        WebhookPermissions::ENDPOINT_MANAGE => [self::WEBHOOK_ADMIN, self::ENDPOINT_MANAGER],
        WebhookPermissions::ROUTE_MANAGE => [self::WEBHOOK_ADMIN],
        WebhookPermissions::EVENT_READ => [self::WEBHOOK_ADMIN, self::EVENT_READER],
        WebhookPermissions::EVENT_READ_PAYLOAD => [self::WEBHOOK_ADMIN],
        WebhookPermissions::EVENT_PRUNE => [self::WEBHOOK_ADMIN],
        WebhookPermissions::MCP_READ => [self::WEBHOOK_ADMIN, self::MCP_READER],
        // Platform permissions of dmstr/api-configuration-bundle and
        // dmstr/doctrine-audit-log-bundle
        'apiconfig:read' => [self::ADMIN],
        'apiconfig:write' => [self::ADMIN],
        'apiconfig:authorize' => [self::ADMIN],
        'audit:read' => [self::ADMIN],
    ];

    private function __construct()
    {
    }
}
// - revised 2026-12-08 (event reader role, permissions of the payload and prune operations)
