<!-- file generated with AI assistance: Claude Code - 2026-12-14 22:42:08 UTC -->

# Permissions

[Documentation index](README.md) · [Package README](../README.md)

The admin API and the MCP tools check permission attributes with `is_granted()`, not roles; the intake `POST /webhook/{slug}/{secret?}` needs none, because it authenticates the sender with the endpoint's secret. Which roles hold a permission is decided by the application, so the bundle ships no default.

| Permission | Constant on `Dmstr\Webhook\Security\WebhookPermissions` | Operations |
| --- | --- | --- |
| `webhook:endpoint:manage` | `ENDPOINT_MANAGE` | `/api/admin/webhook_endpoints`: list, read, create, update, delete |
| `webhook:route:manage` | `ROUTE_MANAGE` | `/api/admin/webhook_routes`: list, read, create, update, delete |
| `webhook:event:read` | `EVENT_READ` | `/api/admin/webhook_events`: list and read, never the payload |
| `webhook:event:read_payload` | `EVENT_READ_PAYLOAD` | `GET /api/admin/webhook_events/{id}/payload`: the raw payload of one event, see [Payload of one event](resources.md#payload-of-one-event) |
| `webhook:event:prune` | `EVENT_PRUNE` | `POST /api/admin/webhook_events/prune`: deletes the events beyond the retention, see [retention.md](retention.md) |
| `webhook:mcp:read` | `MCP_READ` | the four read-only [MCP tools](mcp-tools.md) `webhook_endpoint_list`, `webhook_endpoint_get`, `webhook_event_list` and `webhook_event_get`; no admin API, never the secret or the payload |

`WebhookPermissions::ALL` lists all six. `webhook:event:read` does not include the other two event permissions. `webhook:mcp:read` is a permission of its own: neither `webhook:event:read` nor `webhook:endpoint:manage` grants the MCP tools, and `webhook:mcp:read` grants no admin API operation.

Grant them to administrators only: an endpoint holds a secret and decides which deliveries reach later processing, a route decides which process an event starts, the payload is everything the source sent (note bodies, names, e-mail addresses), and a prune deletes events irrevocably. Grant `webhook:event:read_payload` and `webhook:event:prune` more narrowly where a role is shared.

The bundle requires Symfony SecurityBundle (installed with `dmstr/flowable-bundle`): without it API Platform ignores the `security` expressions and the admin API would be open to anyone.

## The voter contract

The bundle declares its permission strings via the container tag `za7_core.permission` (attribute `permission`) on the carrier service `WebhookPermissions`. A platform bundle can collect this tag and map the permissions to roles in its configuration. The tag is a plain string, so the bundle depends on no such package: without a collector the tag has no effect. For example, a voter configured under `za7_core.permissions` takes:

```yaml
za7_core:
    permissions:
        webhook:endpoint:manage: [ROLE_ADMIN]
        webhook:route:manage: [ROLE_ADMIN]
        webhook:event:read: [ROLE_ADMIN]
        webhook:event:read_payload: [ROLE_ADMIN]
        webhook:event:prune: [ROLE_ADMIN]
        webhook:mcp:read: [ROLE_ADMIN]
```

A voter driven by a permission map that must name every announced permission (its container does not build otherwise) needs all six; map a permission added by a new release in the same change that raises the bundle (see [upgrading.md](upgrading.md)).

Without any voter that supports the attributes, all access is denied: 403 for authenticated requests, administrators included, and 401 or a login redirect for anonymous ones. This is deliberate: a missing voter fails closed. An MCP tool call without `webhook:mcp:read` is answered with the JSON-RPC error `Access Denied.`, and `tools/list` does not show the tool.

## A minimal voter

Without such a platform bundle, the smallest voter grants all six permissions to one role:

```php
<?php

declare(strict_types=1);

namespace App\Security;

use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authorization\Voter\Vote;
use Symfony\Component\Security\Core\Authorization\Voter\Voter;

/** @extends Voter<string, mixed> */
final class WebhookPermissionVoter extends Voter
{
    protected function supports(string $attribute, mixed $subject): bool
    {
        return str_starts_with($attribute, 'webhook:');
    }

    protected function voteOnAttribute(string $attribute, mixed $subject, TokenInterface $token, ?Vote $vote = null): bool
    {
        return \in_array('ROLE_ADMIN', $token->getRoleNames(), true);
    }
}
```

With autoconfiguration the voter is registered automatically. `getRoleNames()` does not resolve the role hierarchy; inject `RoleHierarchyInterface` if a parent role should grant the permissions too. The connections an endpoint references (`flowableConnection`, `replyConnection`) belong to [dmstr/api-configuration-bundle](https://github.com/dmstr/api-configuration-bundle) and have permissions of their own (`apiconfig:*`).

See also: [resources.md](resources.md), [mcp-tools.md](mcp-tools.md), [installation.md](installation.md), [upgrading.md](upgrading.md)
