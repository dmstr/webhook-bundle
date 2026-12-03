<?php

// file generated with AI assistance: Claude Code - 2026-12-03 18:42:09 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\Command;

use Dmstr\Webhook\Entity\WebhookRoute;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/**
 * Shared write path of `webhook:route:create` and `webhook:route:update`,
 * with the semantics of POST and PATCH of the admin API:
 *
 *  - only the options given are applied; an empty value clears an optional
 *    field (`--event-type=` matches any type, `--agent=` removes the agent);
 *  - the `--filter` and `--variable` options given replace the stored map
 *    as a whole, as `filters` and `variables` in a PATCH do; a single empty
 *    value (`--filter=`) clears it. Typing of the values:
 *    {@see AbstractRouteCommand::MAP_VALUE_HELP};
 *  - the endpoint is set on create and cannot be changed;
 *  - the route is validated with the same constraints and groups as the
 *    API ({@see WebhookRoute::VALIDATION_GROUPS}: the entity's constraints
 *    and the check of the filters against the adapter of the endpoint)
 *    before anything is written; on a rejected update the managed entity is
 *    refreshed, so no later flush can write the change.
 *
 * Console writes have no security token, so the audit entries of the host
 * application's loggable listener carry the actor its actor provider
 * returns without a token, as for the endpoint commands.
 */
abstract class AbstractRouteWriteCommand extends AbstractRouteCommand
{
    public function __construct(
        EntityManagerInterface $entityManager,
        protected readonly ValidatorInterface $validator,
    ) {
        parent::__construct($entityManager);
    }

    /**
     * The options of every route field except the endpoint and the name.
     */
    protected function configureFieldOptions(): void
    {
        $this
            ->addOption('event-type', null, InputOption::VALUE_REQUIRED, 'Event type (CloudEvents type) the route matches exactly (empty: any type)')
            ->addOption('filter', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'Filter name=value on an attribute the endpoint\'s adapter declares; repeat per entry, replaces all filters ("--filter=" clears)')
            ->addOption('process-definition-key', null, InputOption::VALUE_REQUIRED, 'Key of the process definition to start; required on create')
            ->addOption('variable', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'Static process variable name=value; repeat per entry, replaces all variables ("--variable=" clears)')
            ->addOption('agent', null, InputOption::VALUE_REQUIRED, 'Id or IRI of the agent (empty clears)')
            ->addOption('priority', null, InputOption::VALUE_REQUIRED, 'Order among the routes of the endpoint, lower first (default 0)')
            ->addOption('active', null, InputOption::VALUE_REQUIRED, 'true or false; an inactive route never matches');
    }

    /**
     * Applies the given options to the route (no validation, no write).
     *
     * @throws \InvalidArgumentException for an unparsable value
     */
    protected function applyFieldOptions(InputInterface $input, WebhookRoute $route): void
    {
        foreach (['event-type' => $route->setEventType(...), 'agent' => $route->setAgent(...)] as $option => $setter) {
            $value = self::stringOption($input, $option);
            if (null !== $value) {
                $setter(trim($value));
            }
        }

        $key = self::stringOption($input, 'process-definition-key');
        if (null !== $key) {
            $route->setProcessDefinitionKey(trim($key));
        }

        $filters = self::listOption($input, 'filter');
        if (null !== $filters) {
            $route->setFilters(self::parseMap($filters, 'filter'));
        }

        $variables = self::listOption($input, 'variable');
        if (null !== $variables) {
            $route->setVariables(self::parseMap($variables, 'variable'));
        }

        $priority = self::stringOption($input, 'priority');
        if (null !== $priority) {
            $route->setPriority(self::parseInt($priority, 'priority'));
        }

        $active = self::stringOption($input, 'active');
        if (null !== $active) {
            $route->setActive(self::parseBool($active, 'active'));
        }
    }

    /**
     * Validates and writes the route, then prints its detail rows.
     *
     * @param bool $create whether the route is new (persist) or managed (refresh on failure)
     */
    protected function write(WebhookRoute $route, bool $create, SymfonyStyle $io): int
    {
        $violations = $this->validator->validate($route, null, WebhookRoute::VALIDATION_GROUPS);
        if (\count($violations) > 0) {
            if (!$create) {
                $this->entityManager->refresh($route);
            }
            $io->error([\sprintf('Webhook route "%s" is invalid:', $route->getName()), ...self::violationMessages($violations)]);

            return self::FAILURE;
        }

        if ($create) {
            $this->entityManager->persist($route);
        }
        $this->entityManager->flush();

        $io->success(\sprintf('Webhook route "%s" %s (%s).', $route->getName(), $create ? 'created' : 'updated', $route->getId()));
        $io->table(['Field', 'Value'], self::routeRows($route));

        return self::SUCCESS;
    }

    /**
     * The values of a repeatable option, or null when it was not given.
     *
     * @return list<string>|null
     */
    private static function listOption(InputInterface $input, string $option): ?array
    {
        $values = $input->getOption($option);
        if (!\is_array($values) || [] === $values) {
            return null;
        }

        return array_values(array_map(static fn (mixed $value): string => \is_string($value) ? $value : '', $values));
    }
}
