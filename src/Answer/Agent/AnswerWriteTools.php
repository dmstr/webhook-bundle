<?php

// file generated with AI assistance: Claude Code - 2026-12-14 21:14:33 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\Answer\Agent;

/**
 * The write-tool settings of the answer agent
 * (`dmstr_webhook.answer.write_tools`, {@see AnswerAgentRequest::$writeTools}):
 * the shape, its one check and the readers an agent implementation uses.
 * Static helpers only; no type of dmstr/neuron-ai-bundle.
 *
 * Shape: tool name => entry, the tool also named in the tool map
 * ({@see AnswerAgentRequest::$toolProjectArguments}) with its project
 * argument. An entry has
 *  - {@see self::ADDITIONAL_PROJECT_ARGUMENTS} (optional, default empty):
 *    further arguments that name a project (e.g. `target_project_id`); each
 *    must be absent, null or the event's project, like the mapped argument;
 *  - {@see self::FREE_TEXT_ARGUMENTS} (required, may be empty): the
 *    arguments that carry free text (titles, descriptions); a string or a
 *    list of strings, sanitized like the posted answer before the tool runs;
 *    any other value refuses the call.
 * An entry marks the tool as a write tool; a tool only in the tool map is a
 * read tool and is called as in 0.10.0. A write tool whose entry does not
 * declare its free-text arguments never runs.
 *
 *     ['create_issue' => ['additional_project_arguments' => [], 'free_text_arguments' => ['title', 'description']]]
 *
 * The shape as PHPStan types, the one place to change it: `WriteToolEntry`
 * and `WriteToolMap` are the checked setting of a service (an entry may
 * omit {@see self::ADDITIONAL_PROJECT_ARGUMENTS}); `ConfiguredWriteToolEntry`
 * and `ConfiguredWriteToolMap` are the processed bundle configuration,
 * where the config tree has filled in that default.
 *
 * @phpstan-type WriteToolEntry array{additional_project_arguments?: list<string>, free_text_arguments: list<string>}
 * @phpstan-type WriteToolMap array<string, WriteToolEntry>
 * @phpstan-type ConfiguredWriteToolEntry array{additional_project_arguments: list<string>, free_text_arguments: list<string>}
 * @phpstan-type ConfiguredWriteToolMap array<string, ConfiguredWriteToolEntry>
 */
final class AnswerWriteTools
{
    public const string ADDITIONAL_PROJECT_ARGUMENTS = 'additional_project_arguments';
    public const string FREE_TEXT_ARGUMENTS = 'free_text_arguments';

    private function __construct()
    {
    }

    /**
     * Why $writeTools is no valid setting for the tool map
     * $toolProjectArguments, or null when it is: every key is a non-empty
     * tool name of the tool map; every entry is a map with the key
     * {@see self::FREE_TEXT_ARGUMENTS} and at most
     * {@see self::ADDITIONAL_PROJECT_ARGUMENTS} besides; both are lists of
     * non-empty argument names; neither names the tool's mapped project
     * argument, and no argument is in both. The reason names tools and
     * arguments, the names of the configuration, never anything else.
     *
     * @param array<mixed> $writeTools
     * @param array<mixed> $toolProjectArguments
     */
    public static function violation(array $writeTools, array $toolProjectArguments): ?string
    {
        foreach ($writeTools as $tool => $entry) {
            if (!\is_string($tool) || '' === $tool) {
                return 'write tools are keyed by non-empty tool names';
            }
            if (!\array_key_exists($tool, $toolProjectArguments)) {
                return \sprintf('the write tool "%s" is not in tool_project_arguments', $tool);
            }
            if (!\is_array($entry) || !\array_key_exists(self::FREE_TEXT_ARGUMENTS, $entry)) {
                return \sprintf('the write tool "%s" does not declare %s', $tool, self::FREE_TEXT_ARGUMENTS);
            }
            if ([] !== array_diff(array_keys($entry), [self::ADDITIONAL_PROJECT_ARGUMENTS, self::FREE_TEXT_ARGUMENTS])) {
                return \sprintf('the write tool "%s" has keys other than %s and %s', $tool, self::ADDITIONAL_PROJECT_ARGUMENTS, self::FREE_TEXT_ARGUMENTS);
            }
            $additional = $entry[self::ADDITIONAL_PROJECT_ARGUMENTS] ?? [];
            $freeText = $entry[self::FREE_TEXT_ARGUMENTS];
            if (!self::isNameList($additional) || !self::isNameList($freeText)) {
                return \sprintf('%s and %s of the write tool "%s" are lists of non-empty argument names', self::ADDITIONAL_PROJECT_ARGUMENTS, self::FREE_TEXT_ARGUMENTS, $tool);
            }
            $mapped = $toolProjectArguments[$tool];
            if (\in_array($mapped, $additional, true) || \in_array($mapped, $freeText, true)) {
                return \sprintf('the argument "%s" of the write tool "%s" is its project argument in tool_project_arguments', $mapped, $tool);
            }
            $both = array_values(array_intersect($additional, $freeText));
            if ([] !== $both) {
                return \sprintf('the argument "%s" of the write tool "%s" is both an additional project argument and a free-text argument', $both[0], $tool);
            }
        }

        return null;
    }

    /**
     * The additional project arguments per write tool, for a tool argument
     * guard: only the tools that have some, each list as given (an invalid
     * one makes the guard refuse to build, fail-closed).
     *
     * @param array<mixed> $writeTools
     *
     * @return array<string, mixed>
     */
    public static function additionalProjectArguments(array $writeTools): array
    {
        $additional = [];
        foreach ($writeTools as $tool => $entry) {
            $names = \is_array($entry) ? ($entry[self::ADDITIONAL_PROJECT_ARGUMENTS] ?? []) : [];
            if ([] !== $names) {
                $additional[(string) $tool] = $names;
            }
        }

        return $additional;
    }

    /**
     * The declared free-text arguments of one entry, or null when the entry
     * declares none (not a map, no {@see self::FREE_TEXT_ARGUMENTS}, or no
     * list of non-empty names): such a write tool must not run. An empty
     * list is a declaration.
     *
     * @return list<string>|null
     */
    public static function freeTextArguments(mixed $entry): ?array
    {
        if (!\is_array($entry) || !\array_key_exists(self::FREE_TEXT_ARGUMENTS, $entry)) {
            return null;
        }
        $names = $entry[self::FREE_TEXT_ARGUMENTS];

        return self::isNameList($names) ? $names : null;
    }

    /**
     * @phpstan-assert-if-true list<non-empty-string> $names
     */
    private static function isNameList(mixed $names): bool
    {
        if (!\is_array($names) || !array_is_list($names)) {
            return false;
        }
        foreach ($names as $name) {
            if (!\is_string($name) || '' === $name) {
                return false;
            }
        }

        return true;
    }
}
