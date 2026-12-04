<?php

// file generated with AI assistance: Claude Code - 2026-12-04 16:36:53 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\Reply\Gitlab\Exception;

use Symfony\Component\Uid\Uuid;

/**
 * The reply connection of an endpoint cannot be used: missing, of another
 * type than `gitlab`, or without a usable `base_url` or `token`. Thrown
 * before any HTTP request is sent.
 */
final class ReplyConnectionException extends GitlabReplyException
{
    public static function missing(Uuid $endpointId): self
    {
        return new self(\sprintf('Webhook endpoint %s has no reply connection.', $endpointId->toRfc4122()));
    }

    public static function wrongType(Uuid $connectionId, string $type, string $expected): self
    {
        return new self(\sprintf('Reply connection %s has the type "%s", expected "%s".', $connectionId->toRfc4122(), $type, $expected));
    }

    public static function missingBaseUrl(Uuid $connectionId): self
    {
        return new self(\sprintf('Reply connection %s has no "base_url".', $connectionId->toRfc4122()));
    }

    public static function invalidBaseUrl(Uuid $connectionId): self
    {
        return new self(\sprintf('The "base_url" of reply connection %s must be an absolute http or https URL of the GitLab root, without path, query, fragment or credentials.', $connectionId->toRfc4122()));
    }

    public static function missingToken(Uuid $connectionId): self
    {
        return new self(\sprintf('Reply connection %s has no "token" or an empty one.', $connectionId->toRfc4122()));
    }
}
