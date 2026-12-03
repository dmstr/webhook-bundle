<?php

// file generated with AI assistance: Claude Code - 2026-11-27 22:08:51 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\Intake;

use Dmstr\Webhook\WebhookBundle;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpKernel\Event\TerminateEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Hands the newly stored deliveries of endpoints in the mode `handler` to
 * the {@see DeliveryHandlerInterface} services, after the response: the HTTP
 * controller leaves them in the request attribute {@see self::REQUEST_ATTRIBUTE}
 * and this listener picks them up on `kernel.terminate` (with php-fpm after
 * the response was sent); the console twin calls {@see handOff()} after
 * printing the response.
 *
 * Only the mode `handler` hands over: a delivery whose endpoint is in any
 * other mode is skipped here, whoever passes it in, so an endpoint in the
 * mode `process` never reaches a delivery handler.
 *
 * A handler exception is logged on the channel `webhook` (event id, handler
 * class, exception class; no message, no payload), the event is set to
 * `failed` with the reason {@see self::FAILED_REASON_PREFIX} plus the
 * exception class, unless the handler already gave it a terminal status
 * (conditional transition, {@see EventStatusTransition}), and the next
 * handler still runs. Nothing is retried.
 */
final readonly class DeliveryHandOff
{
    public const string REQUEST_ATTRIBUTE = '_dmstr_webhook_accepted';

    /** Reason of an event whose handler threw, followed by the exception class. */
    public const string FAILED_REASON_PREFIX = 'handler_exception: ';

    /**
     * @param iterable<DeliveryHandlerInterface> $handlers
     */
    public function __construct(
        #[AutowireIterator(WebhookBundle::DELIVERY_HANDLER_TAG)]
        private iterable $handlers,
        private EventStatusTransition $transition,
        private LoggerInterface $webhookLogger,
    ) {
    }

    /**
     * @param list<AcceptedDelivery> $deliveries
     */
    public function handOff(array $deliveries): void
    {
        foreach ($deliveries as $delivery) {
            if (!$delivery->endpoint->isHandlerMode()) {
                continue;
            }
            foreach ($this->handlers as $handler) {
                try {
                    $handler->handle($delivery);
                } catch (\Throwable $exception) {
                    $this->fail($delivery, $handler, $exception);
                }
            }
        }
    }

    #[AsEventListener(KernelEvents::TERMINATE)]
    public function onTerminate(TerminateEvent $event): void
    {
        $deliveries = $event->getRequest()->attributes->get(self::REQUEST_ATTRIBUTE);
        if (!\is_array($deliveries) || [] === $deliveries) {
            return;
        }
        $event->getRequest()->attributes->remove(self::REQUEST_ATTRIBUTE);

        $this->handOff(array_values(array_filter($deliveries, static fn (mixed $delivery): bool => $delivery instanceof AcceptedDelivery)));
    }

    private function fail(AcceptedDelivery $delivery, DeliveryHandlerInterface $handler, \Throwable $exception): void
    {
        $context = [
            'slug' => $delivery->endpoint->getSlug(),
            'event_id' => $delivery->eventId->toRfc4122(),
            'handler' => get_debug_type($handler),
            'exception_class' => get_debug_type($exception),
        ];
        $this->webhookLogger->error('Webhook delivery hand-off failed in {handler}.', $context);

        try {
            $this->transition->failed($delivery->eventId, self::FAILED_REASON_PREFIX.get_debug_type($exception));
        } catch (\Throwable $statusException) {
            $this->webhookLogger->error('Webhook event status "failed" could not be set.', [
                'slug' => $context['slug'],
                'event_id' => $context['event_id'],
                'exception_class' => get_debug_type($statusException),
            ]);
        }
    }
}

// - revised 2026-12-03 (only mode handler, a throwing handler leaves the event failed)
