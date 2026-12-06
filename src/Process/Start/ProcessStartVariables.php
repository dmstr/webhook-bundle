<?php

// file generated with AI assistance: Claude Code - 2026-12-05 23:45:29 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\Process\Start;

/**
 * The process variables of a started instance, and nothing else:
 *
 *  - {@see self::EVENT_ID}: the id (RFC 4122) of the event; a worker reads
 *    the note text from the stored event, never from a variable;
 *  - {@see self::ENDPOINT_ID}: the id (RFC 4122) of the endpoint; two
 *    endpoints that receive the same note share the business key (the
 *    event's dedupe key), so this variable tells their instances apart;
 *  - the references of the event as stored with it (kind and id per role,
 *    {@see self::REFERENCES}: project, target, note, discussion), only those
 *    the event has;
 *  - {@see self::AGENT}: the agent of the matched route, when it has one;
 *  - the static variables of the matched route, except those named like a
 *    variable of this list (the bundle's own values win, also where the
 *    event has no value for them).
 *
 * Identifiers and admin-configured values only: no payload, no note text, no
 * title or description. Scalar values only, as the engine port requires.
 * Public names of the bundle: workers of the answer process read them.
 */
final class ProcessStartVariables
{
    public const string EVENT_ID = 'webhookEventId';
    public const string ENDPOINT_ID = 'webhookEndpointId';
    public const string AGENT = 'webhookAgent';

    /**
     * The variable names of the event's references: role => [kind variable,
     * id variable]; the role names the `<role>_kind` and `<role>_id` columns
     * of `webhook_event`.
     */
    public const array REFERENCES = [
        'project' => ['webhookProjectKind', 'webhookProjectId'],
        'target' => ['webhookTargetKind', 'webhookTargetId'],
        'note' => ['webhookNoteKind', 'webhookNoteId'],
        'discussion' => ['webhookDiscussionKind', 'webhookDiscussionId'],
    ];

    private function __construct()
    {
    }

    /**
     * Every name the bundle sets itself; a route variable of one of these
     * names is dropped.
     *
     * @return list<string>
     */
    public static function reservedNames(): array
    {
        return [self::EVENT_ID, self::ENDPOINT_ID, self::AGENT, ...array_merge(...array_values(self::REFERENCES))];
    }

    /**
     * @param array<string, mixed> $references     the reference columns of the event row (`<role>_kind`, `<role>_id`), as fetched
     * @param array<mixed>         $routeVariables the static variables of the route
     *
     * @return array<string, string|int|float|bool>
     */
    public static function of(string $eventId, string $endpointId, array $references, ?string $agent, array $routeVariables): array
    {
        $variables = [];
        foreach ($routeVariables as $name => $value) {
            if (\is_string($name) && '' !== $name && \is_scalar($value)) {
                $variables[$name] = $value;
            }
        }
        $variables = array_diff_key($variables, array_flip(self::reservedNames()));

        $variables[self::EVENT_ID] = $eventId;
        $variables[self::ENDPOINT_ID] = $endpointId;
        foreach (self::REFERENCES as $role => [$kindName, $idName]) {
            $kind = $references[$role.'_kind'] ?? null;
            $id = $references[$role.'_id'] ?? null;
            // A role is set only as a pair, as the intake stores it.
            if (\is_string($kind) && '' !== $kind && \is_string($id) && '' !== $id) {
                $variables[$kindName] = $kind;
                $variables[$idName] = $id;
            }
        }
        if (null !== $agent && '' !== $agent) {
            $variables[self::AGENT] = $agent;
        }

        return $variables;
    }
}
