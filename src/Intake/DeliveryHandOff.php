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
 * Hands the newly stored deliveries to the {@see DeliveryHandlerInterface}
 * services, after the response: the HTTP controller leaves them in the
 * request attribute {@see self::REQUEST_ATTRIBUTE} and this listener picks
 * them up on `kernel.terminate` (with php-fpm after the response was sent);
 * the console twin calls {@see handOff()} after printing the response.
 *
 * A handler exception is logged on the channel `webhook` (event id, handler
 * class, exception class; no payload) and the next handler still runs.
 */
final readonly class DeliveryHandOff
{
    public const string REQUEST_ATTRIBUTE = '_dmstr_webhook_accepted';

    /**
     * @param iterable<DeliveryHandlerInterface> $handlers
     */
    public function __construct(
        #[AutowireIterator(WebhookBundle::DELIVERY_HANDLER_TAG)]
        private iterable $handlers,
        private LoggerInterface $webhookLogger,
    ) {
    }

    /**
     * @param list<AcceptedDelivery> $deliveries
     */
    public function handOff(array $deliveries): void
    {
        foreach ($deliveries as $delivery) {
            foreach ($this->handlers as $handler) {
                try {
                    $handler->handle($delivery);
                } catch (\Throwable $exception) {
                    $this->webhookLogger->error('Webhook delivery hand-off failed in {handler}.', [
                        'slug' => $delivery->endpoint->getSlug(),
                        'event_id' => $delivery->eventId->toRfc4122(),
                        'handler' => $handler::class,
                        'exception_class' => $exception::class,
                    ]);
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
}
