<?php

// file generated with AI assistance: Claude Code - 2026-11-27 22:08:51 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\Adapter;

use Symfony\Component\Webhook\Client\RequestParserInterface;

/**
 * The adapter of one webhook source: a request parser of symfony/webhook
 * that also declares its verification strategy. Mark the class with
 * {@see AsWebhookAdapter} to register it for a source.
 *
 * Contract of {@see RequestParserInterface::parse()} as the intake calls it:
 *  - `$secret` is the endpoint's decrypted secret; compare with
 *    `hash_equals()` (for an HMAC, compute it with `hash_hmac()` first);
 *  - the secret path segment, if the request has one, is the request
 *    attribute {@see \Dmstr\Webhook\Intake\WebhookIntake::PATH_SECRET_ATTRIBUTE};
 *  - throw {@see \Symfony\Component\Webhook\Exception\RejectWebhookException}
 *    when verification fails: the intake answers 401 and stores nothing,
 *    whatever status code the exception carries;
 *  - return one {@see \Symfony\Component\RemoteEvent\RemoteEvent} (or a list)
 *    whose id is the dedupe key of the delivery and whose name is the
 *    CloudEvents `type`; a {@see WebhookRemoteEvent} adds the event time;
 *    return null to accept the delivery without storing it.
 *
 * The intake does not use createSuccessfulResponse() and
 * createRejectedResponse(): its responses are fixed so that they look the
 * same for every source.
 */
interface WebhookAdapterInterface extends RequestParserInterface
{
    public function verificationStrategy(): VerificationStrategy;
}
