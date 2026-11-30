<?php

// file generated with AI assistance: Claude Code - 2026-11-30 21:46:11 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\Tests\Kernel;

use Gedmo\Tool\ActorProviderInterface;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;

/**
 * Actor of audit-log entries: the identifier of the authenticated user
 * (`test-admin`, `test-user` or the value of `X-Test-User`), null without
 * one (console commands). A host application wires the same kind of
 * provider into the Gedmo loggable listener ({@see TestKernel::process()}).
 */
final class TestActorProvider implements ActorProviderInterface
{
    public function __construct(
        private readonly TokenStorageInterface $tokenStorage,
    ) {
    }

    public function getActor(): ?string
    {
        $user = $this->tokenStorage->getToken()?->getUser();

        return null !== $user ? $user->getUserIdentifier() : null;
    }
}
