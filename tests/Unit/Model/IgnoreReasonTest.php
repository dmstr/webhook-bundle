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
            'classifier_no_route',
            'classifier_unknown_route',
            'classifier_invalid_answer',
            'classifier_failed',
            'classifier_unavailable',
            'classifier_rate_limited',
            'classifier_expired',
        ], array_map(static fn (IgnoreReason $reason): string => $reason->value, IgnoreReason::cases()));
    }

    public function testTheClassifierReasonsAreTheSevenAfterNoRoute(): void
    {
        self::assertSame(
            [
                IgnoreReason::ClassifierNoRoute,
                IgnoreReason::ClassifierUnknownRoute,
                IgnoreReason::ClassifierInvalidAnswer,
                IgnoreReason::ClassifierFailed,
                IgnoreReason::ClassifierUnavailable,
                IgnoreReason::ClassifierRateLimited,
                IgnoreReason::ClassifierExpired,
            ],
            array_values(array_filter(IgnoreReason::cases(), static fn (IgnoreReason $reason): bool => str_starts_with($reason->value, 'classifier_'))),
        );
        self::assertSame(IgnoreReason::ClassifierExpired, IgnoreReason::from('classifier_expired'));
        self::assertSame(IgnoreReason::ClassifierRateLimited, IgnoreReason::tryFrom('classifier_rate_limited'));
        self::assertNull(IgnoreReason::tryFrom('classifier'));
    }

    public function testValuesAreSnakeCaseAndFitTheReasonColumn(): void
    {
        foreach (IgnoreReason::cases() as $reason) {
            self::assertMatchesRegularExpression('/^[a-z][a-z_]*[a-z]\z/', $reason->value);
            self::assertLessThanOrEqual(WebhookEvent::MAX_REASON_LENGTH, \strlen($reason->value));
        }
    }
}

// - revised 2026-12-08 (reasons of the classifier fallback)
