<?php

// file generated with AI assistance: Claude Code - 2026-11-30 21:46:11 UTC

declare(strict_types=1);

namespace Dmstr\Webhook\Tests\Integration\Migration;

use Doctrine\Migrations\DependencyFactory;
use Doctrine\Migrations\Version\AlphabeticalComparator;
use Doctrine\Migrations\Version\Version;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The bundle's migrations as a host application sees them, without
 * database: the namespace `Dmstr\Webhook\Migrations` is registered with the
 * `migrations/` directory of the package, and the listed versions are
 * exactly the ones there (applications store the class names, so they
 * never change). The bundle's own migrations run in timestamp order: the
 * MySQL collation of `Version20261201180000` changes the table that
 * `Version20261127220000` creates, `Version20261203182500` adds a
 * column to `webhook_endpoint` and a table that references it,
 * `Version20261205225504` and `Version20261207120000` add columns to
 * `webhook_event`, and `Version20261208093500` adds columns to both
 * `webhook_event` and `webhook_endpoint`.
 *
 * Order: `webhook_endpoint` has foreign keys to `dmstr_api_configuration`
 * of dmstr/api-configuration-bundle, so that table must exist first. The
 * bundle ships no version comparator; Doctrine Migrations sorts all
 * registered migrations with its default `AlphabeticalComparator`, i.e. by
 * fully qualified class name, and `Dmstr\ApiConfiguration\Migrations\...`
 * sorts before `Dmstr\Webhook\Migrations\...` ("A" < "W") whatever the
 * timestamps. This test guards that order in the comparator and in the plan
 * `doctrine:migrations:migrate` executes; renaming either namespace or
 * installing a comparator that sorts by timestamp alone would break it.
 */
final class MigrationOrderTest extends KernelTestCase
{
    private const string NAMESPACE = 'Dmstr\\Webhook\\Migrations';
    /** Every migration of the bundle, in the order they must run. */
    private const array MIGRATIONS = [
        'Dmstr\\Webhook\\Migrations\\Version20261127220000',
        'Dmstr\\Webhook\\Migrations\\Version20261201180000',
        'Dmstr\\Webhook\\Migrations\\Version20261203182500',
        'Dmstr\\Webhook\\Migrations\\Version20261205225504',
        'Dmstr\\Webhook\\Migrations\\Version20261207120000',
        'Dmstr\\Webhook\\Migrations\\Version20261208093500',
    ];
    private const string API_CONFIGURATION_NAMESPACE = 'Dmstr\\ApiConfiguration\\Migrations\\';

    public function testNamespaceIsRegisteredWithThePackageDirectory(): void
    {
        $directories = $this->factory()->getConfiguration()->getMigrationDirectories();

        self::assertArrayHasKey(self::NAMESPACE, $directories);
        self::assertSame(realpath(\dirname(__DIR__, 3).'/migrations'), realpath($directories[self::NAMESPACE]));

        $files = array_map(static fn (string $file): string => basename($file, '.php'), glob($directories[self::NAMESPACE].'/Version*.php') ?: []);
        sort($files);
        $expected = array_map(static fn (string $migration): string => substr($migration, \strlen(self::NAMESPACE) + 1), self::MIGRATIONS);
        self::assertSame($expected, $files, 'Every migration of dmstr/webhook-bundle is listed.');
        foreach ($files as $file) {
            self::assertStringContainsString('namespace '.self::NAMESPACE.';', (string) file_get_contents($directories[self::NAMESPACE].'/'.$file.'.php'));
        }
    }

    public function testTheDefaultComparatorIsInUse(): void
    {
        self::assertInstanceOf(AlphabeticalComparator::class, $this->factory()->getVersionComparator());
    }

    public function testEveryApiConfigurationMigrationSortsBeforeTheWebhookTables(): void
    {
        $versions = $this->availableVersions();
        $apiConfiguration = array_values(array_filter($versions, static fn (string $version): bool => str_starts_with($version, self::API_CONFIGURATION_NAMESPACE)));
        self::assertNotSame([], $apiConfiguration, 'dmstr/api-configuration-bundle registers its migrations.');

        $comparator = $this->factory()->getVersionComparator();
        foreach (self::MIGRATIONS as $migration) {
            self::assertContains($migration, $versions);
            $webhook = array_search($migration, $versions, true);
            foreach ($apiConfiguration as $version) {
                self::assertLessThan($webhook, array_search($version, $versions, true), $version);
                self::assertLessThan(0, $comparator->compare(new Version($version), new Version($migration)), $version);
                self::assertGreaterThan(0, $comparator->compare(new Version($migration), new Version($version)), $version);
            }
        }
    }

    public function testTheBundleMigrationsRunInTimestampOrder(): void
    {
        $versions = $this->availableVersions();
        $positions = [];
        foreach (self::MIGRATIONS as $migration) {
            $position = array_search($migration, $versions, true);
            self::assertIsInt($position, $migration);
            $positions[] = $position;
        }

        $sorted = $positions;
        sort($sorted);
        self::assertSame($sorted, $positions);
    }

    public function testTheOrderComesFromTheClassNameNotTheTimestamp(): void
    {
        $comparator = new AlphabeticalComparator();

        // A later api-configuration timestamp still sorts first.
        self::assertLessThan(0, $comparator->compare(
            new Version(self::API_CONFIGURATION_NAMESPACE.'Version29991231235959'),
            new Version(self::MIGRATIONS[0]),
        ));
    }

    /**
     * The sorted list of all available migrations: the plan
     * `doctrine:migrations:migrate` executes.
     *
     * @return list<string>
     */
    private function availableVersions(): array
    {
        return array_map(
            static fn ($migration): string => (string) $migration->getVersion(),
            $this->factory()->getMigrationPlanCalculator()->getMigrations()->getItems(),
        );
    }

    private function factory(): DependencyFactory
    {
        self::bootKernel();
        /** @var DependencyFactory $factory */
        $factory = self::getContainer()->get('doctrine.migrations.dependency_factory');

        return $factory;
    }
}

// - revised 2026-12-03 (third migration: endpoint mode and webhook_route)
// - revised 2026-12-05 (fourth migration: start claim and event references)
// - revised 2026-12-07 (fifth migration: answer claim and attempt counter)
// - revised 2026-12-08 (sixth migration: route origin, filter attributes, classification claim, classifier rate limit)
