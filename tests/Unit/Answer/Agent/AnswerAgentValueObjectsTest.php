<?php

// file generated with AI assistance: Claude Code - 2026-12-07 11:56:08 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\Tests\Unit\Answer\Agent;

use Dmstr\Webhook\Answer\Agent\AnswerAgentOutcome;
use Dmstr\Webhook\Answer\Agent\AnswerAgentRequest;
use Dmstr\Webhook\Answer\Agent\AnswerAgentResult;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The value objects of the agent port: the stable outcome values, the
 * request as given, and the result factories, including that an empty or
 * whitespace-only answer is a failure.
 */
final class AnswerAgentValueObjectsTest extends TestCase
{
    public function testOutcomeValuesAreStable(): void
    {
        self::assertSame(
            ['answered', 'injection_blocked', 'agent_unavailable', 'agent_failed'],
            array_map(static fn (AnswerAgentOutcome $o): string => $o->value, AnswerAgentOutcome::cases()),
        );
    }

    public function testRequestKeepsItsValues(): void
    {
        $request = new AnswerAgentRequest('/api/agents/0193a1b2-0000-7000-8000-000000000001', 'What does this change?', '101', ['list_issues' => 'project']);

        self::assertSame('/api/agents/0193a1b2-0000-7000-8000-000000000001', $request->agent);
        self::assertSame('What does this change?', $request->question);
        self::assertSame('101', $request->projectId);
        self::assertSame(['list_issues' => 'project'], $request->toolProjectArguments);

        $none = new AnswerAgentRequest('sample-agent', 'Q', null, []);
        self::assertNull($none->projectId);
        self::assertSame([], $none->toolProjectArguments);
    }

    public function testAnsweredKeepsTheTextUnchanged(): void
    {
        $result = AnswerAgentResult::answered("  Sample answer.\n");

        self::assertSame(AnswerAgentOutcome::Answered, $result->outcome);
        self::assertSame("  Sample answer.\n", $result->text);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function emptyTexts(): iterable
    {
        yield 'empty' => [''];
        yield 'spaces' => ['   '];
        yield 'newlines and tabs' => ["\n\t\r\n"];
    }

    #[DataProvider('emptyTexts')]
    public function testAnEmptyAnswerIsAFailure(string $text): void
    {
        $result = AnswerAgentResult::answered($text);

        self::assertSame(AnswerAgentOutcome::Failed, $result->outcome);
        self::assertNull($result->text);
        self::assertEquals(AnswerAgentResult::failed(), $result);
    }

    /**
     * @return iterable<string, array{AnswerAgentResult, AnswerAgentOutcome}>
     */
    public static function textlessResults(): iterable
    {
        yield 'injection blocked' => [AnswerAgentResult::injectionBlocked(), AnswerAgentOutcome::InjectionBlocked];
        yield 'unavailable' => [AnswerAgentResult::unavailable(), AnswerAgentOutcome::Unavailable];
        yield 'failed' => [AnswerAgentResult::failed(), AnswerAgentOutcome::Failed];
    }

    #[DataProvider('textlessResults')]
    public function testOtherResultsCarryNoText(AnswerAgentResult $result, AnswerAgentOutcome $outcome): void
    {
        self::assertSame($outcome, $result->outcome);
        self::assertNull($result->text);
    }

    public function testTheResultHasNoPublicConstructor(): void
    {
        self::assertFalse(new \ReflectionMethod(AnswerAgentResult::class, '__construct')->isPublic());
    }
}
