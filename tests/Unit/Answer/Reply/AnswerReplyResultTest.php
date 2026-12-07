<?php

// file generated with AI assistance: Claude Code - 2026-12-07 11:56:08 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\Tests\Unit\Answer\Reply;

use Dmstr\Webhook\Answer\Reply\AnswerReplyOutcome;
use Dmstr\Webhook\Answer\Reply\AnswerReplyResult;
use Dmstr\Webhook\Entity\WebhookEvent;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The value objects of the reply port: the stable outcome values and the
 * result factories, with the bounds of a reference.
 */
final class AnswerReplyResultTest extends TestCase
{
    public function testOutcomeValuesAreStable(): void
    {
        self::assertSame(
            ['posted', 'reply_connection_unusable', 'reply_target_unsupported', 'reply_failed'],
            array_map(static fn (AnswerReplyOutcome $o): string => $o->value, AnswerReplyOutcome::cases()),
        );
    }

    public function testPostedCarriesTheReference(): void
    {
        $result = AnswerReplyResult::posted('1234');

        self::assertSame(AnswerReplyOutcome::Posted, $result->outcome);
        self::assertSame('1234', $result->reference);

        $longest = str_repeat('7', WebhookEvent::MAX_REFERENCE_LENGTH);
        self::assertSame($longest, AnswerReplyResult::posted($longest)->reference);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function invalidReferences(): iterable
    {
        yield 'empty' => [''];
        yield 'whitespace' => ['  '];
        yield 'too long' => [str_repeat('7', WebhookEvent::MAX_REFERENCE_LENGTH + 1)];
    }

    #[DataProvider('invalidReferences')]
    public function testAnInvalidReferenceIsRejected(string $reference): void
    {
        $this->expectException(\InvalidArgumentException::class);

        AnswerReplyResult::posted($reference);
    }

    /**
     * @return iterable<string, array{AnswerReplyResult, AnswerReplyOutcome}>
     */
    public static function failures(): iterable
    {
        yield 'connection unusable' => [AnswerReplyResult::connectionUnusable(), AnswerReplyOutcome::ConnectionUnusable];
        yield 'target unsupported' => [AnswerReplyResult::targetUnsupported(), AnswerReplyOutcome::TargetUnsupported];
        yield 'failed' => [AnswerReplyResult::failed(), AnswerReplyOutcome::Failed];
    }

    #[DataProvider('failures')]
    public function testFailuresCarryNoReference(AnswerReplyResult $result, AnswerReplyOutcome $outcome): void
    {
        self::assertSame($outcome, $result->outcome);
        self::assertNull($result->reference);
    }
}
