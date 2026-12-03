<?php

// file generated with AI assistance: Claude Code - 2026-11-27 22:08:51 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\Adapter;

use Dmstr\Webhook\Model\FilterAttributes;
use Symfony\Component\Webhook\Client\RequestParserInterface;

/**
 * The adapter of one webhook source: a request parser of symfony/webhook
 * that also declares its verification strategy and its filter attributes.
 * Mark the class with {@see AsWebhookAdapter} to register it for a source;
 * extend {@see AbstractWebhookParser} for the defaults.
 *
 * Contract of {@see RequestParserInterface::parse()} as the intake calls it:
 *  - `$secret` is the endpoint's decrypted secret; compare with
 *    `hash_equals()` (for an HMAC, compute it with `hash_hmac()` first);
 *  - the secret path segment, if the request has one, is the request
 *    attribute {@see \Dmstr\Webhook\Intake\WebhookIntake::PATH_SECRET_ATTRIBUTE};
 *  - the endpoint's own handle in the source (`WebhookEndpoint::actorHandle`,
 *    e.g. the bot's username), if it has one, is the request attribute
 *    {@see \Dmstr\Webhook\Intake\WebhookIntake::ENDPOINT_HANDLE_ATTRIBUTE}
 *    (null without); an adapter needs it only for the fact "mentions the
 *    endpoint", which is unknown when the endpoint has no handle;
 *  - throw {@see \Symfony\Component\Webhook\Exception\RejectWebhookException}
 *    when verification fails: the intake answers 401 and stores nothing,
 *    whatever status code the exception carries;
 *  - return one {@see \Symfony\Component\RemoteEvent\RemoteEvent} (or a list)
 *    whose id is the complete dedupe key of the delivery and whose name is
 *    the CloudEvents `type`; return null to accept the delivery without
 *    storing it (e.g. an event kind the adapter does not handle).
 *
 * A {@see WebhookRemoteEvent} adds the event time and the source-neutral
 * {@see \Dmstr\Webhook\Model\EventContext}: the actor (stable id, never a
 * username, plus display name), the project, target, note and discussion
 * references, the tri-state facts system generated, edit, confidential or
 * internal and mentions the endpoint ({@see \Dmstr\Webhook\Model\Fact}; an
 * unknown fact never triggers its filter), and the attribute values for the
 * route rule matcher. A plain `RemoteEvent`, or a `WebhookRemoteEvent`
 * without a context, means: no actor, no references, all facts unknown, no
 * attributes. The context carries no text of the source; the payload
 * is stored and handed to delivery handlers unchanged.
 *
 * The adapter does not decide whether an event is the endpoint's own: the
 * intake compares the context's actor id with `WebhookEndpoint::actorId`.
 *
 * The intake does not use createSuccessfulResponse() and
 * createRejectedResponse(): its responses are fixed so that they look the
 * same for every source.
 */
interface WebhookAdapterInterface extends RequestParserInterface
{
    public function verificationStrategy(): VerificationStrategy;

    /**
     * The attributes a route rule may filter on, by name and kind; their
     * values come with each event's context. Per adapter, not per event:
     * the same on every call. {@see FilterAttributes::none()} for an
     * adapter without any.
     */
    public function filterAttributes(): FilterAttributes;
}

// - revised 2026-12-03 (event context, filter attributes, endpoint handle attribute)
// - revised 2026-12-03 (internal rule marker removed from the docblock)
