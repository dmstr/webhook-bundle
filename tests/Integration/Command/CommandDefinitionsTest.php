<?php

// file generated with AI assistance: Claude Code - 2026-11-30 21:46:11 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\Tests\Integration\Command;

use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Kernel, no database: every `webhook:*` command built through the
 * kernel's console application, with its definition merged with the
 * application's global options (`--env`/`-e`, `--help`/`-h`, …). A
 * colliding option name or shortcut fails here as it fails at run time
 * ("An option with shortcut "e" already exists."), which a command tested
 * in isolation never shows.
 */
final class CommandDefinitionsTest extends KernelTestCase
{
    private const array COMMANDS = [
        'webhook:deliver',
        'webhook:endpoint:create',
        'webhook:endpoint:delete',
        'webhook:endpoint:list',
        'webhook:endpoint:show',
        'webhook:endpoint:update',
        'webhook:event:list',
        'webhook:event:payload',
        'webhook:event:prune',
        'webhook:event:show',
        'webhook:process:catch-up',
        'webhook:process:deploy',
        'webhook:route:create',
        'webhook:route:delete',
        'webhook:route:list',
        'webhook:route:show',
        'webhook:route:update',
    ];

    public function testEveryWebhookCommandMergesWithTheApplicationDefinition(): void
    {
        $application = new Application(self::bootKernel());
        $global = $application->getDefinition();
        // The guard is only meaningful while the kernel application has -e.
        self::assertSame('env', $global->getOptionForShortcut('e')->getName());

        $names = array_keys($application->all('webhook'));
        sort($names);
        self::assertSame(self::COMMANDS, $names);

        foreach (self::COMMANDS as $name) {
            $command = $application->find($name);
            $command->mergeApplicationDefinition();
            $definition = $command->getDefinition();
            foreach ($global->getOptions() as $option) {
                self::assertTrue($definition->hasOption($option->getName()), $name.' lacks --'.$option->getName());
            }
            foreach ($definition->getOptions() as $option) {
                $shortcut = $option->getShortcut();
                if (null === $shortcut || $global->hasOption($option->getName())) {
                    continue;
                }
                foreach (explode('|', $shortcut) as $letter) {
                    self::assertFalse($global->hasShortcut($letter), \sprintf('%s: -%s of --%s collides with a global option.', $name, $letter, $option->getName()));
                }
            }
        }
    }

    public function testEndpointOptionOfTheEventListIsLongOnly(): void
    {
        $command = new Application(self::bootKernel())->find('webhook:event:list');
        $command->mergeApplicationDefinition();

        self::assertNull($command->getDefinition()->getOption('endpoint')->getShortcut());
        self::assertSame('env', $command->getDefinition()->getOptionForShortcut('e')->getName());
    }

    public function testTheOptionsOfTheCatchUpCommand(): void
    {
        $command = new Application(self::bootKernel())->find('webhook:process:catch-up');
        $command->mergeApplicationDefinition();
        $definition = $command->getDefinition();

        self::assertSame('l', $definition->getOption('limit')->getShortcut());
        self::assertSame('100', $definition->getOption('limit')->getDefault());
        self::assertFalse($definition->getOption('dry-run')->acceptValue());
        self::assertNull($definition->getOption('dry-run')->getShortcut());
    }

    public function testTheClassifierOptionsOfTheEndpointWriteCommandsAreLongOnly(): void
    {
        $application = new Application(self::bootKernel());

        foreach (['webhook:endpoint:create', 'webhook:endpoint:update'] as $name) {
            $command = $application->find($name);
            $command->mergeApplicationDefinition();
            foreach (['classifier-agent', 'classifier-rate-limit'] as $option) {
                $definition = $command->getDefinition()->getOption($option);
                self::assertTrue($definition->isValueRequired(), $name.' --'.$option);
                self::assertNull($definition->getShortcut(), $name.' --'.$option);
                self::assertNull($definition->getDefault(), $name.' --'.$option);
            }
        }
    }

    public function testTheOptionsOfThePruneCommand(): void
    {
        $command = new Application(self::bootKernel())->find('webhook:event:prune');
        $command->mergeApplicationDefinition();
        $definition = $command->getDefinition();

        self::assertTrue($definition->getOption('days')->isValueRequired());
        self::assertNull($definition->getOption('days')->getDefault());
        foreach (['days', 'dry-run', 'async'] as $option) {
            self::assertNull($definition->getOption($option)->getShortcut(), $option);
        }
        self::assertFalse($definition->getOption('dry-run')->acceptValue());
        self::assertFalse($definition->getOption('async')->acceptValue());
        self::assertSame(['id'], array_keys(new Application(self::bootKernel())->find('webhook:event:payload')->getDefinition()->getArguments()));
    }

    public function testEndpointOptionOfTheRouteAndDeployCommandsIsLongOnly(): void
    {
        $application = new Application(self::bootKernel());

        foreach (['webhook:process:deploy', 'webhook:route:create', 'webhook:route:delete', 'webhook:route:list', 'webhook:route:show', 'webhook:route:update'] as $name) {
            $command = $application->find($name);
            $command->mergeApplicationDefinition();
            self::assertNull($command->getDefinition()->getOption('endpoint')->getShortcut(), $name);
            self::assertSame('env', $command->getDefinition()->getOptionForShortcut('e')->getName(), $name);
        }
    }
}

// - revised 2026-12-03 (webhook:route:* console twins)
// - revised 2026-12-05 (webhook:process:deploy)
// - revised 2026-12-06 (webhook:process:catch-up)
// - revised 2026-12-08 (webhook:event:payload and webhook:event:prune)
// - revised 2026-12-08 (classifier options of the endpoint write commands)
