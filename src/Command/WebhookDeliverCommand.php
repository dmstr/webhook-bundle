<?php

// file generated with AI assistance: Claude Code - 2026-11-27 22:08:51 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\Command;

use Dmstr\Webhook\Intake\DeliveryHandOff;
use Dmstr\Webhook\Intake\WebhookIntake;
use Dmstr\Webhook\Model\EventDisposition;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\HttpFoundation\Request;

/**
 * Console twin of the intake `POST /webhook/{slug}/{secret?}`: runs a
 * delivery read from a file through the same {@see WebhookIntake} (same
 * checks, filter, rate limits, routing, log lines and event rows), prints
 * the status code and the response body, then one line per event of an
 * accepted delivery (id, status, reason or route; "duplicate" for one that
 * was stored before), and hands the new events off like the HTTP path:
 * only for an endpoint in the mode `handler`. For an endpoint in the mode
 * `process` it hands over nothing and says so; {@see DeliveryHandOff}
 * enforces the same.
 *
 * The client address is `--ip` (default 127.0.0.1); `X-Forwarded-*` and
 * `Forwarded` headers given with `--header` are dropped, so the address
 * cannot come from a header here either.
 */
#[AsCommand(name: 'webhook:deliver', description: 'Runs a webhook delivery from a file through the intake (same checks and storage as POST /webhook/{slug}).')]
final class WebhookDeliverCommand extends Command
{
    public const string DEFAULT_IP = '127.0.0.1';

    public function __construct(
        private readonly WebhookIntake $intake,
        private readonly DeliveryHandOff $handOff,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addArgument('slug', InputArgument::REQUIRED, 'Endpoint slug')
            ->addArgument('file', InputArgument::REQUIRED, 'File with the raw request body ("-" reads stdin)')
            ->addOption('header', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'Request header as "Name: Value" (repeatable), e.g. "X-Webhook-Token: …"')
            ->addOption('secret', null, InputOption::VALUE_REQUIRED, 'Secret path segment (path strategy only)')
            ->addOption('ip', null, InputOption::VALUE_REQUIRED, 'Client address checked against the IP allowlist', self::DEFAULT_IP)
            ->setHelp(<<<'HELP'
                Exit code 0 when the delivery is accepted (202, also for a duplicate or
                an ignored event), 1 when it is rejected (404, 403, 413, 429, 401),
                2 for invalid input. After the response, one line per event: its id,
                type and status with the reason (ignored) or the route (routed), or
                "duplicate". Only an endpoint in the mode "handler" hands its new
                events to the delivery handlers; the mode "process" hands over nothing.

                  bin/console webhook:deliver my-endpoint payload.json --header='X-Webhook-Token: <secret>'
                HELP);
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $slug = (string) $input->getArgument('slug');
        $file = (string) $input->getArgument('file');
        $body = '-' === $file ? stream_get_contents(\STDIN) : (is_file($file) && is_readable($file) ? file_get_contents($file) : false);
        if (false === $body) {
            $output->writeln(\sprintf('<error>Cannot read "%s".</error>', $file));

            return 2;
        }

        $ip = (string) $input->getOption('ip');
        if (false === filter_var($ip, \FILTER_VALIDATE_IP)) {
            $output->writeln('<error>--ip must be an IPv4 or IPv6 address.</error>');

            return 2;
        }

        $headers = [];
        foreach ((array) $input->getOption('header') as $header) {
            $parts = explode(':', (string) $header, 2);
            if (2 !== \count($parts) || '' === trim($parts[0])) {
                $output->writeln('<error>--header must be "Name: Value".</error>');

                return 2;
            }
            $name = trim($parts[0]);
            if ('forwarded' === strtolower($name) || str_starts_with(strtolower($name), 'x-forwarded-')) {
                continue;
            }
            $headers[$name] = trim($parts[1]);
        }

        $secret = $input->getOption('secret');
        $secret = \is_string($secret) && '' !== $secret ? $secret : null;

        $request = Request::create(
            '/webhook/'.rawurlencode($slug).(null !== $secret ? '/'.rawurlencode($secret) : ''),
            'POST',
            server: ['REMOTE_ADDR' => $ip],
            content: $body,
        );
        $request->headers->remove('X-Forwarded-For');
        foreach ($headers as $name => $value) {
            $request->headers->set($name, $value);
        }
        $request->headers->set('Content-Length', (string) \strlen($body));

        $outcome = $this->intake->receive($request, $slug, $secret);
        $response = $outcome->toResponse();
        $output->writeln(\sprintf('%d %s', $response->getStatusCode(), (string) $response->getContent()));
        if (!$outcome->isAccepted()) {
            return Command::FAILURE;
        }

        foreach ($outcome->events as $event) {
            $output->writeln(self::describe($event));
        }

        if (!$outcome->handsOff()) {
            $output->writeln(\sprintf('Endpoint mode "%s": nothing is handed over to the delivery handlers.', $outcome->mode ?? 'none'));

            return Command::SUCCESS;
        }

        $this->handOff->handOff($outcome->accepted);
        $output->writeln(\sprintf('Handed over to the delivery handlers: %d event(s).', \count($outcome->accepted)));

        return Command::SUCCESS;
    }

    private static function describe(EventDisposition $event): string
    {
        if ($event->isDuplicate()) {
            return \sprintf('duplicate %s (stored before, nothing written)', $event->type);
        }

        $line = \sprintf('event %s %s %s', $event->eventId?->toRfc4122(), $event->type, $event->status);
        if (null !== $event->reason) {
            $line .= ' reason='.$event->reason->value;
        }
        if (null !== $event->route) {
            $line .= ' route='.$event->route;
        }

        return $line;
    }
}

// - revised 2026-12-03 (event lines, hand-off only for endpoints in the mode handler)
