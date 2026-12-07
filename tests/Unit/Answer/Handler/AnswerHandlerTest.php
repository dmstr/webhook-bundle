<?php

// file generated with AI assistance: Claude Code - 2026-12-07 12:12:16 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\Tests\Unit\Answer\Handler;

use Dmstr\Flowable\Worker\ExternalWorkerJob;
use Dmstr\Flowable\Worker\ExternalWorkerOutcome;
use Dmstr\Webhook\Adapter\PassthroughParser;
use Dmstr\Webhook\Answer\Agent\AnswerAgentResult;
use Dmstr\Webhook\Answer\AnswerFailure;
use Dmstr\Webhook\Answer\AnswerHandler;
use Dmstr\Webhook\Answer\AnswerSanitizer;
use Dmstr\Webhook\Answer\Reply\AnswerReplyResult;
use Dmstr\Webhook\Entity\WebhookEvent;
use Dmstr\Webhook\Process\AnswerProcess;
use Dmstr\Webhook\Process\Start\ProcessStartVariables;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The state table of {@see AnswerHandler::handle()}, row by row, without a
 * database: in-memory events, a fake agent and a fake reply port. Every
 * outcome passes {@see AnswerHandlerFixtures::assertSafe()}.
 */
final class AnswerHandlerTest extends TestCase
{
    use AnswerHandlerFixtures;

    private const string REPLY_REFERENCE = 'note:9001';

    private FakeAnswerAgent $agent;
    private FakeAnswerReplyPort $port;

    protected function setUp(): void
    {
        $this->setUpFixtures();
        $this->agent = new FakeAnswerAgent(AnswerAgentResult::answered(self::ANSWER));
        $this->port = new FakeAnswerReplyPort(AnswerReplyResult::posted(self::REPLY_REFERENCE));
    }

    public function testServesTheAnswerTopic(): void
    {
        self::assertSame([AnswerProcess::ANSWER_TOPIC], $this->handler()->topics());
    }

    // Row 7: success.

    public function testPostsTheSanitizedAnswerWithTheSanitizedQuoteAndRecordsIt(): void
    {
        $event = $this->event();

        $outcome = $this->handle($this->job($event, AnswerProcess::ANSWER_TOPIC));

        $this->assertComplete($outcome);
        $sanitizer = new AnswerSanitizer();
        self::assertSame([['body' => $sanitizer->sanitize(self::ANSWER), 'quote' => $sanitizer->quote(self::QUESTION)]], $this->port->posts);
        self::assertStringNotContainsString("\n/merge", $this->port->posts[0]['body'], 'The quick action of the answer is defused.');
        self::assertStringNotContainsString('@all', (string) $this->port->posts[0]['quote'], 'The mention of the question is defused.');
        self::assertSame(WebhookEvent::STATUS_COMPLETED, $event->getStatus());
        self::assertSame(self::REPLY_REFERENCE, $event->getReplyReference());
        self::assertSame([], $this->events->claims);
        self::assertSame(1, $this->events->attempts[$event->getId()->toRfc4122()]);
    }

    public function testTheAgentRequestCarriesTheQuestionOnlyAsQuestionWithTheEventsProjectAndTheToolMap(): void
    {
        $event = $this->event();

        $this->handle($this->job($event, AnswerProcess::ANSWER_TOPIC));

        self::assertCount(1, $this->agent->requests);
        $request = $this->agent->requests[0];
        self::assertSame(self::QUESTION, $request->question);
        self::assertSame(self::AGENT, $request->agent);
        self::assertSame(self::PROJECT_ID, $request->projectId);
        self::assertSame(self::TOOLS, $request->toolProjectArguments);
        self::assertStringNotContainsString('QUESTION-MARKER', json_encode([$request->agent, $request->projectId, $request->toolProjectArguments], \JSON_THROW_ON_ERROR));
    }

    public function testTakesTheAgentOfTheRouteWhenTheJobCarriesNone(): void
    {
        $event = $this->event();
        $this->events->routeAgents[$event->getId()->toRfc4122()] = 'route-agent';

        $outcome = $this->handle($this->job($event, AnswerProcess::ANSWER_TOPIC, agent: null));

        $this->assertComplete($outcome);
        self::assertSame('route-agent', $this->agent->requests[0]->agent);
    }

    public function testLostClaimAfterPostingStillCompletesAndNeverPostsAgain(): void
    {
        $event = $this->event();
        $this->events->recordFails = true;

        $outcome = $this->handle($this->job($event, AnswerProcess::ANSWER_TOPIC));

        $this->assertComplete($outcome);
        self::assertCount(1, $this->port->posts);
        self::assertSame([AnswerFailure::AnswerNotRecorded->value], $this->loggedCategories());
    }

    public function testAThrowingRecordAfterPostingStillCompletes(): void
    {
        $event = $this->event();
        $this->events->throwOn['record'] = self::EXCEPTION_MARKER;

        $outcome = $this->handle($this->job($event, AnswerProcess::ANSWER_TOPIC));

        $this->assertComplete($outcome);
        self::assertCount(1, $this->port->posts);
        self::assertSame([AnswerFailure::AnswerNotRecorded->value], $this->loggedCategories());
        self::assertStringContainsString(\RuntimeException::class, $this->logger->dump());
    }

    // Row 1: nothing to do.

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function invalidEventIds(): iterable
    {
        yield 'no event id' => [[ProcessStartVariables::AGENT => self::AGENT]];
        yield 'not a UUID' => [[ProcessStartVariables::EVENT_ID => 'not-a-uuid', ProcessStartVariables::AGENT => self::AGENT]];
        yield 'unknown event' => [[ProcessStartVariables::EVENT_ID => '0193a1b2-0000-7000-8000-000000000000', ProcessStartVariables::AGENT => self::AGENT]];
    }

    /**
     * @param array<string, mixed> $variables
     */
    #[DataProvider('invalidEventIds')]
    public function testCompletesWithoutAnEvent(array $variables): void
    {
        $this->event();

        $outcome = $this->handle($this->job(null, AnswerProcess::ANSWER_TOPIC, $variables));

        $this->assertNothingDone($outcome);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function terminalStatuses(): iterable
    {
        foreach (array_diff(WebhookEvent::STATUSES, [WebhookEvent::STATUS_STARTED]) as $status) {
            yield $status => [$status];
        }
    }

    #[DataProvider('terminalStatuses')]
    public function testCompletesForAnEventThatIsNotStarted(string $status): void
    {
        $event = $this->event(status: $status);

        $outcome = $this->handle($this->job($event, AnswerProcess::ANSWER_TOPIC));

        $this->assertNothingDone($outcome);
        self::assertSame($status, $event->getStatus());
    }

    public function testIsIdempotentForAnEventWithAReplyReference(): void
    {
        $event = $this->event(replyReference: 'note:1');

        $outcome = $this->handle($this->job($event, AnswerProcess::ANSWER_TOPIC));

        $this->assertNothingDone($outcome);
        self::assertSame('note:1', $event->getReplyReference());
    }

    // Row 2: claim not obtained.

    public function testRetriesAfterTheLeaseWhenAnotherAttemptHoldsTheClaim(): void
    {
        $event = $this->event(attempts: 1);
        $this->events->claimDenied = true;

        $outcome = $this->handle($this->job($event, AnswerProcess::ANSWER_TOPIC, retries: 0));

        $this->assertFail($outcome, AnswerFailure::Claimed, 'PT600S', retries: 1);
        self::assertSame([], $this->port->posts);
        self::assertSame([], $this->agent->requests);
        self::assertSame([], $this->events->callsOf('release'));
        self::assertSame(1, $this->events->attempts[$event->getId()->toRfc4122()]);
    }

    public function testKeepsTheEnginesRetriesWhenAnotherAttemptHoldsTheClaim(): void
    {
        $event = $this->event();
        $this->events->claimDenied = true;

        $this->assertFail($this->handle($this->job($event, AnswerProcess::ANSWER_TOPIC, retries: 5)), AnswerFailure::Claimed, 'PT600S', retries: 5);
    }

    // Row 3: counter above the limit.

    public function testGivesUpWhenTheCounterIsAboveTheLimit(): void
    {
        $event = $this->event(attempts: 3);

        $outcome = $this->handle($this->job($event, AnswerProcess::ANSWER_TOPIC));

        $this->assertGaveUp($outcome, $event, AnswerFailure::AttemptsExhausted);
        self::assertSame([], $this->agent->requests);
    }

    // Rows 4 and 5: no retry helps.

    public function testGivesUpWithoutAnAgent(): void
    {
        $event = $this->event();

        $outcome = $this->handle($this->job($event, AnswerProcess::ANSWER_TOPIC, agent: null));

        $this->assertGaveUp($outcome, $event, AnswerFailure::AgentMissing);
        self::assertSame([], $this->agent->requests);
    }

    public function testGivesUpWhenTheAgentIsUnavailable(): void
    {
        $event = $this->event();
        $this->agent->result = AnswerAgentResult::unavailable();

        $this->assertGaveUp($this->handle($this->job($event, AnswerProcess::ANSWER_TOPIC)), $event, AnswerFailure::AgentUnavailable);
    }

    public function testGivesUpWhenTheInjectionGateBlocksAndPostsNothing(): void
    {
        $event = $this->event();
        $this->agent->result = AnswerAgentResult::injectionBlocked();

        $this->assertGaveUp($this->handle($this->job($event, AnswerProcess::ANSWER_TOPIC)), $event, AnswerFailure::InjectionBlocked);
    }

    public function testGivesUpWhenTheAdapterLacksTheNoteTextCapability(): void
    {
        $event = $this->event(sourceType: PassthroughParser::SOURCE);

        $this->assertGaveUp($this->handle($this->job($event, AnswerProcess::ANSWER_TOPIC)), $event, AnswerFailure::QuestionUnreadable);
        self::assertSame([], $this->agent->requests);
    }

    public function testGivesUpWhenThePayloadCarriesNoNoteText(): void
    {
        $event = $this->event(payload: json_encode(['object_kind' => 'push', 'ref' => self::PAYLOAD_MARKER], \JSON_THROW_ON_ERROR));

        $this->assertGaveUp($this->handle($this->job($event, AnswerProcess::ANSWER_TOPIC)), $event, AnswerFailure::QuestionUnreadable);
        self::assertSame([], $this->agent->requests);
    }

    public function testGivesUpWhenNoReplyPortSupportsTheSource(): void
    {
        $event = $this->event();
        $this->port = new FakeAnswerReplyPort(AnswerReplyResult::posted(self::REPLY_REFERENCE), 'basecamp4');

        $this->assertGaveUp($this->handle($this->job($event, AnswerProcess::ANSWER_TOPIC)), $event, AnswerFailure::ReplyPortMissing);
        self::assertSame([], $this->agent->requests, 'The agent does not run for an answer that cannot be posted.');
    }

    public function testUsesTheFirstReplyPortThatSupportsTheSource(): void
    {
        $event = $this->event();
        $other = new FakeAnswerReplyPort(AnswerReplyResult::failed(), 'basecamp4');
        $second = new FakeAnswerReplyPort(AnswerReplyResult::failed());
        $handler = $this->handler([$other, $this->port, $second]);

        $this->assertComplete($this->handle($this->job($event, AnswerProcess::ANSWER_TOPIC), $handler));
        self::assertSame([], $other->posts);
        self::assertSame([], $second->posts);
        self::assertCount(1, $this->port->posts);
    }

    public function testGivesUpWhenTheReplyConnectionIsUnusable(): void
    {
        $event = $this->event();
        $this->port->result = AnswerReplyResult::connectionUnusable();

        $this->assertGaveUp($this->handle($this->job($event, AnswerProcess::ANSWER_TOPIC)), $event, AnswerFailure::ReplyConnectionUnusable, posts: 1);
    }

    public function testGivesUpWhenTheReplyTargetIsUnsupported(): void
    {
        $event = $this->event();
        $this->port->result = AnswerReplyResult::targetUnsupported();

        $this->assertGaveUp($this->handle($this->job($event, AnswerProcess::ANSWER_TOPIC)), $event, AnswerFailure::ReplyTargetUnsupported, posts: 1);
    }

    // Row 6: retryable failures.

    /**
     * @return iterable<string, array{string, int, AnswerFailure}>
     */
    public static function retryableFailures(): iterable
    {
        foreach (['agent' => AnswerFailure::AgentFailed, 'reply' => AnswerFailure::ReplyFailed] as $side => $failure) {
            foreach ([1, 2] as $attempt) {
                yield $side.' failure, attempt '.$attempt => [$side, $attempt, $failure];
            }
        }
    }

    #[DataProvider('retryableFailures')]
    public function testRetriesARetryableFailureBelowTheLimit(string $side, int $attempt, AnswerFailure $failure): void
    {
        $event = $this->event(attempts: $attempt - 1);
        $this->failOn($side);

        $outcome = $this->handle($this->job($event, AnswerProcess::ANSWER_TOPIC, retries: 0));

        $this->assertFail($outcome, $failure, 'PT30S', retries: 1);
        self::assertSame(WebhookEvent::STATUS_STARTED, $event->getStatus());
        self::assertNull($event->getError(), 'A retry releases its claim without a category.');
        self::assertSame([], $this->events->claims, 'The retry can claim at once.');
        self::assertSame($attempt, $this->events->attempts[$event->getId()->toRfc4122()]);
        self::assertSame([$failure->value], $this->loggedCategories());
    }

    /**
     * @return iterable<string, array{string, AnswerFailure}>
     */
    public static function retryableFailuresAtTheLimit(): iterable
    {
        yield 'agent failure, attempt 3' => ['agent', AnswerFailure::AgentFailed];
        yield 'reply failure, attempt 3' => ['reply', AnswerFailure::ReplyFailed];
    }

    #[DataProvider('retryableFailuresAtTheLimit')]
    public function testGivesUpARetryableFailureAtTheLimit(string $side, AnswerFailure $failure): void
    {
        $event = $this->event(attempts: 2);
        $this->failOn($side);

        $this->assertGaveUp($this->handle($this->job($event, AnswerProcess::ANSWER_TOPIC)), $event, $failure, posts: 'reply' === $side ? 1 : 0);
    }

    public function testTheRetryDelayAndTheLimitAreSettings(): void
    {
        $event = $this->event(attempts: 3);
        $this->agent->result = AnswerAgentResult::failed();
        $handler = new AnswerHandler($this->steps([$this->port]), $this->agent, $this->adapters(), new AnswerSanitizer(), claimLease: 60, maxAttempts: 5, retryDelay: 90);

        $this->assertFail($this->handle($this->job($event, AnswerProcess::ANSWER_TOPIC), $handler), AnswerFailure::AgentFailed, 'PT90S');
    }

    // Unexpected throwables.

    public function testAThrowingAgentIsARetryableFailure(): void
    {
        $event = $this->event();
        $this->agent->throw = self::EXCEPTION_MARKER;

        $this->assertFail($this->handle($this->job($event, AnswerProcess::ANSWER_TOPIC)), AnswerFailure::AnswerFailed, 'PT30S');
        self::assertSame([], $this->events->claims);
        self::assertStringContainsString(\RuntimeException::class, $this->logger->dump());
    }

    public function testAThrowingAgentAtTheLimitGivesUp(): void
    {
        $event = $this->event(attempts: 2);
        $this->agent->throw = self::EXCEPTION_MARKER;

        $this->assertGaveUp($this->handle($this->job($event, AnswerProcess::ANSWER_TOPIC)), $event, AnswerFailure::AnswerFailed);
    }

    public function testAThrowingReplyPortIsARetryableFailure(): void
    {
        $event = $this->event();
        $this->port->throw = self::EXCEPTION_MARKER;

        $this->assertFail($this->handle($this->job($event, AnswerProcess::ANSWER_TOPIC)), AnswerFailure::AnswerFailed, 'PT30S');
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function storeMethodsBeforeTheClaim(): iterable
    {
        yield 'load' => ['load'];
        yield 'claim' => ['claim'];
    }

    #[DataProvider('storeMethodsBeforeTheClaim')]
    public function testAThrowingStoreBeforeTheClaimIsAFailWithARetry(string $method): void
    {
        $event = $this->event();
        $this->events->throwOn[$method] = self::EXCEPTION_MARKER;

        $outcome = $this->handle($this->job($event, AnswerProcess::ANSWER_TOPIC, retries: 0));

        $this->assertFail($outcome, AnswerFailure::AnswerFailed, 'PT30S', retries: 1);
        self::assertSame([], $this->port->posts);
    }

    public function testAThrowingReleaseStillGivesUp(): void
    {
        $event = $this->event();
        $this->agent->result = AnswerAgentResult::unavailable();
        $this->events->throwOn['release'] = self::EXCEPTION_MARKER;

        $outcome = $this->handle($this->job($event, AnswerProcess::ANSWER_TOPIC));

        self::assertSame(ExternalWorkerOutcome::KIND_BPMN_ERROR, $outcome->kind);
        self::assertSame(AnswerProcess::ERROR_CODE, $outcome->errorCode);
    }

    // Settings.

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function invalidSettings(): iterable
    {
        yield 'lease 0' => [['claimLease' => 0]];
        yield 'no attempt' => [['maxAttempts' => 0]];
        yield 'negative delay' => [['retryDelay' => -1]];
        yield 'tool without argument' => [['toolProjectArguments' => ['search' => '']]];
        yield 'tool list' => [['toolProjectArguments' => ['project_id']]];
    }

    /**
     * @param array<string, mixed> $settings
     */
    #[DataProvider('invalidSettings')]
    public function testRejectsInvalidSettings(array $settings): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new AnswerHandler($this->steps([$this->port]), $this->agent, $this->adapters(), new AnswerSanitizer(), ...$settings);
    }

    /**
     * @param list<FakeAnswerReplyPort>|null $ports
     */
    private function handler(?array $ports = null): AnswerHandler
    {
        return new AnswerHandler(
            $this->steps($ports ?? [$this->port]),
            $this->agent,
            $this->adapters(),
            new AnswerSanitizer(),
            toolProjectArguments: self::TOOLS,
        );
    }

    private function handle(ExternalWorkerJob $job, ?AnswerHandler $handler = null): ExternalWorkerOutcome
    {
        $outcome = ($handler ?? $this->handler())->handle($job);
        $this->assertSafe($outcome);

        return $outcome;
    }

    private function failOn(string $side): void
    {
        if ('agent' === $side) {
            $this->agent->result = AnswerAgentResult::failed();
        } else {
            $this->port->result = AnswerReplyResult::failed();
        }
    }

    private function assertNothingDone(ExternalWorkerOutcome $outcome): void
    {
        $this->assertComplete($outcome);
        self::assertSame([], $this->port->posts);
        self::assertSame([], $this->agent->requests);
        self::assertSame([], $this->events->callsOf('claim'));
    }

    /**
     * The BPMN error without variables, the claim released with the
     * category in `error`, the event still `started`.
     */
    private function assertGaveUp(ExternalWorkerOutcome $outcome, WebhookEvent $event, AnswerFailure $failure, int $posts = 0): void
    {
        self::assertSame(ExternalWorkerOutcome::KIND_BPMN_ERROR, $outcome->kind);
        self::assertSame(AnswerProcess::ERROR_CODE, $outcome->errorCode);
        self::assertSame([], $outcome->variables);
        self::assertSame(WebhookEvent::STATUS_STARTED, $event->getStatus());
        self::assertSame($failure->value, $event->getError());
        self::assertSame([], $this->events->claims);
        self::assertNull($event->getReplyReference());
        self::assertCount($posts, $this->port->posts);
        self::assertSame([$failure->value], $this->loggedCategories());
    }
}
