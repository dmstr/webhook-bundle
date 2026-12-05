<?php

// file generated with AI assistance: Claude Code - 2026-12-05 23:27:24 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\Tests\Unit\Process;

use Dmstr\Webhook\Process\AnswerProcess;
use PHPUnit\Framework\TestCase;

/**
 * The shipped BPMN of the answer process, read as XML (no engine): well
 * formed, one executable process whose id is the key constant, the answer
 * and the error-answer task as external worker tasks on the topic
 * constants, an error boundary event on the answer task that catches the
 * error code constant and leads to the error-answer task, every flow between
 * existing elements, no id twice, and no expression (the definition reads
 * no process variable). Whether Flowable 8 accepts it is proven only by a
 * deployment to a real engine.
 */
final class AnswerProcessTest extends TestCase
{
    private const string BPMN = 'http://www.omg.org/spec/BPMN/20100524/MODEL';
    private const string FLOWABLE = 'http://flowable.org/bpmn';

    public function testTheResourceIsTheShippedFile(): void
    {
        self::assertSame(AnswerProcess::RESOURCE_NAME, basename(AnswerProcess::resourcePath()));
        self::assertStringEndsWith('.bpmn20.xml', AnswerProcess::RESOURCE_NAME);
        self::assertFileIsReadable(AnswerProcess::resourcePath());
        self::assertSame(file_get_contents(AnswerProcess::resourcePath()), AnswerProcess::resourceContent());
    }

    public function testTheProcessIsExecutableUnderTheKey(): void
    {
        $xpath = self::xpath();

        $processes = $xpath->query('/b:definitions/b:process');
        self::assertNotFalse($processes);
        self::assertSame(1, $processes->length);
        $process = $processes->item(0);
        self::assertInstanceOf(\DOMElement::class, $process);
        self::assertSame(AnswerProcess::PROCESS_DEFINITION_KEY, $process->getAttribute('id'));
        self::assertSame('true', $process->getAttribute('isExecutable'));
        self::assertSame(1, self::countElements($xpath, '/b:definitions/b:process/b:startEvent'));
        self::assertSame(2, self::countElements($xpath, '/b:definitions/b:process/b:endEvent'));
    }

    public function testTheTasksAreExternalWorkerTasksOnTheTopics(): void
    {
        $xpath = self::xpath();

        $tasks = [];
        foreach (self::elements($xpath, '//b:serviceTask') as $task) {
            self::assertSame('external-worker', $task->getAttributeNS(self::FLOWABLE, 'type'), $task->getAttribute('id'));
            $tasks[$task->getAttributeNS(self::FLOWABLE, 'topic')] = $task->getAttribute('id');
        }
        ksort($tasks);

        self::assertSame([AnswerProcess::ANSWER_TOPIC, AnswerProcess::ERROR_ANSWER_TOPIC], array_keys($tasks));
        // No task of another kind that a worker would not serve.
        self::assertSame(0, self::countElements($xpath, '//b:userTask | //b:scriptTask | //b:sendTask | //b:receiveTask | //b:task | //b:manualTask | //b:businessRuleTask'));
    }

    public function testTheErrorBoundaryEventOfTheAnswerTaskLeadsToTheErrorAnswer(): void
    {
        $xpath = self::xpath();
        $answer = self::task($xpath, AnswerProcess::ANSWER_TOPIC);
        $errorAnswer = self::task($xpath, AnswerProcess::ERROR_ANSWER_TOPIC);

        $boundaries = self::elements($xpath, '//b:boundaryEvent');
        self::assertCount(1, $boundaries);
        $boundary = $boundaries[0];
        self::assertSame($answer, $boundary->getAttribute('attachedToRef'));

        $definitions = self::elements($xpath, '//b:boundaryEvent/b:errorEventDefinition');
        self::assertCount(1, $definitions);
        $errorRef = $definitions[0]->getAttribute('errorRef');
        $errors = self::elements($xpath, \sprintf('/b:definitions/b:error[@id="%s"]', $errorRef));
        self::assertCount(1, $errors, 'The boundary event references a declared error.');
        self::assertSame(AnswerProcess::ERROR_CODE, $errors[0]->getAttribute('errorCode'));

        self::assertSame([$errorAnswer], self::targetsOf($xpath, $boundary->getAttribute('id')));
        // Completed: answer -> end; error answer -> end.
        foreach ([$answer, $errorAnswer] as $task) {
            $targets = self::targetsOf($xpath, $task);
            self::assertCount(1, $targets, $task);
            self::assertSame(1, self::countElements($xpath, \sprintf('//b:endEvent[@id="%s"]', $targets[0])), $task);
        }
        $start = self::elements($xpath, '//b:startEvent')[0]->getAttribute('id');
        self::assertSame([$answer], self::targetsOf($xpath, $start));
    }

    public function testEveryIdIsUniqueAndEveryFlowConnectsElements(): void
    {
        $xpath = self::xpath();

        $ids = [];
        $nodes = $xpath->query('//@id');
        self::assertNotFalse($nodes);
        foreach ($nodes as $node) {
            $ids[] = (string) $node->nodeValue;
        }
        self::assertNotSame([], $ids);
        self::assertSame(array_unique($ids), $ids, 'An id is used twice.');

        $flows = self::elements($xpath, '//b:sequenceFlow');
        self::assertNotSame([], $flows);
        foreach ($flows as $flow) {
            self::assertContains($flow->getAttribute('sourceRef'), $ids, $flow->getAttribute('id'));
            self::assertContains($flow->getAttribute('targetRef'), $ids, $flow->getAttribute('id'));
        }
    }

    public function testTheDefinitionReadsNoProcessVariable(): void
    {
        $content = AnswerProcess::resourceContent();

        self::assertStringNotContainsString('${', $content);
        self::assertStringNotContainsString('#{', $content);
        self::assertSame(0, self::countElements(self::xpath(), '//b:conditionExpression | //b:dataObject | //b:property | //b:ioSpecification'));
    }

    private static function xpath(): \DOMXPath
    {
        $document = new \DOMDocument();
        $previous = libxml_use_internal_errors(true);
        try {
            $loaded = $document->loadXML(AnswerProcess::resourceContent(), \LIBXML_NONET);
            $errors = array_map(static fn (\LibXMLError $error): string => trim($error->message), libxml_get_errors());
            libxml_clear_errors();
        } finally {
            libxml_use_internal_errors($previous);
        }
        self::assertTrue($loaded, implode('; ', $errors));
        self::assertSame([], $errors);
        self::assertSame(self::BPMN, $document->documentElement?->namespaceURI);

        $xpath = new \DOMXPath($document);
        $xpath->registerNamespace('b', self::BPMN);

        return $xpath;
    }

    /**
     * @return list<\DOMElement>
     */
    private static function elements(\DOMXPath $xpath, string $expression): array
    {
        $nodes = $xpath->query($expression);
        self::assertNotFalse($nodes, $expression);
        $elements = [];
        foreach ($nodes as $node) {
            self::assertInstanceOf(\DOMElement::class, $node);
            $elements[] = $node;
        }

        return $elements;
    }

    private static function countElements(\DOMXPath $xpath, string $expression): int
    {
        return \count(self::elements($xpath, $expression));
    }

    /** The id of the service task on $topic. */
    private static function task(\DOMXPath $xpath, string $topic): string
    {
        $tasks = array_values(array_filter(
            self::elements($xpath, '//b:serviceTask'),
            static fn (\DOMElement $task): bool => $topic === $task->getAttributeNS(self::FLOWABLE, 'topic'),
        ));
        self::assertCount(1, $tasks, $topic);

        return $tasks[0]->getAttribute('id');
    }

    /**
     * The targets of the sequence flows leaving $id.
     *
     * @return list<string>
     */
    private static function targetsOf(\DOMXPath $xpath, string $id): array
    {
        return array_map(
            static fn (\DOMElement $flow): string => $flow->getAttribute('targetRef'),
            self::elements($xpath, \sprintf('//b:sequenceFlow[@sourceRef="%s"]', $id)),
        );
    }
}
