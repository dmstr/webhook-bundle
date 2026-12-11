<?php

// file generated with AI assistance: Claude Code - 2026-12-10 23:54:34 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\Tests\Unit\Answer\Agent;

use Dmstr\Webhook\Answer\Agent\AnswerAgentRequest;
use Dmstr\Webhook\Answer\Agent\AnswerTargetContext;
use Dmstr\Webhook\Answer\Agent\Neuron\NeuronAnswerAgent;
use Dmstr\Webhook\Model\Reference;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The target context of the answer agent and its rendering by the Neuron
 * agent, pure and in both forms of the test run: the checks of
 * {@see AnswerTargetContext::rejection()}, a constructor that refuses what
 * they reject without naming the value, the fixed English system block of
 * {@see NeuronAnswerAgent::systemBlock()}, and a request built without the
 * new argument.
 */
final class AnswerTargetContextTest extends TestCase
{
    public function testARequestWithoutTheNewArgumentHasNoContext(): void
    {
        $request = new AnswerAgentRequest('sample-agent', 'Q', '101', ['list_issues' => 'project']);

        self::assertNull($request->targetContext);
    }

    public function testARequestKeepsItsContext(): void
    {
        $context = new AnswerTargetContext('101', Reference::ISSUE, '7');

        self::assertSame($context, new AnswerAgentRequest('sample-agent', 'Q', '101', [], $context)->targetContext);
    }

    /** @return iterable<string, array{string, string, string}> */
    public static function validContexts(): iterable
    {
        yield 'merge request' => ['101', Reference::MERGE_REQUEST, '12'];
        yield 'issue' => ['1', Reference::ISSUE, '7'];
        yield 'the longest ids' => [str_repeat('9', AnswerTargetContext::MAX_ID_DIGITS), Reference::ISSUE, '1'.str_repeat('0', AnswerTargetContext::MAX_ID_DIGITS - 1)];
    }

    #[DataProvider('validContexts')]
    public function testValidIdentifiersAreKept(string $projectId, string $targetKind, string $targetId): void
    {
        self::assertNull(AnswerTargetContext::rejection(Reference::PROJECT, $projectId, $targetKind, $targetId));
        $context = new AnswerTargetContext($projectId, $targetKind, $targetId);

        self::assertSame([$projectId, $targetKind, $targetId], [$context->projectId, $context->targetKind, $context->targetId]);
    }

    /** @return iterable<string, array{string, string, string, string}> */
    public static function invalidContexts(): iterable
    {
        yield 'target kind recording' => ['101', 'recording', '12', AnswerTargetContext::TARGET_KIND_UNSUPPORTED];
        yield 'target kind empty' => ['101', '', '12', AnswerTargetContext::TARGET_KIND_UNSUPPORTED];
        yield 'project id 0' => ['0', Reference::ISSUE, '12', AnswerTargetContext::PROJECT_ID_INVALID];
        yield 'project id empty' => ['', Reference::ISSUE, '12', AnswerTargetContext::PROJECT_ID_INVALID];
        yield 'project id with a plus sign' => ['+101', Reference::ISSUE, '12', AnswerTargetContext::PROJECT_ID_INVALID];
        yield 'project id over-long' => [str_repeat('9', AnswerTargetContext::MAX_ID_DIGITS + 1), Reference::ISSUE, '12', AnswerTargetContext::PROJECT_ID_INVALID];
        yield 'target id with a line break' => ['101', Reference::ISSUE, "12\n", AnswerTargetContext::TARGET_ID_INVALID];
        yield 'target id decimal' => ['101', Reference::ISSUE, '1.5', AnswerTargetContext::TARGET_ID_INVALID];
        yield 'target id non-ASCII digit' => ['101', Reference::ISSUE, '١٢', AnswerTargetContext::TARGET_ID_INVALID];
    }

    #[DataProvider('invalidContexts')]
    public function testInvalidIdentifiersAreRefusedWithoutTheirValue(string $projectId, string $targetKind, string $targetId, string $case): void
    {
        self::assertSame($case, AnswerTargetContext::rejection(Reference::PROJECT, $projectId, $targetKind, $targetId));

        try {
            new AnswerTargetContext($projectId, $targetKind, $targetId);
            self::fail('Expected an invalid context to be refused.');
        } catch (\InvalidArgumentException $e) {
            self::assertSame('An answer target context needs valid identifiers ('.$case.').', $e->getMessage());
        }
    }

    public function testOnlyAProjectIsAProjectKind(): void
    {
        self::assertSame(AnswerTargetContext::PROJECT_KIND_UNSUPPORTED, AnswerTargetContext::rejection('group', '101', Reference::ISSUE, '12'));
        self::assertSame(AnswerTargetContext::PROJECT_KIND_UNSUPPORTED, AnswerTargetContext::rejection(null, '101', Reference::ISSUE, '12'));
    }

    public function testTheSystemBlockOfAMergeRequest(): void
    {
        self::assertSame(
            "Target of the question, taken from the webhook event, not from the user:\n"
            ."- project_id: 101 (the numeric id of the project)\n"
            ."- kind: merge_request\n"
            .'- iid: 12 (the number of the merge request inside its project, not a global id; it identifies the merge request only together with project_id 101)',
            NeuronAnswerAgent::systemBlock(new AnswerTargetContext('101', Reference::MERGE_REQUEST, '12')),
        );
    }

    public function testTheSystemBlockOfAnIssue(): void
    {
        self::assertSame(
            "Target of the question, taken from the webhook event, not from the user:\n"
            ."- project_id: 4711 (the numeric id of the project)\n"
            ."- kind: issue\n"
            .'- iid: 7 (the number of the issue inside its project, not a global id; it identifies the issue only together with project_id 4711)',
            NeuronAnswerAgent::systemBlock(new AnswerTargetContext('4711', Reference::ISSUE, '7')),
        );
    }
}
