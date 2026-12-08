<?php

// file generated with AI assistance: Claude Code - 2026-12-08 10:00:35 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\Tests\Support;

use Dmstr\Webhook\Classifier\Agent\ClassifierAgentInterface;
use Dmstr\Webhook\Classifier\Agent\ClassifierAgentRequest;
use Dmstr\Webhook\Classifier\Agent\ClassifierAgentResult;

/**
 * Test-only classifier agent, the host's own {@see ClassifierAgentInterface}
 * in the classifier variant of the test kernel (it stands for any
 * implementation a host or the bundle's adapter provides).
 *
 * Every call is counted ({@see self::calls()}) and its request recorded in
 * {@see self::$requests}. It returns the scripted results in order
 * ({@see self::script()}), then {@see ClassifierAgentResult::noRoute()}. A
 * scripted throwable ({@see self::throwNext()}) is thrown instead of a
 * result, although the port must not throw: it proves the classifier
 * guards against it. While {@see self::$onCall} is set, it runs inside
 * every call before the result (e.g. a parallel attempt).
 */
final class FakeClassifierAgent implements ClassifierAgentInterface
{
    /** @var list<ClassifierAgentRequest> */
    public array $requests = [];

    /** @var (\Closure(ClassifierAgentRequest): void)|null */
    public ?\Closure $onCall = null;

    /** @var list<ClassifierAgentResult|\Throwable> */
    private array $script = [];

    public function script(ClassifierAgentResult ...$results): self
    {
        array_push($this->script, ...$results);

        return $this;
    }

    public function throwNext(\Throwable $throwable): self
    {
        $this->script[] = $throwable;

        return $this;
    }

    public function calls(): int
    {
        return \count($this->requests);
    }

    public function reset(): void
    {
        $this->requests = [];
        $this->script = [];
        $this->onCall = null;
    }

    public function classify(ClassifierAgentRequest $request): ClassifierAgentResult
    {
        $this->requests[] = $request;
        if (null !== $this->onCall) {
            ($this->onCall)($request);
        }
        $next = array_shift($this->script) ?? ClassifierAgentResult::noRoute();
        if ($next instanceof \Throwable) {
            throw $next;
        }

        return $next;
    }
}
