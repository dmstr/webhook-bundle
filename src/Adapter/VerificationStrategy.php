<?php

// file generated with AI assistance: Claude Code - 2026-11-27 22:08:51 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\Adapter;

/**
 * How an adapter authenticates a delivery with the endpoint's secret. The
 * intake enforces the shape of the request that goes with each strategy
 * before the adapter parses it: only {@see self::PathSecret} accepts the
 * secret path segment (`/webhook/{slug}/{secret}`), every other strategy
 * fails verification when a segment is present.
 */
enum VerificationStrategy: string
{
    /** A header carries the secret as a token (e.g. `X-Webhook-Token`, `X-Gitlab-Token`). */
    case HeaderToken = 'header_token';

    /** The secret is the last path segment, for senders that cannot set headers. */
    case PathSecret = 'path_secret';

    /** HMAC-SHA256 signature per https://www.standardwebhooks.com/ with a replay window. */
    case StandardWebhooks = 'standard_webhooks';
}
