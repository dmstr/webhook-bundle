<?php

// file generated with AI assistance: Claude Code - 2026-12-07 12:12:16 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\Tests\Unit\Answer\Handler;

use Dmstr\Flowable\Worker\ExternalWorkerJob;
use Dmstr\Flowable\Worker\ExternalWorkerOutcome;
use Dmstr\Webhook\Answer\Agent\AnswerAgentResult;
use Dmstr\Webhook\Answer\AnswerFailure;
use Dmstr\Webhook\Answer\AnswerHandler;
use Dmstr\Webhook\Answer\AnswerSanitizer;
use Dmstr\Webhook\Answer\ErrorAnswerHandler;
use Dmstr\Webhook\Answer\Reply\AnswerReplyResult;
use Dmstr\Webhook\Entity\WebhookEvent;
use Dmstr\Webhook\Process\AnswerProcess;
use Dmstr\Webhook\Process\Start\ProcessStartVariables;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The state table of {@see ErrorAnswerHandler::handle()}, without a
 * database: one error answer with the category and the process instance id
 * only, the event ends `failed` whether or not it was posted, and the job
 * always completes (except while another attempt holds the claim).
 */
final class ErrorAnswerHandlerTest extends TestCase
{
    use AnswerHandlerFixtures;

    private const string REPLY_REFERENCE = 'note:9002';

    private FakeAnswerReplyPort $port;

    protected function setUp(): void
    {
        $this->setUpFixtures();
        $this->port = new FakeAnswerReplyPort(AnswerReplyResult::posted(self::REPLY_REFERENCE));
    }

    public function testServesTheErrorAnswerTopic(): void
    {
        self::assertSame([AnswerProcess::ERROR_ANSWER_TOPIC], $this->handler()->topics());
    }

    public function testPostsTheErrorAnswerAndEndsTheEventFailedWithItsReference(): void
    {
        $event = $this->event(error: AnswerFailure::AgentUnavailable->value);

        $outcome = $this->handle($this->job($event, AnswerProcess::ERROR_ANSWER_TOPIC));

        $this->assertComplete($outcome);
        self::assertCount(1, $this->port->posts);
        $post = $this->port->posts[0];
        self::assertNull($post['quote'], 'The error answer quotes nothing.');
        self::assertSame((new AnswerSanitizer())->sanitize(ErrorAnswerHandler::errorAnswer(AnswerFailure::AgentUnavailable, self::PROCESS_INSTANCE)), $post['body']);
        self::assertStringContainsString(AnswerFailure::AgentUnavailable->value, $post['body']);
        self::assertStringContainsString(self::PROCESS_INSTANCE, $post['body']);
        self::assertStringNotContainsString('QUESTION-MARKER', $post['body']);
        self::assertStringNotContainsString(self::PAYLOAD_MARKER, $post['body']);
        $this->assertFailed($event, AnswerFailure::AgentUnavailable, self::REPLY_REFERENCE);
    }

    public function testTheBodyIsTheFixedTemplate(): void
    {
        self::assertSame(
            'Sorry, this question could not be answered (reason: `reply_failed`, process instance: `p-1`).',
            ErrorAnswerHandler::errorAnswer(AnswerFailure::ReplyFailed, 'p-1'),
        );
        self::assertStringContainsString('`'.ErrorAnswerHandler::UNKNOWN_INSTANCE.'`', ErrorAnswerHandler::errorAnswer(AnswerFailure::ReplyFailed, null));
    }

    /**
     * @return iterable<string, array{string|null}>
     */
    public static function unknownErrors(): iterable
    {
        yield 'no error' => [null];
        yield 'not a category' => ['some other text'];
    }

    #[DataProvider('unknownErrors')]
    public function testAnErrorThatIsNoCategoryBecomesTheGenericOne(?string $error): void
    {
        $event = $this->event(error: $error);

        $this->assertComplete($this->handle($this->job($event, AnswerProcess::ERROR_ANSWER_TOPIC)));

        self::assertStringContainsString(AnswerFailure::AnswerFailed->value, $this->port->posts[0]['body']);
        $this->assertFailed($event, AnswerFailure::AnswerFailed, self::REPLY_REFERENCE);
    }

    /**
     * @return iterable<string, array{AnswerReplyResult}>
     */
    public static function failedPosts(): iterable
    {
        yield 'request failed' => [AnswerReplyResult::failed()];
        yield 'connection unusable' => [AnswerReplyResult::connectionUnusable()];
        yield 'target unsupported' => [AnswerReplyResult::targetUnsupported()];
    }

    #[DataProvider('failedPosts')]
    public function testAFailedPostStillEndsTheEventFailedAndCompletes(AnswerReplyResult $result): void
    {
        $event = $this->event(error: AnswerFailure::AgentFailed->value);
        $this->port->result = $result;

        $this->assertComplete($this->handle($this->job($event, AnswerProcess::ERROR_ANSWER_TOPIC)));

        self::assertCount(1, $this->port->posts, 'One post attempt, no retry.');
        $this->assertFailed($event, AnswerFailure::AgentFailed, null);
    }

    public function testWithoutAReplyPortTheEventStillEndsFailed(): void
    {
        $event = $this->event(error: AnswerFailure::ReplyPortMissing->value);
        $this->port = new FakeAnswerReplyPort(AnswerReplyResult::posted(self::REPLY_REFERENCE), 'basecamp4');

        $this->assertComplete($this->handle($this->job($event, AnswerProcess::ERROR_ANSWER_TOPIC)));

        self::assertSame([], $this->port->posts);
        $this->assertFailed($event, AnswerFailure::ReplyPortMissing, null);
    }

    public function testAThrowingPortStillEndsTheEventFailed(): void
    {
        $event = $this->event(error: AnswerFailure::AgentFailed->value);
        $this->port->throw = self::EXCEPTION_MARKER;

        $this->assertComplete($this->handle($this->job($event, AnswerProcess::ERROR_ANSWER_TOPIC)));

        $this->assertFailed($event, AnswerFailure::AgentFailed, null);
        self::assertStringContainsString(\RuntimeException::class, $this->logger->dump());
    }

    public function testAThrowingStoreOnReadStillEndsTheEventFailedBestEffort(): void
    {
        $event = $this->event(error: AnswerFailure::AgentFailed->value);
        $this->events->throwOn['load'] = self::EXCEPTION_MARKER;

        $this->assertComplete($this->handle($this->job($event, AnswerProcess::ERROR_ANSWER_TOPIC)));

        self::assertSame([], $this->port->posts);
        $this->assertFailed($event, AnswerFailure::AnswerFailed, null);
    }

    public function testAThrowingStoreOnFailStillCompletes(): void
    {
        $event = $this->event(error: AnswerFailure::AgentFailed->value);
        $this->events->throwOn['fail'] = self::EXCEPTION_MARKER;

        $this->assertComplete($this->handle($this->job($event, AnswerProcess::ERROR_ANSWER_TOPIC)));

        self::assertCount(1, $this->port->posts, 'Never posted twice.');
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
        $event = $this->event(status: $status, error: AnswerFailure::AgentFailed->value);

        $this->assertComplete($this->handle($this->job($event, AnswerProcess::ERROR_ANSWER_TOPIC)));

        self::assertSame([], $this->port->posts);
        self::assertSame([], $this->events->callsOf('fail'));
        self::assertSame($status, $event->getStatus());
    }

    public function testCompletesForAnEventWithAReplyReference(): void
    {
        $event = $this->event(replyReference: 'note:1');

        $this->assertComplete($this->handle($this->job($event, AnswerProcess::ERROR_ANSWER_TOPIC)));

        self::assertSame([], $this->port->posts);
        self::assertSame([], $this->events->callsOf('fail'));
    }

    public function testCompletesWithoutAnEventId(): void
    {
        $this->event();

        $this->assertComplete($this->handle($this->job(null, AnswerProcess::ERROR_ANSWER_TOPIC, [ProcessStartVariables::EVENT_ID => 'nope'])));

        self::assertSame([], $this->port->posts);
        self::assertSame([], $this->events->callsOf('fail'));
    }

    public function testRetriesAfterTheLeaseWhenAnotherAttemptHoldsTheClaim(): void
    {
        $event = $this->event();
        $this->events->claimDenied = true;

        $outcome = $this->handle($this->job($event, AnswerProcess::ERROR_ANSWER_TOPIC, retries: 0));

        $this->assertFail($outcome, AnswerFailure::Claimed, 'PT600S', retries: 1);
        self::assertSame([], $this->port->posts);
        self::assertSame(WebhookEvent::STATUS_STARTED, $event->getStatus());
    }

    public function testReportsTheCategoryTheAnswerWorkerGaveUpWith(): void
    {
        $event = $this->event();
        $agent = new FakeAnswerAgent(AnswerAgentResult::injectionBlocked());
        $answer = new AnswerHandler($this->steps([$this->port]), $agent, $this->adapters(), new AnswerSanitizer());

        $gaveUp = $answer->handle($this->job($event, AnswerProcess::ANSWER_TOPIC));
        self::assertSame(ExternalWorkerOutcome::KIND_BPMN_ERROR, $gaveUp->kind);
        $this->assertComplete($this->handle($this->job($event, AnswerProcess::ERROR_ANSWER_TOPIC)));

        self::assertCount(1, $this->port->posts);
        self::assertStringContainsString(AnswerFailure::InjectionBlocked->value, $this->port->posts[0]['body']);
        $this->assertFailed($event, AnswerFailure::InjectionBlocked, self::REPLY_REFERENCE);
    }

    private function handler(): ErrorAnswerHandler
    {
        return new ErrorAnswerHandler($this->steps([$this->port]), new AnswerSanitizer());
    }

    private function handle(ExternalWorkerJob $job): ExternalWorkerOutcome
    {
        $outcome = $this->handler()->handle($job);
        $this->assertSafe($outcome);

        return $outcome;
    }

    private function assertFailed(WebhookEvent $event, AnswerFailure $failure, ?string $reference): void
    {
        self::assertSame(WebhookEvent::STATUS_FAILED, $event->getStatus());
        self::assertSame($failure->value, $event->getReason());
        self::assertSame($failure->value, $event->getError());
        self::assertSame($reference, $event->getReplyReference());
        self::assertSame([], $this->events->claims);
    }
}
