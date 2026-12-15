<?php

// file generated with AI assistance: Claude Code - 2026-12-14 21:14:33 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\Answer\Agent\Neuron;

use Dmstr\NeuronAiBundle\Chat\ToolInputRefused;
use Dmstr\NeuronAiBundle\Chat\ToolInputRewriter;
use Dmstr\Webhook\Answer\Agent\AnswerAgentRequest;
use Dmstr\Webhook\Answer\Agent\AnswerWriteTools;
use Dmstr\Webhook\Answer\AnswerSanitizer;

/**
 * The input rewriter of the answer agent's tool calls (dmstr/neuron-ai-bundle
 * 0.8, {@see ToolInputRewriter}), built per run by {@see NeuronAnswerAgent}
 * from {@see AnswerAgentRequest::$writeTools}: the free-text arguments of a
 * write tool reach the tool only sanitized exactly like the posted answer
 * ({@see AnswerSanitizer::sanitize()}), because the target system executes
 * quick actions and mentions in titles and descriptions too.
 *
 *  - A tool without a write-tool entry (a read tool): the inputs unchanged.
 *  - A write tool whose entry declares no free-text arguments (possible only
 *    when the settings bypass the configuration): refused.
 *  - A write tool: every declared free-text argument that is present and
 *    not null is sanitized when it is a string, element by element (same
 *    length, same order) when it is a list of strings; any other value (int,
 *    float, bool, a map, a nested list, a list with a non-string element)
 *    refuses the call. Every other argument, and the key set, stay as they
 *    are; an empty declaration changes nothing.
 *
 * It only ever sees calls the tool argument guard allowed: since 0.12.0 the
 * guard refuses, before this rewriter, a call of a write tool that carries
 * an argument outside the union of its project, additional project,
 * free-text and allowed arguments, and a write tool without an allowed
 * declaration altogether. The other arguments it leaves alone are
 * therefore project arguments, checked by the guard, and allowed
 * arguments, which reach the tool unsanitized by design.
 *
 * A refusal is a {@see ToolInputRefused} whose message names the tool and
 * the argument, never a value; the bundle returns it to the model as the
 * tool error, and the tool does not run. The sanitizer's result is always a
 * string and idempotent, so a rewrite keeps every type the bundle checks.
 * Loadable only with neuron-ai-bundle installed, like {@see NeuronAnswerAgent}.
 */
final readonly class FreeTextArgumentSanitizer implements ToolInputRewriter
{
    /**
     * @param array<mixed> $writeTools the run's write tools, {@see AnswerAgentRequest::$writeTools}
     */
    public function __construct(
        private array $writeTools,
        private AnswerSanitizer $sanitizer,
    ) {
    }

    public function rewrite(string $tool, array $inputs): array
    {
        if (!\array_key_exists($tool, $this->writeTools)) {
            return $inputs;
        }

        $names = AnswerWriteTools::freeTextArguments($this->writeTools[$tool]);
        if (null === $names) {
            throw new ToolInputRefused(\sprintf('Tool "%s" is refused: its free-text arguments are not declared.', $tool));
        }

        foreach ($names as $name) {
            if (!\array_key_exists($name, $inputs) || null === $inputs[$name]) {
                continue;
            }
            $inputs[$name] = $this->sanitized($tool, $name, $inputs[$name]);
        }

        return $inputs;
    }

    /**
     * @return string|list<string>
     *
     * @throws ToolInputRefused for a value that is neither a string nor a list of strings
     */
    private function sanitized(string $tool, string $name, mixed $value): string|array
    {
        if (\is_string($value)) {
            return $this->sanitizer->sanitize($value);
        }
        if (\is_array($value) && array_is_list($value)) {
            $sanitized = [];
            foreach ($value as $element) {
                if (!\is_string($element)) {
                    throw self::refused($tool, $name);
                }
                $sanitized[] = $this->sanitizer->sanitize($element);
            }

            return $sanitized;
        }

        throw self::refused($tool, $name);
    }

    private static function refused(string $tool, string $name): ToolInputRefused
    {
        return new ToolInputRefused(\sprintf('Tool "%s" is refused: the free-text argument "%s" must be a string or a list of strings.', $tool, $name));
    }
}
