<?php

// file generated with AI assistance: Claude Code - 2026-12-08 10:00:35 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\Tests\Unit\Classifier;

use Dmstr\Webhook\Classifier\Agent\ClassifierAgentRequest;
use Dmstr\Webhook\Classifier\Agent\ClassifierAgentResult;
use Dmstr\Webhook\Classifier\ClassificationFailedException;
use Dmstr\Webhook\Classifier\ClassificationOutcome;
use Dmstr\Webhook\Classifier\ClassifierMessageBuilder;
use Dmstr\Webhook\Classifier\ClassifyEvent;
use Dmstr\Webhook\Classifier\ClassifyEventHandler;
use Dmstr\Webhook\Classifier\EventClassifier;
use Dmstr\Webhook\Entity\WebhookEndpoint;
use Dmstr\Webhook\Entity\WebhookEvent;
use Dmstr\Webhook\Model\EndpointMode;
use Dmstr\Webhook\Model\IgnoreReason;
use Dmstr\Webhook\Process\Start\ProcessStartOutcome;
use Dmstr\Webhook\Tests\Support\ClassifierHarness;
use Dmstr\Webhook\Tests\Support\IntakeCase;
use Dmstr\Webhook\Tests\Support\IntakeMatrix;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Uid\Uuid;

/**
 * The state table of the classifier worker without kernel and database
 * ({@see ClassifierHarness}: the real intake, classifier and starter over
 * the in-memory rows, the fake agent and engine): a chosen route of the
 * endpoint routes the event (origin `classifier`) and queues one start,
 * which the real start path turns into `started`; every other answer
 * ignores it with its reason; a failure releases the claim and throws a
 * category only; duplicates, a parallel attempt, an event that is not
 * `classifying` and an endpoint that cannot classify any more never reach
 * the agent twice (or at all).
 */
final class EventClassifierTest extends TestCase
{
    private const string MARKER = 'agent-exception-marker-Vb8Nq2';

    private ClassifierHarness $harness;

    protected function setUp(): void
    {
        $this->harness = new ClassifierHarness($this);
    }

    public function testAnAllowedRouteRoutesTheEventAndTheStartPathStartsIt(): void
    {
        $eventId = $this->harness->classifying('allowed');
        $this->harness->agent->script(ClassifierAgentResult::chosen('questions'));

        self::assertSame(ClassificationOutcome::Routed, $this->harness->classifier->classify($eventId));

        self::assertSame(1, $this->harness->agent->calls());
        $request = $this->harness->agent->requests[0];
        self::assertSame(ClassifierHarness::AGENT, $request->agent);
        self::assertSame(ClassifierHarness::ROUTES, $request->routes);
        $routeId = $this->harness->routeId('allowed', 'questions');
        $row = $this->harness->row($eventId);
        self::assertSame(WebhookEvent::STATUS_ROUTED, $row['status']);
        self::assertSame($routeId, $row['route']);
        self::assertSame(WebhookEvent::ROUTE_ORIGIN_CLASSIFIER, $row['route_origin']);
        self::assertNull($row['reason']);
        // Exactly one start message, as the intake sends it for a rule.
        self::assertSame([$eventId], $this->harness->intake->bus->startEventIds());
        $routed = $this->harness->records(EventClassifier::ROUTED_MESSAGE);
        self::assertCount(1, $routed);
        self::assertSame(['event_id' => $eventId, 'slug' => 'allowed', 'outcome' => 'routed', 'route' => $routeId, 'route_name' => 'questions'], $routed[0]->context);

        // The start itself is unchanged: the routed event starts as any other.
        self::assertSame(0, $this->harness->engine->calls());
        self::assertSame(ProcessStartOutcome::Started, $this->harness->starter->start($eventId));
        $row = $this->harness->row($eventId);
        self::assertSame(WebhookEvent::STATUS_STARTED, $row['status']);
        self::assertSame(WebhookEvent::ROUTE_ORIGIN_CLASSIFIER, $row['route_origin']);
        self::assertSame($routeId, $row['route']);
        self::assertCount(1, $this->harness->engine->starts);
        self::assertSame('process-questions', $this->harness->engine->starts[0]['key']);
        self::assertSame($this->harness->engine->starts[0]['instanceId'], $row['process_instance_id']);
    }

    public function testTheHandlerRunsTheClassifier(): void
    {
        $eventId = $this->harness->classifying('handler');
        $this->harness->agent->script(ClassifierAgentResult::chosen('bugs'));

        new ClassifyEventHandler($this->harness->classifier)(new ClassifyEvent($eventId));

        self::assertSame(1, $this->harness->agent->calls());
        self::assertSame($this->harness->routeId('handler', 'bugs'), $this->harness->row($eventId)['route']);
    }

    /** @return iterable<string, array{ClassifierAgentResult, IgnoreReason}> */
    public static function ignoringAnswers(): iterable
    {
        yield 'no route' => [ClassifierAgentResult::noRoute(), IgnoreReason::ClassifierNoRoute];
        yield 'invalid answer' => [ClassifierAgentResult::invalidAnswer(), IgnoreReason::ClassifierInvalidAnswer];
        yield 'unavailable, no retry' => [ClassifierAgentResult::unavailable(), IgnoreReason::ClassifierUnavailable];
        yield 'unknown name' => [ClassifierAgentResult::chosen('features'), IgnoreReason::ClassifierUnknownRoute];
        yield 'empty name' => [ClassifierAgentResult::chosen(''), IgnoreReason::ClassifierUnknownRoute];
        yield 'name with a space' => [ClassifierAgentResult::chosen(' questions'), IgnoreReason::ClassifierUnknownRoute];
        yield 'name in another case' => [ClassifierAgentResult::chosen('Questions'), IgnoreReason::ClassifierUnknownRoute];
        yield 'inactive route' => [ClassifierAgentResult::chosen('archived'), IgnoreReason::ClassifierUnknownRoute];
        yield 'route of another endpoint' => [ClassifierAgentResult::chosen('foreign'), IgnoreReason::ClassifierUnknownRoute];
    }

    #[DataProvider('ignoringAnswers')]
    public function testEveryOtherAnswerIgnoresTheEventWithItsReason(ClassifierAgentResult $result, IgnoreReason $reason): void
    {
        $eventId = $this->harness->classifying('ignoring');
        $this->harness->intake->store->route($this->harness->endpointOf('ignoring'), 'archived', 'push', active: false);
        $other = $this->harness->endpoint('other');
        $this->harness->intake->store->route($other, 'foreign', 'push');
        $this->harness->agent->script($result);

        self::assertSame(ClassificationOutcome::Ignored, $this->harness->classifier->classify($eventId));

        self::assertSame(1, $this->harness->agent->calls());
        // Only the active routes of this endpoint are selectable.
        self::assertSame(ClassifierHarness::ROUTES, $this->harness->agent->requests[0]->routes);
        $row = $this->harness->row($eventId);
        self::assertSame(WebhookEvent::STATUS_IGNORED, $row['status']);
        self::assertSame($reason->value, $row['reason']);
        self::assertNull($row['route'] ?? null);
        self::assertNull($row['route_origin'] ?? null);
        self::assertNotNull($row['classify_claimed_at'], 'the claim stays as a trace');
        self::assertSame([], $this->harness->intake->bus->startEventIds());
        $ignored = $this->harness->records(EventClassifier::IGNORED_MESSAGE);
        self::assertCount(1, $ignored);
        self::assertSame(['event_id' => $eventId, 'slug' => 'ignoring', 'outcome' => 'ignored', 'reason' => $reason->value], $ignored[0]->context);

        // A retry or a second message changes nothing and calls nothing.
        self::assertSame(ClassificationOutcome::NothingToDo, $this->harness->classifier->classify($eventId));
        self::assertSame(1, $this->harness->agent->calls());
    }

    public function testAFailureReleasesTheClaimAndThrowsItsCategoryOnly(): void
    {
        $eventId = $this->harness->classifying('failed');
        $this->harness->agent->script(ClassifierAgentResult::failed(), ClassifierAgentResult::chosen('bugs'));

        $failure = $this->classifyFailing($eventId);

        self::assertSame(ClassificationFailedException::AGENT_FAILED, $failure->category);
        self::assertSame('Classification failed: agent_failed.', $failure->getMessage());
        self::assertNull($failure->getPrevious());
        $row = $this->harness->row($eventId);
        self::assertSame(WebhookEvent::STATUS_CLASSIFYING, $row['status']);
        self::assertNull($row['classify_claimed_at'], 'released, so the retry claims at once');
        $failed = $this->harness->records(EventClassifier::FAILED_MESSAGE);
        self::assertCount(1, $failed);
        self::assertSame(['event_id' => $eventId, 'slug' => 'failed', 'category' => ClassificationFailedException::AGENT_FAILED, 'exception_class' => ClassificationFailedException::class], $failed[0]->context);

        // The retry, at the same time: claims at once and routes.
        self::assertSame(ClassificationOutcome::Routed, $this->harness->classifier->classify($eventId));
        self::assertSame(2, $this->harness->agent->calls());
        self::assertSame(WebhookEvent::STATUS_ROUTED, $this->harness->row($eventId)['status']);
    }

    public function testAThrowingAgentCountsAsAFailureWithoutItsMessage(): void
    {
        $eventId = $this->harness->classifying('throwing');
        $this->harness->agent->throwNext(new \RuntimeException(self::MARKER));

        $failure = $this->classifyFailing($eventId);

        self::assertSame(ClassificationFailedException::AGENT_FAILED, $failure->category);
        self::assertNull($failure->getPrevious());
        self::assertStringNotContainsString(self::MARKER, $failure->getMessage());
        self::assertNull($this->harness->row($eventId)['classify_claimed_at']);
        $threw = $this->harness->records(EventClassifier::AGENT_THREW_MESSAGE);
        self::assertCount(1, $threw);
        self::assertSame(\RuntimeException::class, $threw[0]->context['exception_class']);
        self::assertStringNotContainsString(self::MARKER, $this->harness->logText());
    }

    public function testADuplicateMessageCallsTheAgentOnce(): void
    {
        $eventId = $this->harness->classifying('duplicate');
        $this->harness->agent->script(ClassifierAgentResult::chosen('bugs'), ClassifierAgentResult::chosen('questions'));

        self::assertSame(ClassificationOutcome::Routed, $this->harness->classifier->classify($eventId));
        self::assertSame(ClassificationOutcome::NothingToDo, $this->harness->classifier->classify($eventId));
        new ClassifyEventHandler($this->harness->classifier)(new ClassifyEvent($eventId));

        self::assertSame(1, $this->harness->agent->calls());
        self::assertSame($this->harness->routeId('duplicate', 'bugs'), $this->harness->row($eventId)['route']);
        self::assertSame([$eventId], $this->harness->intake->bus->startEventIds(), 'one start message');
    }

    public function testAParallelAttemptWhileTheClaimIsHeldMakesNoSecondCall(): void
    {
        $eventId = $this->harness->classifying('parallel');
        $this->harness->agent->script(ClassifierAgentResult::chosen('bugs'));
        $parallel = [];
        $this->harness->agent->onCall = function () use ($eventId, &$parallel): void {
            // A re-dispatched message of the catch-up, handled by another
            // worker while this attempt holds the claim.
            $parallel[] = $this->harness->classifier->classify($eventId);
        };

        self::assertSame(ClassificationOutcome::Routed, $this->harness->classifier->classify($eventId));

        self::assertSame([ClassificationOutcome::ClaimLost], $parallel);
        self::assertSame(1, $this->harness->agent->calls());
        self::assertCount(1, $this->harness->records(EventClassifier::CLAIM_LOST_MESSAGE));
        self::assertSame(WebhookEvent::STATUS_ROUTED, $this->harness->row($eventId)['status']);
    }

    public function testAnEventThatIsNotClassifyingIsNothingToDo(): void
    {
        $endpoint = $this->harness->endpoint('rule');
        $this->harness->intake->store->route($endpoint, 'notes', 'note');
        $outcome = $this->harness->intake->receive('rule', IntakeCase::headers(), IntakeMatrix::note());
        $routed = $outcome->events[0]->eventId;
        self::assertNotNull($routed);
        self::assertSame(WebhookEvent::STATUS_ROUTED, $this->harness->row($routed->toRfc4122())['status']);
        $writes = \count($this->harness->intake->store->writes);

        self::assertSame(ClassificationOutcome::NothingToDo, $this->harness->classifier->classify($routed));
        self::assertSame(ClassificationOutcome::NothingToDo, $this->harness->classifier->classify(Uuid::v7()));
        self::assertSame(ClassificationOutcome::NothingToDo, $this->harness->classifier->classify('not-a-uuid'));

        self::assertSame(0, $this->harness->agent->calls());
        self::assertCount($writes, $this->harness->intake->store->writes);
        self::assertSame(WebhookEvent::ROUTE_ORIGIN_RULE, $this->harness->row($routed->toRfc4122())['route_origin']);
    }

    /** @return iterable<string, array{\Closure(WebhookEndpoint): void}> */
    public static function endpointsThatCannotClassify(): iterable
    {
        yield 'agent removed' => [static fn (WebhookEndpoint $endpoint): WebhookEndpoint => $endpoint->setClassifierAgent(null)];
        yield 'agent blank' => [static fn (WebhookEndpoint $endpoint): WebhookEndpoint => $endpoint->setClassifierAgent('   ')];
        yield 'endpoint inactive' => [static fn (WebhookEndpoint $endpoint): WebhookEndpoint => $endpoint->setActive(false)];
        yield 'mode handler' => [static fn (WebhookEndpoint $endpoint): WebhookEndpoint => $endpoint->setMode(EndpointMode::Handler->value)];
    }

    /** @param \Closure(WebhookEndpoint): void $change */
    #[DataProvider('endpointsThatCannotClassify')]
    public function testAnEndpointThatCannotClassifyAnyMoreIgnoresWithoutCall(\Closure $change): void
    {
        $eventId = $this->harness->classifying('changed');
        $change($this->harness->endpointOf('changed'));

        self::assertSame(ClassificationOutcome::Ignored, $this->harness->classifier->classify($eventId));

        self::assertSame(0, $this->harness->agent->calls());
        $row = $this->harness->row($eventId);
        self::assertSame(WebhookEvent::STATUS_IGNORED, $row['status']);
        self::assertSame(IgnoreReason::ClassifierUnavailable->value, $row['reason']);
    }

    public function testWithoutAnActiveRouteTheEventIsIgnoredWithoutCall(): void
    {
        $eventId = $this->harness->classifying('no-routes');
        foreach ($this->harness->intake->store->routes as $route) {
            $route->setActive(false);
        }

        self::assertSame(ClassificationOutcome::Ignored, $this->harness->classifier->classify($eventId));

        self::assertSame(0, $this->harness->agent->calls());
        self::assertSame(IgnoreReason::ClassifierNoRoute->value, $this->harness->row($eventId)['reason']);
    }

    public function testTheMessageOfAnEventWithoutNoteTextHoldsMetadataAndAttributesOnly(): void
    {
        $eventId = $this->harness->classifying('metadata');

        $this->harness->classifier->classify($eventId);

        $request = $this->harness->agent->requests[0];
        self::assertInstanceOf(ClassifierAgentRequest::class, $request);
        self::assertStringContainsString('- source type: "test_context"', $request->userMessage);
        self::assertStringContainsString('- event type: "note"', $request->userMessage);
        self::assertStringContainsString('- "noteable_type": "Issue"', $request->userMessage);
        self::assertStringContainsString('- "project_id": 7', $request->userMessage);
        self::assertStringContainsString("Routes:\n- \"bugs\"\n- \"questions\"", $request->userMessage);
        // The context adapter has no note text capability: no fenced part,
        // and nothing of the payload.
        self::assertStringNotContainsString('UNTRUSTED NOTE TEXT', $request->userMessage);
        self::assertStringNotContainsString('payload-must-not-be-logged', $request->userMessage);
        self::assertStringNotContainsString('payload-must-not-be-logged', $this->harness->logText());
        // Attribute values reach the agent only, no log line.
        self::assertStringNotContainsString('"Issue"', $this->harness->logText());
    }

    public function testTheLeaseMustBePositive(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new EventClassifier(
            $this->harness->intake->entityManager,
            $this->harness->intake->events,
            $this->harness->router,
            $this->harness->adapters,
            $this->harness->agent,
            new ClassifierMessageBuilder(),
            $this->harness->intake->bus,
            $this->harness->logger,
            claimLease: 0,
        );
    }

    private function classifyFailing(string $eventId): ClassificationFailedException
    {
        try {
            $this->harness->classifier->classify($eventId);
        } catch (ClassificationFailedException $failure) {
            return $failure;
        }
        self::fail('No ClassificationFailedException.');
    }
}
