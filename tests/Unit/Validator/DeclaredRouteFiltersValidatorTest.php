<?php

// file generated with AI assistance: Claude Code - 2026-12-03 18:42:09 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\Tests\Unit\Validator;

use Dmstr\Webhook\Entity\WebhookEndpoint;
use Dmstr\Webhook\Entity\WebhookRoute;
use Dmstr\Webhook\Tests\Kernel\FilterAttributesTestAdapter;
use Dmstr\Webhook\Tests\Unit\Command\InMemoryRouteStore;
use Dmstr\Webhook\Validator\DeclaredRouteFilters;
use Dmstr\Webhook\Validator\DeclaredRouteFiltersValidator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Validator\Constraints\NotNull;
use Symfony\Component\Validator\ConstraintViolationListInterface;
use Symfony\Component\Validator\Exception\UnexpectedTypeException;
use Symfony\Component\Validator\Exception\UnexpectedValueException;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/**
 * The check of route filters against the filter attributes the adapter of
 * the route's endpoint declares, without kernel: the test adapter
 * `test_filters` declares `confidential` (boolean), `noteable_type`
 * (string) and `project_id` (integer); `passthrough` declares none.
 */
final class DeclaredRouteFiltersValidatorTest extends TestCase
{
    private ValidatorInterface $validator;

    protected function setUp(): void
    {
        $this->validator = InMemoryRouteStore::validator(static fn (): array => []);
    }

    public function testDeclaredFiltersOfTheDeclaredKindAreValid(): void
    {
        $route = self::route(['noteable_type' => 'MergeRequest', 'project_id' => 42, 'confidential' => false]);

        self::assertCount(0, $this->validator->validate($route, null, WebhookRoute::VALIDATION_GROUPS));
    }

    public function testNoFiltersAreValidOnEverySourceType(): void
    {
        foreach ([FilterAttributesTestAdapter::SOURCE, 'passthrough', 'gitlab'] as $sourceType) {
            self::assertCount(0, $this->validator->validate(self::route([], $sourceType), null, [DeclaredRouteFilters::GROUP]), $sourceType);
        }
    }

    public function testAnUndeclaredAttributeIsRejectedWithTheDeclaredNames(): void
    {
        $violations = $this->validator->validate(self::route(['noteable_type' => 'Issue', 'labels' => 'bug']), null, WebhookRoute::VALIDATION_GROUPS);

        self::assertSame(['filters[labels]'], self::paths($violations));
        self::assertSame(DeclaredRouteFilters::UNDECLARED_ERROR, $violations[0]->getCode());
        self::assertSame('The adapter "test_filters" declares no filter attribute "labels"; declared: confidential, noteable_type, project_id.', $violations[0]->getMessage());
        self::assertSame('bug', $violations[0]->getInvalidValue());
    }

    /**
     * @return iterable<string, array{string, string|int|bool, string, string}>
     */
    public static function wrongKinds(): iterable
    {
        yield 'integer as string' => ['project_id', '42', 'integer', 'string'];
        yield 'integer as boolean' => ['project_id', true, 'integer', 'boolean'];
        yield 'boolean as string' => ['confidential', 'false', 'boolean', 'string'];
        yield 'boolean as integer' => ['confidential', 0, 'boolean', 'integer'];
        yield 'string as integer' => ['noteable_type', 1, 'string', 'integer'];
    }

    #[DataProvider('wrongKinds')]
    public function testAValueOfAnotherKindIsRejected(string $name, string|int|bool $value, string $kind, string $given): void
    {
        $violations = $this->validator->validate(self::route([$name => $value]), null, [DeclaredRouteFilters::GROUP]);

        self::assertSame(['filters['.$name.']'], self::paths($violations));
        self::assertSame(DeclaredRouteFilters::WRONG_KIND_ERROR, $violations[0]->getCode());
        self::assertSame(\sprintf('The filter attribute "%s" of the adapter "test_filters" expects a value of the kind %s, not %s.', $name, $kind, $given), $violations[0]->getMessage());
    }

    public function testAnAdapterWithoutAttributesRejectsEveryFilter(): void
    {
        $violations = $this->validator->validate(self::route(['project_id' => 42, 'confidential' => true], 'passthrough'), null, [DeclaredRouteFilters::GROUP]);

        self::assertSame(['filters[project_id]', 'filters[confidential]'], self::paths($violations));
        foreach ($violations as $violation) {
            self::assertSame(DeclaredRouteFilters::UNDECLARED_ERROR, $violation->getCode());
            self::assertStringEndsWith('declared: none.', (string) $violation->getMessage());
        }
    }

    public function testFiltersOnAnEndpointWithoutEnabledAdapterAreRejected(): void
    {
        $violations = $this->validator->validate(self::route(['project_id' => 42], 'gitlab'), null, WebhookRoute::VALIDATION_GROUPS);

        self::assertSame(['filters'], self::paths($violations));
        self::assertSame(DeclaredRouteFilters::UNKNOWN_SOURCE_ERROR, $violations[0]->getCode());
        self::assertStringContainsString('"gitlab"', (string) $violations[0]->getMessage());
    }

    /**
     * Malformed entries are the entity's own violations, reported once.
     */
    public function testMalformedEntriesAreLeftToTheEntityConstraints(): void
    {
        $route = self::route(['NoteableType' => 'Issue', 'project_id' => null, 'confidential' => 1.5, 'noteable_type' => 'Issue']);

        self::assertCount(0, $this->validator->validate($route, null, [DeclaredRouteFilters::GROUP]));
        self::assertSame(['filters', 'filters[project_id]', 'filters[confidential]'], self::paths($this->validator->validate($route, null, WebhookRoute::VALIDATION_GROUPS)));
    }

    public function testARouteWithoutEndpointIsLeftToNotNull(): void
    {
        $route = self::route(['labels' => 'bug'])->setEndpoint(null);

        self::assertCount(0, $this->validator->validate($route, null, [DeclaredRouteFilters::GROUP]));
        self::assertSame(['endpoint'], self::paths($this->validator->validate($route, null, WebhookRoute::VALIDATION_GROUPS)));
    }

    public function testTheDefaultGroupAloneDoesNotCheckTheDeclaration(): void
    {
        self::assertCount(0, $this->validator->validate(self::route(['labels' => 'bug'])));
    }

    public function testItRejectsOtherConstraintsAndValues(): void
    {
        $validator = new DeclaredRouteFiltersValidator(InMemoryRouteStore::registry());

        try {
            $validator->validate(new WebhookRoute(), new NotNull());
            self::fail('Another constraint must be rejected.');
        } catch (UnexpectedTypeException) {
        }

        $this->expectException(UnexpectedValueException::class);
        $validator->validate(new \stdClass(), new DeclaredRouteFilters());
    }

    /**
     * @param array<mixed> $filters
     */
    private static function route(array $filters, string $sourceType = FilterAttributesTestAdapter::SOURCE): WebhookRoute
    {
        return new WebhookRoute()
            ->setEndpoint(new WebhookEndpoint()->setSlug('rules')->setMode('process')->setSourceType($sourceType))
            ->setName('rule')
            ->setProcessDefinitionKey('process')
            ->setFilters($filters);
    }

    /**
     * @return list<string>
     */
    private static function paths(ConstraintViolationListInterface $violations): array
    {
        $paths = [];
        foreach ($violations as $violation) {
            $paths[] = $violation->getPropertyPath();
        }

        return $paths;
    }
}
