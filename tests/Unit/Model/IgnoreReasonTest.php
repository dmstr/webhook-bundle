<?php

// file generated with AI assistance: Claude Code - 2026-12-03 18:40:18 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\Tests\Unit\Model;

use Dmstr\Webhook\Entity\WebhookEvent;
use Dmstr\Webhook\Model\IgnoreReason;
use PHPUnit\Framework\TestCase;

/**
 * The stored values of the ignore reasons are a public contract: stable,
 * snake_case, in check order, and short enough for the event's `reason`.
 */
final class IgnoreReasonTest extends TestCase
{
    public function testValuesAreStableAndInCheckOrder(): void
    {
        self::assertSame([
            'own_actor',
            'system_generated',
            'edit',
            'not_mentioned',
            'confidential',
            'actor_not_allowed',
            'actor_rate_limited',
            'no_route',
        ], array_map(static fn (IgnoreReason $reason): string => $reason->value, IgnoreReason::cases()));
    }

    public function testValuesAreSnakeCaseAndFitTheReasonColumn(): void
    {
        foreach (IgnoreReason::cases() as $reason) {
            self::assertMatchesRegularExpression('/^[a-z][a-z_]*[a-z]\z/', $reason->value);
            self::assertLessThanOrEqual(WebhookEvent::MAX_REASON_LENGTH, \strlen($reason->value));
        }
    }
}
