<?php

// file generated with AI assistance: Claude Code - 2026-12-07 14:20:00 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\Tests\Support;

use Dmstr\Webhook\Answer\Reply\AnswerReplyPortInterface;
use Dmstr\Webhook\Answer\Reply\AnswerReplyResult;
use Dmstr\Webhook\Entity\WebhookEvent;

/**
 * Test-only reply port of a host application, registered with
 * autoconfiguration: it supports no event and posts nothing.
 */
final class HostAnswerReplyPort implements AnswerReplyPortInterface
{
    public function supports(WebhookEvent $event): bool
    {
        return false;
    }

    public function post(WebhookEvent $event, string $body, ?string $quote = null): AnswerReplyResult
    {
        return AnswerReplyResult::failed();
    }
}
