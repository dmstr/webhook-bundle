<?php

// file generated with AI assistance: Claude Code - 2026-12-14 21:14:33 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\Tests\Integration\Answer;

use Dmstr\Webhook\Answer\Agent\AnswerAgentInterface;
use Dmstr\Webhook\Answer\Agent\Neuron\NeuronAnswerAgent;
use Dmstr\Webhook\Answer\AnswerHandler;
use Dmstr\Webhook\Tests\Kernel\TestKernel;
use Dmstr\Webhook\Tests\Support\FakeAnswerAgent;
use Dmstr\Webhook\Tests\Support\NeuronAiBundleForm;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * `dmstr_webhook.answer.write_tools` in a booted kernel, without a database:
 * the variant with the host's agent ({@see TestKernel::ENV_ANSWER}) builds
 * its container with write tools set and hands them to {@see AnswerHandler}
 * verbatim, in both forms of dmstr/neuron-ai-bundle; in the form "removed"
 * the package is absent and the container still builds with them, so the
 * setting needs nothing of the package.
 */
final class WriteToolsWiringTest extends KernelTestCase
{
    public function testTheWriteToolsReachTheHandler(): void
    {
        $this->assertTheAnswerVariantHasTheWriteTools();
    }

    #[Group(NeuronAiBundleForm::REMOVED)]
    public function testTheContainerBuildsWithWriteToolsWithoutNeuronAiBundle(): void
    {
        self::assertFalse(NeuronAiBundleForm::installed(), 'Form "removed": dmstr/neuron-ai-bundle must not be installed.');

        $this->assertTheAnswerVariantHasTheWriteTools();
        self::assertFalse(self::getContainer()->has(NeuronAnswerAgent::class));
    }

    private function assertTheAnswerVariantHasTheWriteTools(): void
    {
        self::bootKernel(['environment' => TestKernel::ENV_ANSWER]);
        $container = self::getContainer();

        self::assertInstanceOf(FakeAnswerAgent::class, $container->get(AnswerAgentInterface::class));
        $handler = $container->get(AnswerHandler::class);
        self::assertInstanceOf(AnswerHandler::class, $handler);
        self::assertSame(TestKernel::ANSWER_TOOLS, new \ReflectionProperty($handler, 'toolProjectArguments')->getValue($handler));
        self::assertSame(TestKernel::ANSWER_WRITE_TOOLS, new \ReflectionProperty($handler, 'writeTools')->getValue($handler));
        self::assertArrayHasKey('gitlab-mcp.create_issue', TestKernel::ANSWER_WRITE_TOOLS, 'tool names kept verbatim');
    }
}
