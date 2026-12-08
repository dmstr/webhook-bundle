<?php

// file generated with AI assistance: Claude Code - 2026-11-27 22:07:45 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\Command;

use Dmstr\ApiConfiguration\Entity\ApiConfiguration;
use Dmstr\Webhook\Entity\WebhookEndpoint;
use Dmstr\Webhook\WebhookBundle;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Uid\Uuid;
use Symfony\Component\Validator\ConstraintViolationListInterface;

/**
 * Shared parts of the `webhook:endpoint:*` and `webhook:event:*` console
 * twins of the admin API (`/api/admin/webhook_endpoints`,
 * `/api/admin/webhook_events`): the endpoint lookup by slug or UUID, the
 * option parsers and the detail rows. The secret is never printed; the
 * rows show the mask `********` and `secretChangedAt` only.
 *
 * Abstract, so the resource glob of the bundle does not register it as a
 * service.
 */
abstract class AbstractEndpointCommand extends Command
{
    public function __construct(
        protected readonly EntityManagerInterface $entityManager,
        #[Autowire(param: 'dmstr_webhook.body_cap')]
        protected readonly int $defaultBodyCap = WebhookBundle::MAX_BODY_CAP,
        #[Autowire(param: 'dmstr_webhook.rate_limit')]
        protected readonly int $defaultRateLimit = WebhookBundle::DEFAULT_RATE_LIMIT,
    ) {
        parent::__construct();
    }

    /**
     * Comma-separated list: entries trimmed, empty entries dropped,
     * duplicates removed (first one wins). An empty string is the empty list.
     *
     * @return list<string>
     */
    public static function parseCsv(string $value): array
    {
        return array_values(array_unique(array_filter(
            array_map(trim(...), explode(',', $value)),
            static fn (string $item): bool => '' !== $item,
        )));
    }

    /**
     * Parses a boolean option value: true/false, 1/0, yes/no, on/off.
     *
     * @throws \InvalidArgumentException for any other value
     */
    public static function parseBool(string $value, string $option): bool
    {
        return match (strtolower(trim($value))) {
            'true', '1', 'yes', 'on' => true,
            'false', '0', 'no', 'off' => false,
            default => throw new \InvalidArgumentException(\sprintf('--%s must be true or false.', $option)),
        };
    }

    /**
     * Parses an integer option value; range checks are the validator's job,
     * so the console reports the same violations as the API.
     *
     * @throws \InvalidArgumentException for a value that is not an integer
     */
    public static function parseInt(string $value, string $option): int
    {
        $value = trim($value);
        if (1 !== preg_match('/^-?\d{1,18}$/', $value)) {
            throw new \InvalidArgumentException(\sprintf('--%s must be an integer.', $option));
        }

        return (int) $value;
    }

    /**
     * Parses a nullable integer option: an empty value or `default` is null
     * (the bundle default applies).
     *
     * @throws \InvalidArgumentException for a value that is not an integer
     */
    public static function parseNullableInt(string $value, string $option): ?int
    {
        $trimmed = strtolower(trim($value));

        return '' === $trimmed || 'default' === $trimmed ? null : self::parseInt($value, $option);
    }

    /**
     * The violations as `<path>: <message>` lines. The messages of the
     * secret constraint never repeat the value, and no invalid value is
     * printed here.
     *
     * @return list<string>
     */
    public static function violationMessages(ConstraintViolationListInterface $violations): array
    {
        $messages = [];
        foreach ($violations as $violation) {
            $path = $violation->getPropertyPath();
            $messages[] = ('' !== $path ? $path.': ' : '').$violation->getMessage();
        }

        return $messages;
    }

    /**
     * The detail rows of an endpoint, every configuration field; the secret
     * only as the mask (or `-` without one) and its rotation time.
     *
     * @return list<array{string, string}>
     */
    public static function detailRows(WebhookEndpoint $endpoint, int $defaultBodyCap, int $defaultRateLimit): array
    {
        return [
            ['id', (string) $endpoint->getId()],
            ['slug', $endpoint->getSlug()],
            ['sourceType', $endpoint->getSourceType()],
            ['mode', $endpoint->getMode() ?? '-'],
            ['active', $endpoint->isActive() ? 'true' : 'false'],
            ['secret', $endpoint->getSecret() ?? '-'],
            ['secretChangedAt', self::formatTime($endpoint->getSecretChangedAt())],
            ['actorId', $endpoint->getActorId() ?? '-'],
            ['actorHandle', $endpoint->getActorHandle() ?? '-'],
            ['allowedActorIds', self::formatList($endpoint->getAllowedActorIds())],
            ['actorRateLimit', (string) $endpoint->getActorRateLimit()],
            ['ipAllowlist', self::formatList($endpoint->getIpAllowlist())],
            ['flowableConnection', self::formatConnection($endpoint->getFlowableConnection())],
            ['replyConnection', self::formatConnection($endpoint->getReplyConnection())],
            ['classifierAgent', $endpoint->getClassifierAgent() ?? '-'],
            ['classifierRateLimit', (string) $endpoint->getClassifierRateLimit()],
            ['bodyCap', self::formatLimit($endpoint->getBodyCap(), $endpoint->effectiveBodyCap($defaultBodyCap))],
            ['rateLimit', self::formatLimit($endpoint->getRateLimit(), $endpoint->effectiveRateLimit($defaultRateLimit))],
            ['createdAt', self::formatTime($endpoint->getCreatedAt())],
            ['updatedAt', self::formatTime($endpoint->getUpdatedAt())],
        ];
    }

    public static function formatTime(?\DateTimeImmutable $time): string
    {
        return null === $time ? '-' : $time->format(\DATE_ATOM);
    }

    /**
     * @param list<string> $items
     */
    public static function formatList(array $items): string
    {
        return [] === $items ? '-' : implode(', ', $items);
    }

    public static function formatConnection(?ApiConfiguration $connection): string
    {
        return null === $connection ? '-' : \sprintf('%s (%s)', $connection->getName(), $connection->getId());
    }

    /** The endpoint's own value, or `default (<effective>)`. */
    public static function formatLimit(?int $own, int $effective): string
    {
        return null === $own ? \sprintf('default (%d)', $effective) : (string) $own;
    }

    /**
     * The endpoint with this full UUID or slug, or null.
     */
    protected function findEndpoint(string $reference): ?WebhookEndpoint
    {
        $reference = trim($reference);
        if ('' === $reference) {
            return null;
        }
        if (Uuid::isValid($reference)) {
            $endpoint = $this->entityManager->find(WebhookEndpoint::class, Uuid::fromString($reference));
            if ($endpoint instanceof WebhookEndpoint) {
                return $endpoint;
            }
        }

        $endpoint = $this->entityManager->getRepository(WebhookEndpoint::class)->findOneBy(['slug' => $reference]);

        return $endpoint instanceof WebhookEndpoint ? $endpoint : null;
    }

    /** A string option, or null when it was not given. */
    protected static function stringOption(InputInterface $input, string $option): ?string
    {
        $value = $input->getOption($option);

        return \is_string($value) ? $value : null;
    }
}

// - revised 2026-12-03 (mode in the detail rows)
// - revised 2026-12-08 (classifierRateLimit in the detail rows)
