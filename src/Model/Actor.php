<?php

// file generated with AI assistance: Claude Code - 2026-12-03 18:19:34 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\Model;

/**
 * Who caused an event in the source.
 *
 * `id` is the source's stable, immutable account id as a string (e.g. the
 * GitLab user id `"4711"`), never a renamable username: the endpoint's own
 * identity (`WebhookEndpoint::actorId`), its allowlist (`allowedActorIds`)
 * and the per-actor rate limit compare against it with `===`.
 * `displayName` is for humans only (logs, admin views) and never takes part
 * in a decision.
 */
final readonly class Actor
{
    public function __construct(
        public string $id,
        public ?string $displayName = null,
    ) {
        if ('' === trim($id)) {
            throw new \InvalidArgumentException('An actor id must not be empty.');
        }
    }
}
