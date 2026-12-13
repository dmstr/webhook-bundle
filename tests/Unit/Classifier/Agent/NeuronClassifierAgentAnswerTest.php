<?php

// file generated with AI assistance: Claude Code - 2026-12-08 10:20:26 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\Tests\Unit\Classifier\Agent;

use Dmstr\Webhook\Classifier\Agent\ClassifierAgentOutcome;
use Dmstr\Webhook\Classifier\Agent\Neuron\NeuronClassifierAgent;
use Dmstr\Webhook\Tests\Support\NeuronAiBundleForm;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * The mapping of the structured answer of the Neuron classifier agent
 * ({@see NeuronClassifierAgent::fromAnswer()}), pure, in both forms of the test run:
 * only a schema-validated object with exactly the property `route` counts,
 * a non-empty string chooses that route unchanged, null chooses none, and
 * everything else is an invalid answer.
 */
final class NeuronClassifierAgentAnswerTest extends TestCase
{
    /** @return iterable<string, array{bool, mixed, array<string, mixed>|null, ClassifierAgentOutcome, string|null}> */
    public static function answers(): iterable
    {
        yield 'route name' => [true, ['route' => 'deploy'], null, ClassifierAgentOutcome::Chosen, 'deploy'];
        yield 'route name kept verbatim' => [true, ['route' => ' Deploy '], null, ClassifierAgentOutcome::Chosen, ' Deploy '];
        yield 'route name not among the routes (the worker checks it)' => [true, ['route' => 'unknown'], null, ClassifierAgentOutcome::Chosen, 'unknown'];
        yield 'null' => [true, ['route' => null], null, ClassifierAgentOutcome::NoRoute, null];
        yield 'empty string' => [true, ['route' => ''], null, ClassifierAgentOutcome::InvalidAnswer, null];
        yield 'missing key' => [true, ['name' => 'deploy'], null, ClassifierAgentOutcome::InvalidAnswer, null];
        yield 'empty object' => [true, [], null, ClassifierAgentOutcome::InvalidAnswer, null];
        yield 'another property besides route' => [true, ['route' => 'deploy', 'reason' => 'x'], null, ClassifierAgentOutcome::InvalidAnswer, null];
        yield 'two routes' => [true, ['route' => 'deploy', 'routes' => ['deploy', 'review']], null, ClassifierAgentOutcome::InvalidAnswer, null];
        yield 'integer' => [true, ['route' => 1], null, ClassifierAgentOutcome::InvalidAnswer, null];
        yield 'float' => [true, ['route' => 1.5], null, ClassifierAgentOutcome::InvalidAnswer, null];
        yield 'boolean' => [true, ['route' => false], null, ClassifierAgentOutcome::InvalidAnswer, null];
        yield 'list of routes' => [true, ['route' => ['deploy']], null, ClassifierAgentOutcome::InvalidAnswer, null];
        yield 'object' => [true, ['route' => ['name' => 'deploy']], null, ClassifierAgentOutcome::InvalidAnswer, null];
        yield 'list instead of an object' => [true, ['deploy'], null, ClassifierAgentOutcome::InvalidAnswer, null];
        yield 'string instead of an object' => [true, 'deploy', null, ClassifierAgentOutcome::InvalidAnswer, null];
        yield 'number instead of an object' => [true, 42, null, ClassifierAgentOutcome::InvalidAnswer, null];
        yield 'no structured answer' => [true, null, null, ClassifierAgentOutcome::InvalidAnswer, null];
        yield 'schema errors' => [true, null, ['/route' => ['type mismatch']], ClassifierAgentOutcome::InvalidAnswer, null];
        yield 'schema errors with a structured answer' => [true, ['route' => 'deploy'], ['/' => ['error']], ClassifierAgentOutcome::InvalidAnswer, null];
        yield 'invalid json' => [true, null, ['invalid_json' => 'Syntax error'], ClassifierAgentOutcome::InvalidAnswer, null];
        yield 'no answer schema' => [false, ['route' => 'deploy'], null, ClassifierAgentOutcome::InvalidAnswer, null];
        yield 'no answer schema, null route' => [false, ['route' => null], null, ClassifierAgentOutcome::InvalidAnswer, null];
    }

    /** @param array<string, mixed>|null $schemaErrors */
    #[DataProvider('answers')]
    public function testTheStructuredAnswerIsMapped(bool $hasSchema, mixed $structured, ?array $schemaErrors, ClassifierAgentOutcome $outcome, ?string $routeName): void
    {
        $result = NeuronClassifierAgent::fromAnswer($hasSchema, $structured, $schemaErrors);

        self::assertSame($outcome, $result->outcome);
        self::assertSame($routeName, $result->routeName);
    }

    public function testTheRouteProperty(): void
    {
        self::assertSame('route', NeuronClassifierAgent::ROUTE_PROPERTY);
    }

    /** Form "removed" of the test run: the package is not installed. */
    #[Group(NeuronAiBundleForm::REMOVED)]
    public function testTheAdapterLoadsWithoutNeuronAiBundle(): void
    {
        // The class declaration names classes of the package only as types,
        // which PHP does not load; the mapping above ran without them.
        self::assertFalse(NeuronAiBundleForm::installed());
        self::assertFalse(class_exists('Dmstr\\NeuronAiBundle\\Chat\\AgentRunner'));
        self::assertTrue(class_exists(NeuronClassifierAgent::class));
    }
}
