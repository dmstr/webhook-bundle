<?php

// file generated with AI assistance: Claude Code - 2026-12-14 21:14:33 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\Tests\Unit\Answer\Handler;

use Dmstr\Webhook\Answer\Agent\AnswerAgentResult;
use Dmstr\Webhook\Answer\AnswerHandler;
use Dmstr\Webhook\Answer\AnswerSanitizer;
use Dmstr\Webhook\Answer\Reply\AnswerReplyResult;
use Dmstr\Webhook\Process\AnswerProcess;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The write-tool setting of {@see AnswerHandler} (since 0.11.0), without a
 * database: it reaches the agent request unchanged, it is empty when not
 * given (the positional construction of 0.10.0 still works), and a direct
 * construction that bypasses the configuration is checked by the same rules
 * as the configuration.
 */
final class AnswerWriteToolsHandlerTest extends TestCase
{
    use AnswerHandlerFixtures;

    private const array WRITE_TOOLS = [
        'search_issues' => ['additional_project_arguments' => ['target_project_id'], 'free_text_arguments' => ['title', 'description'], 'allowed_arguments' => ['confidential']],
        'read_file' => ['additional_project_arguments' => [], 'free_text_arguments' => [], 'allowed_arguments' => []],
    ];

    private FakeAnswerAgent $agent;
    private FakeAnswerReplyPort $port;

    protected function setUp(): void
    {
        $this->setUpFixtures();
        $this->agent = new FakeAnswerAgent(AnswerAgentResult::answered(self::ANSWER));
        $this->port = new FakeAnswerReplyPort(AnswerReplyResult::posted('note:9001'));
    }

    public function testTheWriteToolsReachTheRequest(): void
    {
        $handler = new AnswerHandler($this->steps([$this->port]), $this->agent, $this->adapters(), new AnswerSanitizer(), toolProjectArguments: self::TOOLS, writeTools: self::WRITE_TOOLS);

        $outcome = $handler->handle($this->job($this->event(), AnswerProcess::ANSWER_TOPIC));

        $this->assertComplete($outcome);
        self::assertCount(1, $this->agent->requests);
        self::assertSame(self::WRITE_TOOLS, $this->agent->requests[0]->writeTools);
        self::assertSame(self::TOOLS, $this->agent->requests[0]->toolProjectArguments);
        self::assertSame(self::QUESTION, $this->agent->requests[0]->question, 'the question stays the question');
    }

    public function testThePositionalConstructionOf0100HasNoWriteTools(): void
    {
        $handler = new AnswerHandler($this->steps([$this->port]), $this->agent, $this->adapters(), new AnswerSanitizer());

        $handler->handle($this->job($this->event(), AnswerProcess::ANSWER_TOPIC));

        self::assertSame([], $this->agent->requests[0]->writeTools);
        self::assertSame([], $this->agent->requests[0]->toolProjectArguments);
    }

    /** @return iterable<string, array{array<mixed>}> */
    public static function invalidWriteTools(): iterable
    {
        yield 'tool not in the tool map' => [['create_issue' => ['free_text_arguments' => [], 'allowed_arguments' => []]]];
        yield 'free text not declared' => [['search_issues' => ['additional_project_arguments' => [], 'allowed_arguments' => []]]];
        yield 'allowed not declared' => [['search_issues' => ['additional_project_arguments' => [], 'free_text_arguments' => ['title']]]];
        yield 'entry not a map' => [['search_issues' => 'title']];
        yield 'integer argument name' => [['search_issues' => ['free_text_arguments' => [1], 'allowed_arguments' => []]]];
        yield 'empty argument name' => [['search_issues' => ['free_text_arguments' => [''], 'allowed_arguments' => []]]];
        yield 'allowed not a list' => [['search_issues' => ['free_text_arguments' => [], 'allowed_arguments' => 'confidential']]];
        yield 'empty allowed name' => [['search_issues' => ['free_text_arguments' => [], 'allowed_arguments' => ['']]]];
        yield 'empty tool name' => [['' => ['free_text_arguments' => [], 'allowed_arguments' => []]]];
        yield 'unknown key' => [['search_issues' => ['free_text_arguments' => [], 'allowed_arguments' => [], 'extra' => []]]];
        yield 'additional is the mapped argument' => [['search_issues' => ['additional_project_arguments' => ['project_id'], 'free_text_arguments' => [], 'allowed_arguments' => []]]];
        yield 'argument additional and free text' => [['search_issues' => ['additional_project_arguments' => ['target'], 'free_text_arguments' => ['target'], 'allowed_arguments' => []]]];
        yield 'allowed is the mapped argument' => [['search_issues' => ['free_text_arguments' => [], 'allowed_arguments' => ['project_id']]]];
        yield 'allowed and additional' => [['search_issues' => ['additional_project_arguments' => ['target'], 'free_text_arguments' => [], 'allowed_arguments' => ['target']]]];
        yield 'allowed and free text' => [['search_issues' => ['free_text_arguments' => ['title'], 'allowed_arguments' => ['title']]]];
    }

    public function testAnEmptyAllowedDeclarationIsValidAndReachesTheRequest(): void
    {
        $writeTools = ['read_file' => ['free_text_arguments' => [], 'allowed_arguments' => []]];
        $handler = new AnswerHandler($this->steps([$this->port]), $this->agent, $this->adapters(), new AnswerSanitizer(), toolProjectArguments: self::TOOLS, writeTools: $writeTools);

        $handler->handle($this->job($this->event(), AnswerProcess::ANSWER_TOPIC));

        self::assertSame($writeTools, $this->agent->requests[0]->writeTools);
    }

    /**
     * @param array<mixed> $writeTools
     */
    #[DataProvider('invalidWriteTools')]
    public function testADirectConstructionWithAnInvalidEntryIsRejected(array $writeTools): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('The answer worker setting "writeTools" is invalid');

        new AnswerHandler($this->steps([$this->port]), $this->agent, $this->adapters(), new AnswerSanitizer(), toolProjectArguments: self::TOOLS, writeTools: $writeTools);
    }
}
