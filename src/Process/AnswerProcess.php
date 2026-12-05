<?php

// file generated with AI assistance: Claude Code - 2026-12-05 23:27:24 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\Process;

/**
 * The answer process definition the bundle ships as BPMN
 * (`config/bpmn/webhook-answer.bpmn20.xml`): the answer task, an external
 * worker task on {@see self::ANSWER_TOPIC}; an error boundary event on it
 * that catches {@see self::ERROR_CODE}; and the error-answer task, an
 * external worker task on {@see self::ERROR_ANSWER_TOPIC}. A started
 * instance waits at the answer task until a worker of the answer topic
 * completes it.
 *
 * Public names of the bundle: routes start {@see self::PROCESS_DEFINITION_KEY},
 * workers subscribe to the two topics, and a worker of the answer topic that
 * gives up raises a BPMN error with {@see self::ERROR_CODE}. The definition
 * reads no process variable; the note text is never one.
 *
 * Deployed by `webhook:process:deploy`
 * ({@see \Dmstr\Webhook\Command\ProcessDeployCommand}).
 */
final class AnswerProcess
{
    /** The id of the process in the BPMN, the key a route starts. */
    public const string PROCESS_DEFINITION_KEY = 'webhookAnswer';

    /** The file name of the resource, also its name in the engine's deployment. */
    public const string RESOURCE_NAME = 'webhook-answer.bpmn20.xml';

    /** Topic of the answer task (external worker). */
    public const string ANSWER_TOPIC = 'webhook-answer';

    /** Topic of the error-answer task (external worker). */
    public const string ERROR_ANSWER_TOPIC = 'webhook-error-answer';

    /** The BPMN error code the boundary event of the answer task catches. */
    public const string ERROR_CODE = 'WEBHOOK_ANSWER_FAILED';

    private function __construct()
    {
    }

    /** The absolute path of the shipped BPMN resource. */
    public static function resourcePath(): string
    {
        return \dirname(__DIR__, 2).'/config/bpmn/'.self::RESOURCE_NAME;
    }

    /**
     * The BPMN XML of the shipped resource.
     *
     * @throws \RuntimeException when the file cannot be read
     */
    public static function resourceContent(): string
    {
        $path = self::resourcePath();
        $content = is_file($path) && is_readable($path) ? file_get_contents($path) : false;
        if (false === $content || '' === $content) {
            throw new \RuntimeException(\sprintf('The BPMN resource "%s" of the answer process cannot be read.', self::RESOURCE_NAME));
        }

        return $content;
    }
}
