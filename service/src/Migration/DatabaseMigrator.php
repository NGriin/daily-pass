<?php

declare(strict_types=1);

namespace DailyPass\Migration;

use DailyPass\Migrations\Version20261201000100;
use DailyPass\Migrations\Version20261201000200;
use DailyPass\Migrations\Version20261201000300;
use Doctrine\DBAL\Connection;
use Doctrine\Migrations\Configuration\Connection\ExistingConnection;
use Doctrine\Migrations\Configuration\Migration\ConfigurationArray;
use Doctrine\Migrations\DependencyFactory;
use Doctrine\Migrations\Metadata\Storage\MetadataStorage;
use Doctrine\Migrations\MigratorConfiguration;
use Doctrine\Migrations\Version\Direction;
use Doctrine\Migrations\Version\ExecutionResult;
use Doctrine\Migrations\Version\Version;

final readonly class DatabaseMigrator
{
    private const LEGACY_VERSIONS = [
        '10-subscriptions.sql' => Version20261201000100::class,
        '20-billing.sql' => Version20261201000200::class,
        '30-outbox.sql' => Version20261201000300::class,
    ];

    public function __construct(private Connection $db) {}

    /** @return list<string> Newly executed migration versions. */
    public function migrate(): array
    {
        return $this->db->transactional(function (): array {
            // Share the original runner's lock during a rolling upgrade.
            $this->db->fetchOne('SELECT pg_advisory_xact_lock(1121, 5678)');
            $doctrine = DependencyFactory::fromConnection(
                new ConfigurationArray(['migrations_paths' => ['DailyPass\\Migrations' => dirname(__DIR__, 2).'/migrations']]),
                new ExistingConnection($this->db)
            );
            $metadata = $doctrine->getMetadataStorage();
            $hasLegacyHistory = $this->db->fetchOne(
                "SELECT 1 WHERE to_regclass('migrations') IS NOT NULL AND to_regclass('doctrine_migration_versions') IS NULL"
            ) !== false;
            $metadata->ensureInitialized();
            if ($hasLegacyHistory) {
                $this->importLegacyVersions($metadata);
            }

            $versions = [];
            foreach ($doctrine->getMigrationStatusCalculator()->getNewMigrations()->getItems() as $migration) {
                $versions[] = $migration->getVersion();
            }
            $plan = $doctrine->getMigrationPlanCalculator()->getPlanForVersions($versions, Direction::UP);
            return array_keys($doctrine->getMigrator()->migrate($plan, new MigratorConfiguration()));
        });
    }

    private function importLegacyVersions(MetadataStorage $metadata): void
    {
        foreach ($this->db->fetchFirstColumn('SELECT name FROM migrations') as $name) {
            if (isset(self::LEGACY_VERSIONS[$name])) {
                $metadata->complete(new ExecutionResult(new Version(self::LEGACY_VERSIONS[$name])));
            }
        }
    }
}
