<?php

// file generated with AI assistance: Claude Code - 2026-12-07 12:12:16 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\Tests\Unit\Answer\Handler;

use Dmstr\Flowable\Worker\ExternalWorkerJob;
use Dmstr\Flowable\Worker\ExternalWorkerOutcome;
use Dmstr\Webhook\Adapter\GitlabParser;
use Dmstr\Webhook\Adapter\PassthroughParser;
use Dmstr\Webhook\Adapter\WebhookAdapterRegistry;
use Dmstr\Webhook\Answer\AnswerFailure;
use Dmstr\Webhook\Answer\AnswerJobSteps;
use Dmstr\Webhook\Answer\Reply\AnswerReplyPortInterface;
use Dmstr\Webhook\Entity\WebhookEndpoint;
use Dmstr\Webhook\Entity\WebhookEvent;
use Dmstr\Webhook\Process\Start\ProcessStartVariables;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\DependencyInjection\ServiceLocator;
use Symfony\Component\Uid\Uuid;

/**
 * Shared fixtures of the answer handler tests: an event of a GitLab note
 * whose payload carries distinctive marker strings, an acquired job as the
 * engine hands it over, the adapters, the shared steps on a frozen clock,
 * and the checks every outcome and every log record must pass.
 *
 * @phpstan-require-extends \PHPUnit\Framework\TestCase
 */
trait AnswerHandlerFixtures
{
    /** Text of the triggering note: a mention and a quick action, which the quote must defuse. */
    private const string QUESTION = "QUESTION-MARKER-7f3a what is the status? @all\n/close";
    private const string ANSWER = "ANSWER-MARKER-91c2 it is done, @someone\n/merge";
    private const string PAYLOAD_MARKER = 'PAYLOAD-MARKER-55d1';
    private const string EXCEPTION_MARKER = 'EXCEPTION-MARKER-0b9e';
    private const string PROCESS_INSTANCE = 'proc-4711';
    private const string PROJECT_ID = '101';
    private const string AGENT = 'agent-answer';
    private const array TOOLS = ['search_issues' => 'project_id', 'read_file' => 'project'];

    private InMemoryAnswerEvents $events;
    private RecordingLogger $logger;
    private MockClock $clock;

    private function setUpFixtures(): void
    {
        $this->events = new InMemoryAnswerEvents();
        $this->logger = new RecordingLogger();
        $this->clock = new MockClock('2026-12-07 10:00:00 UTC');
    }

    /**
     * @param iterable<AnswerReplyPortInterface> $ports
     */
    private function steps(iterable $ports): AnswerJobSteps
    {
        return new AnswerJobSteps($this->events, $ports, $this->clock, $this->logger);
    }

    private function adapters(): WebhookAdapterRegistry
    {
        return new WebhookAdapterRegistry(new ServiceLocator([
            GitlabParser::SOURCE => static fn (): GitlabParser => new GitlabParser(),
            PassthroughParser::SOURCE => static fn (): PassthroughParser => new PassthroughParser(),
        ]));
    }

    /**
     * A started event of a GitLab note (or of another source), stored in the
     * in-memory events.
     */
    private function event(
        string $sourceType = GitlabParser::SOURCE,
        string $status = WebhookEvent::STATUS_STARTED,
        ?string $replyReference = null,
        ?string $payload = null,
        int $attempts = 0,
        ?string $error = null,
    ): WebhookEvent {
        $endpoint = new WebhookEndpoint()->setSourceType($sourceType);
        $payload ??= json_encode([
            'object_kind' => 'note',
            'object_attributes' => ['note' => self::QUESTION, 'description' => self::PAYLOAD_MARKER],
            'project' => ['id' => 101, 'name' => self::PAYLOAD_MARKER],
        ], \JSON_THROW_ON_ERROR);
        $event = new WebhookEvent($endpoint, 'gitlab:note:101:5001', $payload, '/webhook/sample', 'gitlab.note');
        $event->setStatus($status)->setProcessInstanceId(self::PROCESS_INSTANCE)->setReplyReference($replyReference)->setError($error);
        foreach (['projectKind' => 'project', 'projectId' => self::PROJECT_ID, 'targetKind' => 'merge_request', 'targetId' => '12'] as $property => $value) {
            new \ReflectionProperty(WebhookEvent::class, $property)->setValue($event, $value);
        }
        $this->events->add($event, $attempts);

        return $event;
    }

    /**
     * An acquired job as the runner builds it from the engine's payload.
     *
     * @param array<string, mixed>|null $variables null for the variables of a started instance of $event
     */
    private function job(?WebhookEvent $event, string $topic, ?array $variables = null, int $retries = 3, ?string $agent = self::AGENT): ExternalWorkerJob
    {
        $variables ??= array_filter([
            ProcessStartVariables::EVENT_ID => $event?->getId()->toRfc4122(),
            ProcessStartVariables::ENDPOINT_ID => Uuid::v7()->toRfc4122(),
            ProcessStartVariables::AGENT => $agent,
        ], static fn (mixed $value): bool => null !== $value);

        $list = [];
        foreach ($variables as $name => $value) {
            $list[] = ['name' => $name, 'type' => 'string', 'value' => $value];
        }

        return ExternalWorkerJob::fromApi([
            'id' => 'job-'.bin2hex(random_bytes(4)),
            'processInstanceId' => self::PROCESS_INSTANCE,
            'retries' => $retries,
            'variables' => $list,
        ], $topic);
    }

    /**
     * The rules every outcome obeys: no `fail` with 0 retries, no variables
     * on `complete` and the BPMN error, a message that is a category only
     * and no details; and no log record with a marker string.
     */
    private function assertSafe(ExternalWorkerOutcome $outcome): void
    {
        if (ExternalWorkerOutcome::KIND_FAIL === $outcome->kind) {
            self::assertNotNull($outcome->retries, 'A fail leaves no retry decision to the engine.');
            self::assertGreaterThanOrEqual(1, $outcome->retries, 'A fail never dead-letters the job.');
            self::assertNotNull($outcome->retryTimeout);
            self::assertNotNull(AnswerFailure::tryFrom((string) $outcome->message), 'The fail message is a category.');
        } else {
            self::assertSame([], $outcome->variables, 'complete and bpmnError carry no variables.');
            self::assertNull($outcome->message);
        }
        self::assertNull($outcome->details);

        $reported = json_encode([$outcome->kind, $outcome->variables, $outcome->errorCode, $outcome->retryTimeout, $outcome->message, $outcome->details], \JSON_THROW_ON_ERROR);
        $logged = $this->logger->dump();
        foreach (['QUESTION-MARKER', 'ANSWER-MARKER', self::PAYLOAD_MARKER, self::EXCEPTION_MARKER] as $marker) {
            self::assertStringNotContainsString($marker, $reported);
            self::assertStringNotContainsString($marker, $logged);
        }
    }

    private function assertFail(ExternalWorkerOutcome $outcome, AnswerFailure $failure, string $retryTimeout, int $retries = 3): void
    {
        self::assertSame(ExternalWorkerOutcome::KIND_FAIL, $outcome->kind);
        self::assertSame($failure->value, $outcome->message);
        self::assertSame($retryTimeout, $outcome->retryTimeout);
        self::assertSame($retries, $outcome->retries);
    }

    private function assertComplete(ExternalWorkerOutcome $outcome): void
    {
        self::assertSame(ExternalWorkerOutcome::KIND_COMPLETE, $outcome->kind);
        self::assertSame([], $outcome->variables);
    }

    /** The categories of the log records, in order. */
    private function loggedCategories(): array
    {
        return array_values(array_filter(array_map(
            static fn (array $record): mixed => $record['context']['category'] ?? null,
            $this->logger->records,
        )));
    }
}
