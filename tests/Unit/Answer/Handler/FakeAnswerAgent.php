<?php

// file generated with AI assistance: Claude Code - 2026-12-07 12:12:16 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\Tests\Unit\Answer\Handler;

use Dmstr\Webhook\Answer\Agent\AnswerAgentInterface;
use Dmstr\Webhook\Answer\Agent\AnswerAgentRequest;
use Dmstr\Webhook\Answer\Agent\AnswerAgentResult;

/**
 * An answer agent that returns {@see self::$result} and records every
 * request; with {@see self::$throw} it breaks the port's contract and
 * throws, to prove the handler does not.
 */
final class FakeAnswerAgent implements AnswerAgentInterface
{
    /** @var list<AnswerAgentRequest> */
    public array $requests = [];

    public ?string $throw = null;

    public function __construct(public AnswerAgentResult $result)
    {
    }

    public function run(AnswerAgentRequest $request): AnswerAgentResult
    {
        $this->requests[] = $request;
        if (null !== $this->throw) {
            throw new \RuntimeException($this->throw);
        }

        return $this->result;
    }
}
