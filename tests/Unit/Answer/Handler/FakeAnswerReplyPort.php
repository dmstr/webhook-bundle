<?php

// file generated with AI assistance: Claude Code - 2026-12-07 12:12:16 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\Tests\Unit\Answer\Handler;

use Dmstr\Webhook\Answer\Reply\AnswerReplyPortInterface;
use Dmstr\Webhook\Answer\Reply\AnswerReplyResult;
use Dmstr\Webhook\Entity\WebhookEvent;

/**
 * A reply port for one source type that returns {@see self::$result} and
 * records every post (body and quote); with {@see self::$throw} it breaks
 * the port's contract and throws, to prove the handler does not.
 */
final class FakeAnswerReplyPort implements AnswerReplyPortInterface
{
    /** @var list<array{body: string, quote: string|null}> */
    public array $posts = [];

    public ?string $throw = null;

    public function __construct(
        public AnswerReplyResult $result,
        private readonly string $sourceType = 'gitlab',
    ) {
    }

    public function supports(WebhookEvent $event): bool
    {
        return $this->sourceType === $event->getEndpoint()->getSourceType();
    }

    public function post(WebhookEvent $event, string $body, ?string $quote = null): AnswerReplyResult
    {
        $this->posts[] = ['body' => $body, 'quote' => $quote];
        if (null !== $this->throw) {
            throw new \RuntimeException($this->throw);
        }

        return $this->result;
    }
}
