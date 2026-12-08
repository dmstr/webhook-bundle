<?php

// file generated with AI assistance: Claude Code - 2026-11-27 22:07:45 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\Command;

use Dmstr\ApiConfiguration\Entity\ApiConfiguration;
use Dmstr\Webhook\Entity\WebhookEndpoint;
use Dmstr\Webhook\Secret\WebhookEndpointSecrets;
use Dmstr\Webhook\WebhookBundle;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Uid\Uuid;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/**
 * Shared write path of `webhook:endpoint:create` and
 * `webhook:endpoint:update`, with the semantics of POST and PATCH of the
 * admin API:
 *
 *  - only the options given are applied; an empty value clears an optional
 *    field (`--actor-id=`, `--ip-allowlist=`), and `--body-cap=default` or
 *    `--rate-limit=default` (or empty) falls back to the bundle default;
 *  - `--mode` (`process` or `handler`) has no default: creating an endpoint
 *    without it fails validation, as a POST without `mode` does;
 *  - the secret comes from `--secret=<value>` or the hidden prompt of
 *    `--ask-secret`; omitting it or passing the mask `********` keeps the
 *    stored secret, an empty value is rejected by the validator like `null`
 *    through the API;
 *  - the entity is validated with the same constraints as the API before
 *    anything is written; on a rejected update the managed entity is
 *    refreshed, so no later flush can write the change;
 *  - a new secret is encrypted by {@see WebhookEndpointSecrets::storeNewSecret()}
 *    before the flush, which stamps `secretChangedAt`.
 *
 * Neither the secret nor its ciphertext is printed: the output shows the
 * mask and `secretChangedAt`. Console writes have no security token, so the
 * audit entries of the host application's loggable listener carry the actor
 * its actor provider returns without a token (as for the seed command of
 * dmstr/mcp-endpoint-bundle).
 */
abstract class AbstractEndpointWriteCommand extends AbstractEndpointCommand
{
    public function __construct(
        EntityManagerInterface $entityManager,
        protected readonly ValidatorInterface $validator,
        protected readonly WebhookEndpointSecrets $secrets,
        #[Autowire(param: 'dmstr_webhook.body_cap')]
        int $defaultBodyCap = WebhookBundle::MAX_BODY_CAP,
        #[Autowire(param: 'dmstr_webhook.rate_limit')]
        int $defaultRateLimit = WebhookBundle::DEFAULT_RATE_LIMIT,
    ) {
        parent::__construct($entityManager, $defaultBodyCap, $defaultRateLimit);
    }

    /**
     * The options of every configuration field except the slug.
     */
    protected function configureFieldOptions(): void
    {
        $this
            ->addOption('source-type', null, InputOption::VALUE_REQUIRED, 'Source adapter, an enabled source of dmstr_webhook.adapters (e.g. passthrough)')
            ->addOption('mode', null, InputOption::VALUE_REQUIRED, 'process (allowlist, rate limit per actor, filters, routing) or handler (every new event goes once to the delivery handlers of the application); required on create')
            ->addOption('secret', null, InputOption::VALUE_REQUIRED, 'New secret (visible in the shell history and process list; prefer --ask-secret). "********" keeps the stored one')
            ->addOption('ask-secret', null, InputOption::VALUE_NONE, 'Prompt for the new secret without echo')
            ->addOption('active', null, InputOption::VALUE_REQUIRED, 'true or false; an inactive endpoint answers 404')
            ->addOption('actor-id', null, InputOption::VALUE_REQUIRED, 'The endpoint\'s own actor id in the source (empty clears)')
            ->addOption('actor-handle', null, InputOption::VALUE_REQUIRED, 'The endpoint\'s own handle in the source (empty clears)')
            ->addOption('allowed-actor-ids', null, InputOption::VALUE_REQUIRED, 'Comma-separated actor ids that may trigger a run (empty clears)')
            ->addOption('actor-rate-limit', null, InputOption::VALUE_REQUIRED, 'Runs per actor and hour')
            ->addOption('ip-allowlist', null, InputOption::VALUE_REQUIRED, 'Comma-separated sender addresses or CIDR ranges, IPv4 or IPv6 (empty clears: no filter)')
            ->addOption('flowable-connection', null, InputOption::VALUE_REQUIRED, 'Connection of the processes: UUID, IRI or name of an api configuration (empty clears)')
            ->addOption('reply-connection', null, InputOption::VALUE_REQUIRED, 'Connection answers are posted with: UUID, IRI or name (empty clears)')
            ->addOption('classifier-agent', null, InputOption::VALUE_REQUIRED, 'Id or IRI of the classifier agent (empty clears)')
            ->addOption('classifier-rate-limit', null, InputOption::VALUE_REQUIRED, 'Classifier runs per hour for this endpoint')
            ->addOption('body-cap', null, InputOption::VALUE_REQUIRED, 'Maximum request body in bytes, at most 1048576; "default" uses the bundle default')
            ->addOption('rate-limit', null, InputOption::VALUE_REQUIRED, 'Deliveries per minute; "default" uses the bundle default');
    }

    /**
     * Applies the given options to the endpoint (no validation, no write).
     *
     * @throws \InvalidArgumentException for an unparsable value, an unknown
     *                                   or ambiguous connection, or both
     *                                   secret options
     */
    protected function applyFieldOptions(InputInterface $input, SymfonyStyle $io, WebhookEndpoint $endpoint): void
    {
        $sourceType = self::stringOption($input, 'source-type');
        if (null !== $sourceType) {
            $endpoint->setSourceType(trim($sourceType));
        }

        // Checked by the validator like through the API: no default, and an
        // empty or unknown value is rejected.
        $mode = self::stringOption($input, 'mode');
        if (null !== $mode) {
            $endpoint->setMode(trim($mode));
        }

        $active = self::stringOption($input, 'active');
        if (null !== $active) {
            $endpoint->setActive(self::parseBool($active, 'active'));
        }

        foreach (['actor-id' => $endpoint->setActorId(...), 'actor-handle' => $endpoint->setActorHandle(...), 'classifier-agent' => $endpoint->setClassifierAgent(...)] as $option => $setter) {
            $value = self::stringOption($input, $option);
            if (null !== $value) {
                $setter(trim($value));
            }
        }

        $allowedActorIds = self::stringOption($input, 'allowed-actor-ids');
        if (null !== $allowedActorIds) {
            $endpoint->setAllowedActorIds(self::parseCsv($allowedActorIds));
        }

        $actorRateLimit = self::stringOption($input, 'actor-rate-limit');
        if (null !== $actorRateLimit) {
            $endpoint->setActorRateLimit(self::parseInt($actorRateLimit, 'actor-rate-limit'));
        }

        $classifierRateLimit = self::stringOption($input, 'classifier-rate-limit');
        if (null !== $classifierRateLimit) {
            $endpoint->setClassifierRateLimit(self::parseInt($classifierRateLimit, 'classifier-rate-limit'));
        }

        $ipAllowlist = self::stringOption($input, 'ip-allowlist');
        if (null !== $ipAllowlist) {
            $endpoint->setIpAllowlist(self::parseCsv($ipAllowlist));
        }

        $flowable = self::stringOption($input, 'flowable-connection');
        if (null !== $flowable) {
            $endpoint->setFlowableConnection($this->resolveConnection($flowable, 'flowable-connection'));
        }

        $reply = self::stringOption($input, 'reply-connection');
        if (null !== $reply) {
            $endpoint->setReplyConnection($this->resolveConnection($reply, 'reply-connection'));
        }

        $bodyCap = self::stringOption($input, 'body-cap');
        if (null !== $bodyCap) {
            $endpoint->setBodyCap(self::parseNullableInt($bodyCap, 'body-cap'));
        }

        $rateLimit = self::stringOption($input, 'rate-limit');
        if (null !== $rateLimit) {
            $endpoint->setRateLimit(self::parseNullableInt($rateLimit, 'rate-limit'));
        }

        $secret = $this->secretFrom($input, $io);
        if (null !== $secret) {
            $endpoint->setSecret($secret);
        }
    }

    /**
     * Validates and writes the endpoint, then prints its detail rows.
     *
     * @param bool $create whether the endpoint is new (persist) or managed (refresh on failure)
     */
    protected function write(WebhookEndpoint $endpoint, bool $create, SymfonyStyle $io): int
    {
        $violations = $this->validator->validate($endpoint);
        if (\count($violations) > 0) {
            // Forget a pending plain secret and, for an update, drop the
            // rejected change from the managed entity.
            $endpoint->takeNewSecret();
            if (!$create) {
                $this->entityManager->refresh($endpoint);
            }
            $io->error([\sprintf('Webhook endpoint "%s" is invalid:', $endpoint->getSlug()), ...self::violationMessages($violations)]);

            return self::FAILURE;
        }

        $hadSecret = $endpoint->hasSecret();
        $rotated = $this->secrets->storeNewSecret($endpoint);
        if ($create) {
            $this->entityManager->persist($endpoint);
        }
        $this->entityManager->flush();

        $io->success(\sprintf('Webhook endpoint "%s" %s (%s).', $endpoint->getSlug(), $create ? 'created' : 'updated', $endpoint->getId()));
        if ($rotated) {
            $io->writeln(\sprintf('Secret %s; secretChangedAt %s.', $hadSecret ? 'rotated' : 'set', self::formatTime($endpoint->getSecretChangedAt())));
        }
        $io->table(['Field', 'Value'], self::detailRows($endpoint, $this->defaultBodyCap, $this->defaultRateLimit));

        return self::SUCCESS;
    }

    /**
     * The new secret from `--secret` or the hidden prompt of `--ask-secret`,
     * or null when neither is given.
     *
     * @throws \InvalidArgumentException
     */
    private function secretFrom(InputInterface $input, SymfonyStyle $io): ?string
    {
        $secret = self::stringOption($input, 'secret');
        if (!$input->getOption('ask-secret')) {
            return $secret;
        }
        if (null !== $secret) {
            throw new \InvalidArgumentException('Pass either --secret or --ask-secret, not both.');
        }
        if (!$input->isInteractive()) {
            throw new \InvalidArgumentException('--ask-secret needs an interactive terminal; pass --secret instead.');
        }

        $answer = $io->askHidden('New secret (input is hidden)');

        return \is_string($answer) ? $answer : '';
    }

    /**
     * An api configuration by full UUID, IRI (`…/<uuid>`) or name; an empty
     * value or `none` is null.
     *
     * @throws \InvalidArgumentException for an unknown or ambiguous reference
     */
    private function resolveConnection(string $reference, string $option): ?ApiConfiguration
    {
        $reference = trim($reference);
        if ('' === $reference || 'none' === strtolower($reference)) {
            return null;
        }

        $id = str_starts_with($reference, '/') ? basename($reference) : $reference;
        if (Uuid::isValid($id)) {
            $connection = $this->entityManager->find(ApiConfiguration::class, Uuid::fromString($id));
            if ($connection instanceof ApiConfiguration) {
                return $connection;
            }
        }

        if (!str_starts_with($reference, '/')) {
            $matches = $this->entityManager->getRepository(ApiConfiguration::class)->findBy(['name' => $reference], null, 2);
            if (\count($matches) > 1) {
                throw new \InvalidArgumentException(\sprintf('--%s: the connection name "%s" is ambiguous; pass its UUID.', $option, $reference));
            }
            if (isset($matches[0]) && $matches[0] instanceof ApiConfiguration) {
                return $matches[0];
            }
        }

        throw new \InvalidArgumentException(\sprintf('--%s: unknown connection "%s".', $option, $reference));
    }
}

// - revised 2026-12-03 (option --mode)
// - revised 2026-12-08 (option --classifier-rate-limit)
