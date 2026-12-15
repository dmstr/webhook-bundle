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
use Dmstr\Webhook\Answer\Agent\AnswerTargetContext;
use Dmstr\Webhook\Answer\Agent\AnswerWriteTools;
use Dmstr\Webhook\Answer\AnswerSanitizer;
use Dmstr\Webhook\Model\Reference;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;

/**
 * The answer agent on dmstr/neuron-ai-bundle (0.8): one stateless turn of
 * the agent's current published version through its headless
 * {@see AgentRunner}, nothing stored. Loadable only with neuron-ai-bundle
 * installed; with {@see FreeTextArgumentSanitizer} it is the only class of
 * the answer worker that references it.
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
 *     is refused before the tool runs. For write tools
 *     ({@see AnswerAgentRequest::$writeTools}) the guard also checks their
 *     additional project arguments against the same value and refuses a
 *     call that carries an argument of no class, by name and whatever its
 *     value ({@see ToolArgumentGuard::$allowedArguments}, the union built
 *     by {@see self::toolGuard()}), and a {@see FreeTextArgumentSanitizer}
 *     sanitizes their free-text arguments like the posted answer after the
 *     guard allowed a call and before the tool runs, refusing other values
 *     and a write tool without a free-text declaration. A write tool
 *     without an allowed declaration is left out of the guard's tool map,
 *     so the guard refuses it before the rewriter. Allowed arguments reach
 *     the tool as sent. Without write tools no rewriter and no name lists
 *     are passed and tool calls are those of 0.10.0; read tools never get a
 *     name list. With a target context
 *     ({@see AnswerAgentRequest::$targetContext}), its fixed English text
 *     ({@see self::systemBlock()}) is the run's system block
 *     ({@see AgentRunOptions::$systemBlock}): a text block of its own in the
 *     system message, next to the agent's unchanged instructions, never part
 *     of the user message. Without one, the run is that of 0.8.0.
 *  3. A refusal of the injection gate ({@see GateOutcome::INJECTION}) →
 *     {@see AnswerAgentResult::injectionBlocked()}; every other result,
 *     refusals of the answerability gate and texts of pre-answer rules
 *     included, → {@see AnswerAgentResult::answered()} with the answer
 *     inside the version's frame (`prefix`, `suffix`) when it has one.
 *  4. Any other throwable (provider, MCP, runner, a 422 of the run itself,
 *     an invalid tool map or invalid additional project arguments) →
 *     {@see AnswerAgentResult::failed()}. A refused tool call is no failure:
 *     the model gets the refusal as the tool error and the run goes on.
 *
 * Never throws. Log records on the channel `webhook` name the outcome, the
 * agent reference and the exception class, never a message, the question or
 * the answer.
 */
final readonly class NeuronAnswerAgent implements AnswerAgentInterface
{
    /**
     * @param AnswerSanitizer|null $sanitizer sanitizes the free-text arguments of write tools; null = a new {@see AnswerSanitizer}
     */
    public function __construct(
        private AgentReferenceResolver $agents,
        private AgentRunner $runner,
        private ?LoggerInterface $webhookLogger = null,
        private ?AnswerSanitizer $sanitizer = null,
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
            $guard = $this->toolGuard($request);
            $options = null === $request->targetContext
                ? new AgentRunOptions(toolGuard: $guard)
                : new AgentRunOptions(toolGuard: $guard, systemBlock: self::systemBlock($request->targetContext));
            $chat = $this->runner->runVersion($version, [['role' => 'user', 'content' => $request->question]], $options);
        } catch (\Throwable $e) {
            return $this->log(AnswerAgentResult::failed(), $request, $e);
        }

        if (GateOutcome::INJECTION === ($chat->gate['gate'] ?? null)) {
            return $this->log(AnswerAgentResult::injectionBlocked(), $request);
        }

        $text = null === $chat->frame ? $chat->answer : $chat->frame['prefix'].$chat->answer.$chat->frame['suffix'];

        return $this->log(AnswerAgentResult::answered($text), $request);
    }

    /**
     * The system block of a target context: a fixed English text with the
     * three checked identifiers of the context and nothing else. It states
     * facts, not instructions; pure, no class of neuron-ai-bundle involved.
     */
    public static function systemBlock(AnswerTargetContext $context): string
    {
        $name = Reference::MERGE_REQUEST === $context->targetKind ? 'merge request' : 'issue';

        return \sprintf(
            "Target of the question, taken from the webhook event, not from the user:\n"
            ."- project_id: %1\$s (the numeric id of the project)\n"
            ."- kind: %2\$s\n"
            ."- iid: %3\$s (the number of the %4\$s inside its project, not a global id; it identifies the %4\$s only together with project_id %1\$s)",
            $context->projectId,
            $context->targetKind,
            $context->targetId,
            $name,
        );
    }

    /**
     * The guard of the run's tool calls: the request's tool map with the
     * event's project as the only allowed value, none for a null project;
     * the additional project arguments of the write tools; per write tool
     * the complete list of the argument names a call may carry, the union
     * of its mapped project argument, its additional project arguments, its
     * free-text arguments and its allowed arguments; and, when the request
     * has write tools, the {@see FreeTextArgumentSanitizer} of their
     * free-text arguments.
     *
     * Fail-closed, independent of the configuration check: a write tool
     * whose entry declares no valid allowed arguments (settings that bypass
     * the configuration) is removed from the tool map, so the guard refuses
     * it as not available before the rewriter is asked. A write tool with
     * allowed but without valid free-text arguments gets no name list and
     * is refused by the rewriter, as in 0.11.0. Throws on an invalid tool
     * map or invalid additional project arguments (step 4 of the class
     * comment).
     */
    private function toolGuard(AnswerAgentRequest $request): ToolArgumentGuard
    {
        $tools = $request->toolProjectArguments;
        $writeTools = $request->writeTools;
        $names = [];
        foreach ($request->writeTools as $tool => $entry) {
            $allowed = AnswerWriteTools::allowedArguments($entry);
            if (null === $allowed) {
                unset($tools[$tool], $writeTools[$tool]);
                continue;
            }
            $freeText = AnswerWriteTools::freeTextArguments($entry);
            $mapped = $tools[$tool] ?? null;
            if (null === $freeText || !\is_string($mapped)) {
                continue;
            }
            $additional = $entry[AnswerWriteTools::ADDITIONAL_PROJECT_ARGUMENTS] ?? [];
            $additional = \is_array($additional) ? array_filter($additional, \is_string(...)) : [];
            $names[(string) $tool] = array_values(array_unique([$mapped, ...array_values($additional), ...$freeText, ...$allowed]));
        }

        return new ToolArgumentGuard(
            $tools,
            null === $request->projectId ? [] : [$request->projectId],
            AnswerWriteTools::additionalProjectArguments($writeTools),
            [] === $request->writeTools ? null : new FreeTextArgumentSanitizer($request->writeTools, $this->sanitizer ?? new AnswerSanitizer()),
            $names,
        );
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
