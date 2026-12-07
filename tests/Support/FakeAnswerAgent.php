<?php

// file generated with AI assistance: Claude Code - 2026-12-07 14:20:00 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\Tests\Support;

use Dmstr\Webhook\Answer\Agent\AnswerAgentInterface;
use Dmstr\Webhook\Answer\Agent\AnswerAgentRequest;
use Dmstr\Webhook\Answer\Agent\AnswerAgentResult;

/**
 * Test-only answer agent, the host's own {@see AnswerAgentInterface} in the
 * answer variants of the test kernel (it stands for any implementation a
 * host provides instead of the Neuron agent).
 *
 * Every run is recorded in {@see self::$requests}. It returns the queued
 * results in order ({@see self::queue()}), then {@see self::ANSWER} as the
 * answer. Never throws, as the port requires.
 */
final class FakeAnswerAgent implements AnswerAgentInterface
{
    /** The answer of every run without a queued result. */
    public const string ANSWER = 'Sample answer of the fake agent.';

    /** @var list<AnswerAgentRequest> */
    public array $requests = [];

    /** @var list<AnswerAgentResult> */
    private array $queue = [];

    public function queue(AnswerAgentResult ...$results): self
    {
        array_push($this->queue, ...$results);

        return $this;
    }

    public function run(AnswerAgentRequest $request): AnswerAgentResult
    {
        $this->requests[] = $request;

        return array_shift($this->queue) ?? AnswerAgentResult::answered(self::ANSWER);
    }
}
