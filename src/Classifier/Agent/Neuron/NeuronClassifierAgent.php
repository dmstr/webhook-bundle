<?php

// file generated with AI assistance: Claude Code - 2026-12-08 10:20:26 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\Classifier\Agent\Neuron;

use Dmstr\NeuronAiBundle\Agent\AgentReferenceResolver;
use Dmstr\NeuronAiBundle\Agent\StaleReferenceException;
use Dmstr\NeuronAiBundle\Chat\AgentChatResult;
use Dmstr\NeuronAiBundle\Chat\AgentRunner;
use Dmstr\NeuronAiBundle\Chat\AgentRunOptions;
use Dmstr\NeuronAiBundle\Chat\ToolArgumentGuard;
use Dmstr\NeuronAiBundle\Entity\AgentVersion;
use Dmstr\Webhook\Classifier\Agent\ClassifierAgentInterface;
use Dmstr\Webhook\Classifier\Agent\ClassifierAgentRequest;
use Dmstr\Webhook\Classifier\Agent\ClassifierAgentResult;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;

/**
 * The classifier agent on dmstr/neuron-ai-bundle (0.3): one stateless turn
 * of the agent's current published version through its headless
 * {@see AgentRunner}, nothing stored. Loadable only with neuron-ai-bundle
 * installed; besides the answer agent it is the only class of this bundle
 * that references it.
 *
 *  1. The agent is resolved by {@see AgentReferenceResolver::publishedVersion()}:
 *     IRI `/api/agents/<uuid>`, full UUID, then slug. Unknown, malformed,
 *     disabled or unpublished (its 422) → {@see ClassifierAgentResult::unavailable()}.
 *  2. The version runs with the request's user message as the one and only
 *     message, role `user`; no variables, the default language, no
 *     pre-answer rules, no answer gates (`rules: false`, `gates: false`)
 *     and a {@see ToolArgumentGuard} with an empty map, so every tool call
 *     is refused before the tool runs. The answer text and the frame of the
 *     version are never read.
 *  3. Only a schema-validated structured answer counts
 *     ({@see self::fromAnswer()}): the version must have a `responseSchema`,
 *     the run must report no schema errors and a structured answer. Free
 *     text is never read as a route choice.
 *  4. A 422 of the run ({@see UnprocessableEntityHttpException}, e.g.
 *     {@see StaleReferenceException} for a reference of the version that no
 *     longer resolves, a `startSchema` that requires variables, a knowledge
 *     base that is not available) means the version cannot run as
 *     configured, which no retry changes → {@see ClassifierAgentResult::unavailable()}.
 *     Any other throwable of resolver or run (database, provider, MCP,
 *     network) → {@see ClassifierAgentResult::failed()}, retried by the
 *     worker.
 *
 * The answer schema of a classifier agent version must produce exactly this
 * object (recommended `responseSchema`):
 *
 *     {
 *       "type": "object",
 *       "properties": {"route": {"type": ["string", "null"], "minLength": 1}},
 *       "required": ["route"],
 *       "additionalProperties": false
 *     }
 *
 * `{"route": "<name>"}` chooses the route of exactly that name (one of the
 * names listed in the user message); `{"route": null}` chooses no route.
 * Mapping of the structured answer:
 *
 *  - `route` a non-empty string → {@see ClassifierAgentResult::chosen()}
 *    with that string unchanged (the worker accepts it only when it is the
 *    exact name of an active route of the endpoint);
 *  - `route` null → {@see ClassifierAgentResult::noRoute()};
 *  - anything else → {@see ClassifierAgentResult::invalidAnswer()}: a version
 *    without `responseSchema`, schema errors, no structured answer (e.g. a
 *    fallback text), a structured answer that is no object, an object
 *    without `route` or with any other property besides it, `route` an
 *    empty string, a number, a boolean, a list or an object.
 *
 * Never throws. Log records on the channel `webhook` name the outcome, the
 * agent reference and the exception class, never a message, the user
 * message or the answer.
 */
final readonly class NeuronClassifierAgent implements ClassifierAgentInterface
{
    /** The one property of the structured answer. */
    public const string ROUTE_PROPERTY = 'route';

    public function __construct(
        private AgentReferenceResolver $agents,
        private AgentRunner $runner,
        private ?LoggerInterface $webhookLogger = null,
    ) {
    }

    public function classify(ClassifierAgentRequest $request): ClassifierAgentResult
    {
        try {
            $version = $this->agents->publishedVersion($request->agent);
        } catch (UnprocessableEntityHttpException $e) {
            return $this->log(ClassifierAgentResult::unavailable(), $request, $e);
        } catch (\Throwable $e) {
            return $this->log(ClassifierAgentResult::failed(), $request, $e);
        }

        try {
            $chat = $this->runner->runVersion(
                $version,
                [['role' => 'user', 'content' => $request->userMessage]],
                new AgentRunOptions(rules: false, gates: false, toolGuard: new ToolArgumentGuard([], [])),
            );
        } catch (UnprocessableEntityHttpException $e) {
            return $this->log(ClassifierAgentResult::unavailable(), $request, $e);
        } catch (\Throwable $e) {
            return $this->log(ClassifierAgentResult::failed(), $request, $e);
        }

        return $this->log(self::fromAnswer(self::hasResponseSchema($version), $chat->structured, $chat->schemaErrors), $request);
    }

    /**
     * The result for the structured answer of a run, per the mapping in the
     * class comment; pure, no class of neuron-ai-bundle involved.
     *
     * @param bool                      $hasSchema    whether the version has a `responseSchema`
     * @param mixed                     $structured   {@see AgentChatResult::$structured}
     * @param array<string, mixed>|null $schemaErrors {@see AgentChatResult::$schemaErrors}
     */
    public static function fromAnswer(bool $hasSchema, mixed $structured, ?array $schemaErrors): ClassifierAgentResult
    {
        if (!$hasSchema || null !== $schemaErrors || !\is_array($structured)) {
            return ClassifierAgentResult::invalidAnswer();
        }
        if ([self::ROUTE_PROPERTY] !== array_keys($structured)) {
            return ClassifierAgentResult::invalidAnswer();
        }

        $route = $structured[self::ROUTE_PROPERTY];
        if (null === $route) {
            return ClassifierAgentResult::noRoute();
        }

        return \is_string($route) && '' !== $route ? ClassifierAgentResult::chosen($route) : ClassifierAgentResult::invalidAnswer();
    }

    /** Whether the version declares an answer schema (`responseSchema` of its configuration). */
    private static function hasResponseSchema(AgentVersion $version): bool
    {
        return \is_array($version->getConfiguration()['responseSchema'] ?? null);
    }

    private function log(ClassifierAgentResult $result, ClassifierAgentRequest $request, ?\Throwable $e = null): ClassifierAgentResult
    {
        $context = ['outcome' => $result->outcome->value, 'agent' => $request->agent];
        if (null === $e) {
            $this->webhookLogger?->info('Classifier agent: run ended with {outcome}.', $context);
        } else {
            $this->webhookLogger?->warning('Classifier agent: run ended with {outcome} ({exception}).', $context + ['exception' => $e::class]);
        }

        return $result;
    }
}
