<?php

// file generated with AI assistance: Claude Code - 2026-12-10 23:54:34 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\Tests\Unit\Answer\Handler;

use Dmstr\Webhook\Answer\Agent\AnswerAgentResult;
use Dmstr\Webhook\Answer\Agent\AnswerTargetContext;
use Dmstr\Webhook\Answer\Agent\Neuron\NeuronAnswerAgent;
use Dmstr\Webhook\Answer\AnswerHandler;
use Dmstr\Webhook\Answer\AnswerSanitizer;
use Dmstr\Webhook\Answer\Reply\AnswerReplyResult;
use Dmstr\Webhook\Entity\WebhookEvent;
use Dmstr\Webhook\Model\Reference;
use Dmstr\Webhook\Process\AnswerProcess;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The target context the answer handler gives the agent
 * ({@see \Dmstr\Webhook\Answer\Agent\AnswerAgentRequest::$targetContext}),
 * without a database: a merge request and an issue each yield exactly the
 * three identifiers of the event's reference columns, whose project id is
 * the value the tool guard allows; title, description, note text, author
 * and project path of the delivery appear neither in the context, its
 * rendered system block nor a log record. Every reference set that does not
 * identify a merge request or an issue of a project gives no context, one
 * log record with the failed check and the event id only, and an answer as
 * before.
 */
final class AnswerTargetContextHandlerTest extends TestCase
{
    use AnswerHandlerFixtures;

    private const string TITLE = 'TITLE-MARKER-a17c fix the login';
    private const string DESCRIPTION = 'DESCRIPTION-MARKER-3e0b long text';
    private const string NOTE = 'NOTE-MARKER-c44d @bot what changed here?';
    private const string AUTHOR = 'AUTHOR-MARKER-58f2';
    private const string PROJECT_PATH = 'PROJECT-PATH-MARKER-9d61/sample';

    /** Strings of the delivery that must never reach the context, the block or a log record. */
    private const array DELIVERY_MARKERS = ['TITLE-MARKER', 'DESCRIPTION-MARKER', 'NOTE-MARKER', 'AUTHOR-MARKER', 'PROJECT-PATH-MARKER'];

    private FakeAnswerAgent $agent;
    private FakeAnswerReplyPort $port;

    protected function setUp(): void
    {
        $this->setUpFixtures();
        $this->agent = new FakeAnswerAgent(AnswerAgentResult::answered('Sample answer.'));
        $this->port = new FakeAnswerReplyPort(AnswerReplyResult::posted('note:9001'));
    }

    /** @return iterable<string, array{string, string, string}> */
    public static function targets(): iterable
    {
        yield 'merge request' => [Reference::MERGE_REQUEST, '12', 'merge request'];
        yield 'issue' => [Reference::ISSUE, '7', 'issue'];
    }

    #[DataProvider('targets')]
    public function testATargetYieldsExactlyTheThreeIdentifiers(string $targetKind, string $targetId, string $name): void
    {
        $event = $this->deliveryEvent(Reference::PROJECT, '101', $targetKind, $targetId);

        $outcome = $this->handler()->handle($this->job($event, AnswerProcess::ANSWER_TOPIC));

        $this->assertComplete($outcome);
        self::assertCount(1, $this->agent->requests);
        $request = $this->agent->requests[0];
        self::assertEquals(new AnswerTargetContext('101', $targetKind, $targetId), $request->targetContext);
        self::assertSame(['projectId' => '101', 'targetKind' => $targetKind, 'targetId' => $targetId], get_object_vars($request->targetContext));
        // The tool guard gets the same project id as its only allowed value.
        self::assertSame($request->projectId, $request->targetContext->projectId);
        self::assertSame(self::NOTE, $request->question);
        self::assertSame([AnswerHandler::ANSWERED_MESSAGE], array_column($this->logger->records, 'message'), 'no record of a missing context');

        $block = NeuronAnswerAgent::systemBlock($request->targetContext);
        self::assertStringContainsString('project_id: 101', $block);
        self::assertStringContainsString('kind: '.$targetKind, $block);
        self::assertStringContainsString('iid: '.$targetId, $block);
        self::assertStringContainsString('the number of the '.$name.' inside its project, not a global id', $block);
        $this->assertNoDeliveryText($block);
        $this->assertNoDeliveryText(json_encode(get_object_vars($request->targetContext), \JSON_THROW_ON_ERROR));
        $this->assertNoDeliveryText($this->logger->dump());
    }

    /** @return iterable<string, array{string|null, string|null, string|null, string|null, string}> */
    public static function invalidReferences(): iterable
    {
        yield 'project kind group' => ['group', '101', Reference::MERGE_REQUEST, '12', AnswerTargetContext::PROJECT_KIND_UNSUPPORTED];
        yield 'project kind missing' => [null, '101', Reference::MERGE_REQUEST, '12', AnswerTargetContext::PROJECT_KIND_UNSUPPORTED];
        yield 'target kind recording' => [Reference::PROJECT, '101', 'recording', '12', AnswerTargetContext::TARGET_KIND_UNSUPPORTED];
        yield 'target kind tag' => [Reference::PROJECT, '101', 'tag', '12', AnswerTargetContext::TARGET_KIND_UNSUPPORTED];
        yield 'target kind note' => [Reference::PROJECT, '101', Reference::NOTE, '12', AnswerTargetContext::TARGET_KIND_UNSUPPORTED];
        yield 'target kind missing' => [Reference::PROJECT, '101', null, '12', AnswerTargetContext::TARGET_KIND_UNSUPPORTED];
        yield 'project id missing' => [Reference::PROJECT, null, Reference::MERGE_REQUEST, '12', AnswerTargetContext::PROJECT_ID_INVALID];
        yield 'project id 0' => [Reference::PROJECT, '0', Reference::MERGE_REQUEST, '12', AnswerTargetContext::PROJECT_ID_INVALID];
        yield 'project id -1' => [Reference::PROJECT, '-1', Reference::ISSUE, '12', AnswerTargetContext::PROJECT_ID_INVALID];
        yield 'project id 14abc' => [Reference::PROJECT, '14abc', Reference::MERGE_REQUEST, '12', AnswerTargetContext::PROJECT_ID_INVALID];
        yield 'project id path' => [Reference::PROJECT, 'group/sample', Reference::MERGE_REQUEST, '12', AnswerTargetContext::PROJECT_ID_INVALID];
        yield 'project id with a space' => [Reference::PROJECT, ' 101', Reference::MERGE_REQUEST, '12', AnswerTargetContext::PROJECT_ID_INVALID];
        yield 'project id with a trailing line break' => [Reference::PROJECT, "101\n", Reference::MERGE_REQUEST, '12', AnswerTargetContext::PROJECT_ID_INVALID];
        yield 'project id with a leading zero' => [Reference::PROJECT, '0101', Reference::MERGE_REQUEST, '12', AnswerTargetContext::PROJECT_ID_INVALID];
        yield 'project id over-long' => [Reference::PROJECT, str_repeat('9', AnswerTargetContext::MAX_ID_DIGITS + 1), Reference::MERGE_REQUEST, '12', AnswerTargetContext::PROJECT_ID_INVALID];
        yield 'target id missing' => [Reference::PROJECT, '101', Reference::ISSUE, null, AnswerTargetContext::TARGET_ID_INVALID];
        yield 'target id 0' => [Reference::PROJECT, '101', Reference::MERGE_REQUEST, '0', AnswerTargetContext::TARGET_ID_INVALID];
        yield 'target id -1' => [Reference::PROJECT, '101', Reference::MERGE_REQUEST, '-1', AnswerTargetContext::TARGET_ID_INVALID];
        yield 'target id 14abc' => [Reference::PROJECT, '101', Reference::ISSUE, '14abc', AnswerTargetContext::TARGET_ID_INVALID];
        yield 'target id with whitespace' => [Reference::PROJECT, '101', Reference::MERGE_REQUEST, "1 2", AnswerTargetContext::TARGET_ID_INVALID];
        yield 'target id with a tab' => [Reference::PROJECT, '101', Reference::MERGE_REQUEST, "\t12", AnswerTargetContext::TARGET_ID_INVALID];
        yield 'target id over-long' => [Reference::PROJECT, '101', Reference::MERGE_REQUEST, '1'.str_repeat('0', AnswerTargetContext::MAX_ID_DIGITS), AnswerTargetContext::TARGET_ID_INVALID];
        yield 'everything missing' => [null, null, null, null, AnswerTargetContext::PROJECT_KIND_UNSUPPORTED];
    }

    #[DataProvider('invalidReferences')]
    public function testWithoutABuildableContextTheAgentRunsAsBeforeAndOneRecordNamesTheCase(?string $projectKind, ?string $projectId, ?string $targetKind, ?string $targetId, string $case): void
    {
        $event = $this->deliveryEvent($projectKind, $projectId, $targetKind, $targetId);

        $outcome = $this->handler()->handle($this->job($event, AnswerProcess::ANSWER_TOPIC));

        $this->assertComplete($outcome);
        self::assertSame(WebhookEvent::STATUS_COMPLETED, $event->getStatus(), 'answered as before');
        self::assertCount(1, $this->port->posts);
        self::assertCount(1, $this->agent->requests);
        $request = $this->agent->requests[0];
        self::assertNull($request->targetContext);
        // Unchanged from 0.8.0: the question and the guard's project.
        self::assertSame(self::NOTE, $request->question);
        self::assertSame($projectId, $request->projectId);

        $records = array_values(array_filter($this->logger->records, static fn (array $record): bool => AnswerHandler::NO_TARGET_CONTEXT_MESSAGE === $record['message']));
        self::assertCount(1, $records);
        self::assertSame('info', $records[0]['level']);
        self::assertSame(['event_id' => $event->getId()->toRfc4122(), 'case' => $case], $records[0]['context']);
        // The only other record is the success line, without the case.
        self::assertSame([AnswerHandler::NO_TARGET_CONTEXT_MESSAGE, AnswerHandler::ANSWERED_MESSAGE], array_column($this->logger->records, 'message'));

        $dump = $this->logger->dump();
        $this->assertNoDeliveryText($dump);
        // The rejected raw value is not logged (checked where it cannot occur
        // by chance in a UUID or a job id: a non-hex letter, a slash or 6+ characters).
        $rejected = match ($case) {
            AnswerTargetContext::PROJECT_KIND_UNSUPPORTED => $projectKind,
            AnswerTargetContext::TARGET_KIND_UNSUPPORTED => $targetKind,
            AnswerTargetContext::PROJECT_ID_INVALID => $projectId,
            default => $targetId,
        };
        $rejected = null === $rejected ? '' : trim($rejected);
        if (\strlen($rejected) >= 6 || 1 === preg_match('~[g-z/]~', $rejected)) {
            self::assertStringNotContainsString($rejected, $dump, 'no rejected raw value in the log');
        }
        self::assertStringNotContainsString(self::PROCESS_INSTANCE, json_encode($records[0], \JSON_THROW_ON_ERROR), 'the event id at most');
    }

    private function handler(): AnswerHandler
    {
        return new AnswerHandler(
            $this->steps([$this->port]),
            $this->agent,
            $this->adapters(),
            new AnswerSanitizer(),
            toolProjectArguments: self::TOOLS,
        );
    }

    /**
     * A started GitLab note event whose payload carries recognisable title,
     * description, note text, author and project path, with the given
     * reference columns.
     */
    private function deliveryEvent(?string $projectKind, ?string $projectId, ?string $targetKind, ?string $targetId): WebhookEvent
    {
        $payload = json_encode([
            'object_kind' => 'note',
            'user' => ['name' => self::AUTHOR, 'username' => self::AUTHOR],
            'project' => ['id' => 101, 'path_with_namespace' => self::PROJECT_PATH],
            'object_attributes' => ['note' => self::NOTE, 'noteable_type' => 'MergeRequest'],
            'merge_request' => ['iid' => 12, 'title' => self::TITLE, 'description' => self::DESCRIPTION],
            'issue' => ['iid' => 7, 'title' => self::TITLE, 'description' => self::DESCRIPTION],
        ], \JSON_THROW_ON_ERROR);
        $event = $this->event(payload: $payload);
        foreach (['projectKind' => $projectKind, 'projectId' => $projectId, 'targetKind' => $targetKind, 'targetId' => $targetId] as $property => $value) {
            new \ReflectionProperty(WebhookEvent::class, $property)->setValue($event, $value);
        }

        return $event;
    }

    private function assertNoDeliveryText(string $text): void
    {
        foreach (self::DELIVERY_MARKERS as $marker) {
            self::assertStringNotContainsString($marker, $text);
        }
    }
}
