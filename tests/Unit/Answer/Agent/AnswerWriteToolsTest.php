<?php

// file generated with AI assistance: Claude Code - 2026-12-14 21:14:33 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\Tests\Unit\Answer\Agent;

use Dmstr\Webhook\Answer\Agent\AnswerAgentRequest;
use Dmstr\Webhook\Answer\Agent\AnswerWriteTools;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The write-tool settings without a container: the one check shared by the
 * configuration and {@see \Dmstr\Webhook\Answer\AnswerHandler}
 * ({@see AnswerWriteTools::violation()}), the readers an agent uses, and the
 * request property {@see AnswerAgentRequest::$writeTools} (empty by default,
 * as given otherwise). Runs in both forms of dmstr/neuron-ai-bundle.
 */
final class AnswerWriteToolsTest extends TestCase
{
    private const array TOOLS = ['create_issue' => 'project_id', 'move-issue.v2' => 'project_id', 'list_issues' => 'project_id'];

    /** @return iterable<string, array{array<mixed>}> */
    public static function validSettings(): iterable
    {
        yield 'none' => [[]];
        yield 'free text' => [['create_issue' => ['free_text_arguments' => ['title', 'description'], 'allowed_arguments' => []]]];
        yield 'empty free-text declaration' => [['create_issue' => ['free_text_arguments' => [], 'allowed_arguments' => []]]];
        yield 'additional project argument' => [['move-issue.v2' => ['additional_project_arguments' => ['target_project_id'], 'free_text_arguments' => ['title'], 'allowed_arguments' => []]]];
        yield 'all keys empty' => [['create_issue' => ['additional_project_arguments' => [], 'free_text_arguments' => [], 'allowed_arguments' => []]]];
        yield 'names verbatim' => [['move-issue.v2' => ['additional_project_arguments' => ['target-project'], 'free_text_arguments' => ['Title', 'body%s'], 'allowed_arguments' => ['confidential', 'due.date']]]];
        yield 'allowed arguments' => [['create_issue' => ['free_text_arguments' => ['title'], 'allowed_arguments' => ['confidential', 'labels_mode']]]];
        yield 'allowed differs from the mapped argument by case' => [['create_issue' => ['free_text_arguments' => [], 'allowed_arguments' => ['Project_id']]]];
    }

    /**
     * @param array<mixed> $writeTools
     */
    #[DataProvider('validSettings')]
    public function testValidSettingsPass(array $writeTools): void
    {
        self::assertNull(AnswerWriteTools::violation($writeTools, self::TOOLS));
    }

    /** @return iterable<string, array{array<mixed>, string}> */
    public static function invalidSettings(): iterable
    {
        yield 'list instead of a map' => [[['free_text_arguments' => [], 'allowed_arguments' => []]], 'non-empty tool names'];
        yield 'empty tool name' => [['' => ['free_text_arguments' => [], 'allowed_arguments' => []]], 'non-empty tool names'];
        yield 'tool not in the tool map' => [['delete_issue' => ['free_text_arguments' => [], 'allowed_arguments' => []]], '"delete_issue" is not in tool_project_arguments'];
        yield 'free text not declared' => [['create_issue' => ['allowed_arguments' => []]], 'does not declare free_text_arguments'];
        yield 'nothing declared' => [['create_issue' => []], 'does not declare free_text_arguments'];
        yield 'only additional arguments' => [['create_issue' => ['additional_project_arguments' => ['target_project_id'], 'allowed_arguments' => []]], 'does not declare free_text_arguments'];
        yield 'entry null' => [['create_issue' => null], 'does not declare free_text_arguments'];
        yield 'entry a list' => [['create_issue' => ['title']], 'does not declare free_text_arguments'];
        yield 'allowed not declared' => [['create_issue' => ['free_text_arguments' => []]], 'the write tool "create_issue" does not declare allowed_arguments'];
        yield 'allowed not declared, with additional arguments' => [['move-issue.v2' => ['additional_project_arguments' => ['target_project_id'], 'free_text_arguments' => ['title']]], 'the write tool "move-issue.v2" does not declare allowed_arguments'];
        yield 'unknown key' => [['create_issue' => ['free_text_arguments' => [], 'allowed_arguments' => [], 'extra' => []]], 'has keys other than'];
        yield 'free text null' => [['create_issue' => ['free_text_arguments' => null, 'allowed_arguments' => []]], 'lists of non-empty argument names'];
        yield 'free text a string' => [['create_issue' => ['free_text_arguments' => 'title', 'allowed_arguments' => []]], 'lists of non-empty argument names'];
        yield 'free text a map' => [['create_issue' => ['free_text_arguments' => ['a' => 'title'], 'allowed_arguments' => []]], 'lists of non-empty argument names'];
        yield 'integer free-text name' => [['create_issue' => ['free_text_arguments' => [1], 'allowed_arguments' => []]], 'lists of non-empty argument names'];
        yield 'empty free-text name' => [['create_issue' => ['free_text_arguments' => [''], 'allowed_arguments' => []]], 'lists of non-empty argument names'];
        yield 'null additional name' => [['create_issue' => ['additional_project_arguments' => [null], 'free_text_arguments' => [], 'allowed_arguments' => []]], 'lists of non-empty argument names'];
        yield 'additional a string' => [['create_issue' => ['additional_project_arguments' => 'target', 'free_text_arguments' => [], 'allowed_arguments' => []]], 'lists of non-empty argument names'];
        yield 'allowed null' => [['create_issue' => ['free_text_arguments' => [], 'allowed_arguments' => null]], 'lists of non-empty argument names'];
        yield 'allowed a string' => [['create_issue' => ['free_text_arguments' => [], 'allowed_arguments' => 'confidential']], 'lists of non-empty argument names'];
        yield 'allowed a map' => [['create_issue' => ['free_text_arguments' => [], 'allowed_arguments' => ['a' => 'confidential']]], 'lists of non-empty argument names'];
        yield 'integer allowed name' => [['create_issue' => ['free_text_arguments' => [], 'allowed_arguments' => [1]]], 'lists of non-empty argument names'];
        yield 'empty allowed name' => [['create_issue' => ['free_text_arguments' => [], 'allowed_arguments' => ['']]], 'lists of non-empty argument names'];
        yield 'null allowed name' => [['create_issue' => ['free_text_arguments' => [], 'allowed_arguments' => [null]]], 'lists of non-empty argument names'];
        yield 'additional equals the mapped argument' => [['create_issue' => ['additional_project_arguments' => ['project_id'], 'free_text_arguments' => [], 'allowed_arguments' => []]], '"project_id" of the write tool "create_issue" is its project argument'];
        yield 'free text equals the mapped argument' => [['create_issue' => ['free_text_arguments' => ['project_id'], 'allowed_arguments' => []]], '"project_id" of the write tool "create_issue" is its project argument'];
        yield 'allowed equals the mapped argument' => [['create_issue' => ['free_text_arguments' => [], 'allowed_arguments' => ['confidential', 'project_id']]], '"project_id" of the write tool "create_issue" is its project argument'];
        yield 'argument both additional and free text' => [['move-issue.v2' => ['additional_project_arguments' => ['target'], 'free_text_arguments' => ['title', 'target'], 'allowed_arguments' => []]], '"target" of the write tool "move-issue.v2" is both an additional project argument and a free-text argument'];
        yield 'allowed equals an additional project argument' => [['move-issue.v2' => ['additional_project_arguments' => ['target_project_id'], 'free_text_arguments' => [], 'allowed_arguments' => ['target_project_id']]], '"target_project_id" of the write tool "move-issue.v2" is both an allowed argument and an additional project argument'];
        yield 'allowed equals a free-text argument' => [['create_issue' => ['free_text_arguments' => ['title', 'description'], 'allowed_arguments' => ['description']]], '"description" of the write tool "create_issue" is both an allowed argument and a free-text argument'];
    }

    /**
     * @param array<mixed> $writeTools
     */
    #[DataProvider('invalidSettings')]
    public function testInvalidSettingsAreNamed(array $writeTools, string $reason): void
    {
        $violation = AnswerWriteTools::violation($writeTools, self::TOOLS);

        self::assertNotNull($violation);
        self::assertStringContainsString($reason, $violation);
    }

    public function testTheAdditionalProjectArgumentsOfTheToolsThatHaveSome(): void
    {
        self::assertSame([], AnswerWriteTools::additionalProjectArguments([]));
        self::assertSame(
            ['move-issue.v2' => ['target_project_id']],
            AnswerWriteTools::additionalProjectArguments([
                'create_issue' => ['additional_project_arguments' => [], 'free_text_arguments' => ['title'], 'allowed_arguments' => []],
                'move-issue.v2' => ['additional_project_arguments' => ['target_project_id'], 'free_text_arguments' => [], 'allowed_arguments' => []],
                'list_issues' => ['free_text_arguments' => [], 'allowed_arguments' => []],
                'broken' => null,
            ]),
        );
        // Passed on as given: the guard of the agent refuses to build on it.
        self::assertSame(['create_issue' => 'target'], AnswerWriteTools::additionalProjectArguments(['create_issue' => ['additional_project_arguments' => 'target']]));
    }

    public function testTheFreeTextArgumentsOfAnEntryOrNullWithoutADeclaration(): void
    {
        self::assertSame(['title', 'description'], AnswerWriteTools::freeTextArguments(['free_text_arguments' => ['title', 'description']]));
        self::assertSame([], AnswerWriteTools::freeTextArguments(['free_text_arguments' => []]), 'an empty list is a declaration');
        self::assertNull(AnswerWriteTools::freeTextArguments([]));
        self::assertNull(AnswerWriteTools::freeTextArguments(['additional_project_arguments' => ['target']]));
        self::assertNull(AnswerWriteTools::freeTextArguments(null));
        self::assertNull(AnswerWriteTools::freeTextArguments('title'));
        self::assertNull(AnswerWriteTools::freeTextArguments(['free_text_arguments' => null]));
        self::assertNull(AnswerWriteTools::freeTextArguments(['free_text_arguments' => 'title']));
        self::assertNull(AnswerWriteTools::freeTextArguments(['free_text_arguments' => ['title', 2]]));
        self::assertNull(AnswerWriteTools::freeTextArguments(['free_text_arguments' => ['a' => 'title']]));
    }

    public function testTheAllowedArgumentsOfAnEntryOrNullWithoutADeclaration(): void
    {
        self::assertSame(['confidential', 'due.date'], AnswerWriteTools::allowedArguments(['free_text_arguments' => [], 'allowed_arguments' => ['confidential', 'due.date']]));
        self::assertSame([], AnswerWriteTools::allowedArguments(['free_text_arguments' => ['title'], 'allowed_arguments' => []]), 'an empty list is a declaration');
        self::assertSame([], AnswerWriteTools::allowedArguments(['allowed_arguments' => []]), 'read on its own, without the other keys');
        self::assertNull(AnswerWriteTools::allowedArguments([]), 'missing differs from empty');
        self::assertNull(AnswerWriteTools::allowedArguments(['free_text_arguments' => ['title']]));
        self::assertNull(AnswerWriteTools::allowedArguments(null));
        self::assertNull(AnswerWriteTools::allowedArguments('confidential'));
        self::assertNull(AnswerWriteTools::allowedArguments(['allowed_arguments' => null]));
        self::assertNull(AnswerWriteTools::allowedArguments(['allowed_arguments' => 'confidential']));
        self::assertNull(AnswerWriteTools::allowedArguments(['allowed_arguments' => ['confidential', 2]]));
        self::assertNull(AnswerWriteTools::allowedArguments(['allowed_arguments' => ['']]));
        self::assertNull(AnswerWriteTools::allowedArguments(['allowed_arguments' => ['a' => 'confidential']]));
    }

    public function testTheRequestHasNoWriteToolsByDefaultAndKeepsGivenOnes(): void
    {
        $read = new AnswerAgentRequest('sample-agent', 'Q', '101', self::TOOLS);
        self::assertSame([], $read->writeTools);
        self::assertNull($read->targetContext);

        $writeTools = ['create_issue' => ['additional_project_arguments' => [], 'free_text_arguments' => ['title'], 'allowed_arguments' => []]];
        $write = new AnswerAgentRequest('sample-agent', 'Q', '101', self::TOOLS, null, $writeTools);
        self::assertSame($writeTools, $write->writeTools);
        self::assertSame(self::TOOLS, $write->toolProjectArguments);
    }
}
