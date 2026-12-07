<?php

// file generated with AI assistance: Claude Code - 2026-12-07 11:56:08 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\Answer\Agent\Neuron;

use Dmstr\NeuronAiBundle\Agent\AgentReferenceResolver;
use Dmstr\NeuronAiBundle\Chat\AgentRunner;
use Dmstr\NeuronAiBundle\Chat\AgentRunOptions;
use Dmstr\NeuronAiBundle\Chat\ToolArgumentGuard;
use Dmstr\NeuronAiBundle\Conversation\Gate\GateOutcome;
use Dmstr\Webhook\Answer\Agent\AnswerAgentInterface;
use Dmstr\Webhook\Answer\Agent\AnswerAgentRequest;
use Dmstr\Webhook\Answer\Agent\AnswerAgentResult;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;

/**
 * The answer agent on dmstr/neuron-ai-bundle (0.3): one stateless turn of
 * the agent's current published version through its headless
 * {@see AgentRunner}, nothing stored. Loadable only with neuron-ai-bundle
 * installed; it is the only class of this bundle that references it.
 *
 *  1. The agent is resolved by {@see AgentReferenceResolver::publishedVersion()}:
 *     IRI `/api/agents/<uuid>`, full UUID, then slug. Unknown, malformed,
 *     disabled or unpublished (its 422) → {@see AnswerAgentResult::unavailable()}.
 *  2. The version runs with the question as the one and only message, role
 *     `user`; no variables, the default language, pre-answer rules and
 *     answer gates on ({@see AgentRunOptions} defaults), and a
 *     {@see ToolArgumentGuard} built from the request's tool map with the
 *     event's project as the only allowed value (none for a null project),
 *     so a call of another project, of an unmapped tool or with an empty map
 *     is refused before the tool runs.
 *  3. A refusal of the injection gate ({@see GateOutcome::INJECTION}) →
 *     {@see AnswerAgentResult::injectionBlocked()}; every other result,
 *     refusals of the answerability gate and texts of pre-answer rules
 *     included, → {@see AnswerAgentResult::answered()} with the answer
 *     inside the version's frame (`prefix`, `suffix`) when it has one.
 *  4. Any other throwable (provider, MCP, runner, a 422 of the run itself,
 *     an invalid tool map) → {@see AnswerAgentResult::failed()}.
 *
 * Never throws. Log records on the channel `webhook` name the outcome, the
 * agent reference and the exception class, never a message, the question or
 * the answer.
 */
final readonly class NeuronAnswerAgent implements AnswerAgentInterface
{
    public function __construct(
        private AgentReferenceResolver $agents,
        private AgentRunner $runner,
        private ?LoggerInterface $webhookLogger = null,
    ) {
    }

    public function run(AnswerAgentRequest $request): AnswerAgentResult
    {
        try {
            $version = $this->agents->publishedVersion($request->agent);
        } catch (UnprocessableEntityHttpException $e) {
            return $this->log(AnswerAgentResult::unavailable(), $request, $e);
        } catch (\Throwable $e) {
            return $this->log(AnswerAgentResult::failed(), $request, $e);
        }

        try {
            $guard = new ToolArgumentGuard($request->toolProjectArguments, null === $request->projectId ? [] : [$request->projectId]);
            $chat = $this->runner->runVersion($version, [['role' => 'user', 'content' => $request->question]], new AgentRunOptions(toolGuard: $guard));
        } catch (\Throwable $e) {
            return $this->log(AnswerAgentResult::failed(), $request, $e);
        }

        if (GateOutcome::INJECTION === ($chat->gate['gate'] ?? null)) {
            return $this->log(AnswerAgentResult::injectionBlocked(), $request);
        }

        $text = null === $chat->frame ? $chat->answer : $chat->frame['prefix'].$chat->answer.$chat->frame['suffix'];

        return $this->log(AnswerAgentResult::answered($text), $request);
    }

    private function log(AnswerAgentResult $result, AnswerAgentRequest $request, ?\Throwable $e = null): AnswerAgentResult
    {
        $context = ['outcome' => $result->outcome->value, 'agent' => $request->agent];
        if (null === $e) {
            $this->webhookLogger?->info('Answer agent: run ended with {outcome}.', $context);
        } else {
            $this->webhookLogger?->warning('Answer agent: run ended with {outcome} ({exception}).', $context + ['exception' => $e::class]);
        }

        return $result;
    }
}
