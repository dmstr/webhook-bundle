<?php

// file generated with AI assistance: Claude Code - 2026-12-03 20:20:45 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\Tests\Support;

use Dmstr\Webhook\Intake\AcceptedDelivery;
use Dmstr\Webhook\Intake\DeliveryHandlerInterface;
use Dmstr\Webhook\Intake\EventStatusTransition;

/**
 * Test-only delivery handler: records every delivery it gets in
 * {@see self::$deliveries} and, per endpoint slug ({@see self::$behaviour}),
 * sets a terminal status through {@see EventStatusTransition} and/or
 * throws. The state is static, because the kernel of an API test client is
 * rebooted between requests; call {@see self::reset()} in `setUp()`.
 *
 * Registered in {@see \Dmstr\Webhook\Tests\Kernel\TestKernel} (tag through
 * autoconfiguration) and used by {@see IntakeHarness}.
 */
final class RecordingDeliveryHandler implements DeliveryHandlerInterface
{
    public const string HANDLED = 'handled';
    public const string IGNORED = 'ignored';
    public const string FAILED = 'failed';
    public const string THROW = 'throw';
    public const string HANDLED_THEN_THROW = 'handled-then-throw';

    /** Reason the handler gives with {@see self::HANDLED}, {@see self::IGNORED} and {@see self::FAILED}. */
    public const string REASON = 'set-by-test-handler';

    /** @var list<AcceptedDelivery> */
    public static array $deliveries = [];

    /** @var array<string, string> behaviour by endpoint slug */
    public static array $behaviour = [];

    /** @var list<bool> return values of the transitions this handler made */
    public static array $transitions = [];

    public function __construct(private readonly EventStatusTransition $transition)
    {
    }

    public static function reset(): void
    {
        self::$deliveries = [];
        self::$behaviour = [];
        self::$transitions = [];
    }

    /**
     * The deliveries of one endpoint.
     *
     * @return list<AcceptedDelivery>
     */
    public static function deliveriesOf(string $slug): array
    {
        return array_values(array_filter(self::$deliveries, static fn (AcceptedDelivery $delivery): bool => $delivery->endpoint->getSlug() === $slug));
    }

    public function handle(AcceptedDelivery $delivery): void
    {
        self::$deliveries[] = $delivery;

        switch (self::$behaviour[$delivery->endpoint->getSlug()] ?? null) {
            case self::HANDLED:
                self::$transitions[] = $this->transition->handled($delivery->eventId, self::REASON);
                break;
            case self::IGNORED:
                self::$transitions[] = $this->transition->ignored($delivery->eventId->toRfc4122(), self::REASON);
                break;
            case self::FAILED:
                self::$transitions[] = $this->transition->failed($delivery->eventId, self::REASON);
                break;
            case self::THROW:
                throw new \RuntimeException('payload-must-not-be-logged');
            case self::HANDLED_THEN_THROW:
                self::$transitions[] = $this->transition->handled($delivery->eventId);
                throw new \LogicException('payload-must-not-be-logged');
        }
    }
}
