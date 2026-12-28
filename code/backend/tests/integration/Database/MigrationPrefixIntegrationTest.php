<?php

declare(strict_types=1);

namespace TrackingPlatform\Tests\Integration\Database;

use PDO;
use TrackingPlatform\Shared\Database\MigrationRunnerFactory;
use TrackingPlatform\Shared\Database\TableNameResolver;
use TrackingPlatform\Tests\Support\DatabaseTestCase;

final class MigrationPrefixIntegrationTest extends DatabaseTestCase
{
    /** @var list<string> */
    private const PREFIXES = ['tp_', 'qa_'];

    /** @var list<string> */
    private const APPLICATION_TABLES = [
        'apn_data_releases',
        'apn_data_assignments',
        'device_apn_data_state',
        'activities',
        'activity_positions',
        'devices',
        'device_access_grants',
        'device_commands',
        'device_debug_configuration',
        'device_firmware_state',
        'device_hardware_state',
        'device_share_links',
        'device_telemetry_module_overrides',
        'device_tokens',
        'device_track_configuration',
        'firmware_releases',
        'firmware_update_assignments',
        'motion_events',
        'positions',
        'position_conflicts',
        'rate_limit_buckets',
        'rate_limit_events',
        'tracking_recompute_jobs',
        'tracking_adjustment_members',
        'tracking_adjustment_inputs',
        'tracking_adjustment_sources',
        'tracking_device_progress',
        'tracking_motion_checkpoints',
        'tracks',
        'track_adjustments',
        'track_positions',
        'users',
        'user_email_change_tokens',
        'user_email_verification_tokens',
        'user_legal_consents',
        'user_password_reset_tokens',
        'user_roles',
        'user_sessions',
        'device_types',
    ];

    protected function setUp(): void
    {
        parent::setUp();
        foreach (self::PREFIXES as $prefix) {
            $this->dropPrefix($prefix);
        }
    }

    protected function tearDown(): void
    {
        try {
            if (isset($this->pdo)) {
                foreach (self::PREFIXES as $prefix) {
                    $this->dropPrefix($prefix);
                }
            }
        } finally {
            parent::tearDown();
        }
    }

    public function testFreshMigrationsRespectTpAndQaPrefixForeignKeysAndCollation(): void
    {
        $directory = dirname(__DIR__, 3) . '/source/database/migrations';
        foreach (self::PREFIXES as $prefix) {
            $tables = new TableNameResolver($prefix);
            $first = MigrationRunnerFactory::create($this->pdo, $tables, $directory)->apply();
            self::assertCount(2, $first->executed, $prefix);
            self::assertSame([], MigrationRunnerFactory::create($this->pdo, $tables, $directory)->apply()->executed, $prefix);

            $this->assertSchemaTables($prefix);
            $this->assertDeviceTypeSchema($prefix);
            $this->assertTrackPositionOrderIndex($prefix);
            $this->assertForeignKeysStayWithinPrefix($prefix);
        }
    }

    private function assertTrackPositionOrderIndex(string $prefix): void
    {
        $indexes = $this->pdo->prepare('SELECT COLUMN_NAME, NON_UNIQUE FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=? AND INDEX_NAME=? ORDER BY SEQ_IN_INDEX');
        $indexes->execute([$prefix . 'track_positions', 'idx_track_positions_order']);
        $rows = $indexes->fetchAll(PDO::FETCH_ASSOC);
        self::assertSame(['track_id', 'position_order', 'position_id'], array_column($rows, 'COLUMN_NAME'), $prefix);
        self::assertSame([1, 1, 1], array_map('intval', array_column($rows, 'NON_UNIQUE')), $prefix);
    }

    private function assertDeviceTypeSchema(string $prefix): void
    {
        $deviceTypes = $prefix . 'device_types';
        $devices = $prefix . 'devices';
        $tables = $this->pdo->prepare('SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN (?, ?) ORDER BY TABLE_NAME');
        $tables->execute([$deviceTypes, $prefix . 'vehicles']);
        self::assertSame([$deviceTypes], $tables->fetchAll(PDO::FETCH_COLUMN), $prefix);

        $columns = $this->pdo->prepare('SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? ORDER BY ORDINAL_POSITION');
        $columns->execute([$devices]);
        $deviceColumns = $columns->fetchAll(PDO::FETCH_COLUMN);
        self::assertContains('device_type_id', $deviceColumns, $prefix);
        self::assertNotContains('vehicle_id', $deviceColumns, $prefix);

        $indexes = $this->pdo->prepare('SELECT INDEX_NAME FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN (?, ?)');
        $indexes->execute([$deviceTypes, $devices]);
        $indexNames = $indexes->fetchAll(PDO::FETCH_COLUMN);
        self::assertContains('idx_device_types_owner', $indexNames, $prefix);
        self::assertContains('idx_devices_device_type', $indexNames, $prefix);
        self::assertNotContains('idx_vehicles_owner', $indexNames, $prefix);
        self::assertNotContains('idx_devices_vehicle', $indexNames, $prefix);

        $foreignKeys = $this->pdo->prepare('SELECT CONSTRAINT_NAME, REFERENCED_TABLE_NAME FROM information_schema.KEY_COLUMN_USAGE WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME IN (?, ?) AND REFERENCED_TABLE_NAME IS NOT NULL');
        $foreignKeys->execute([$deviceTypes, $devices]);
        $foreignKeyNames = [];
        while (($row = $foreignKeys->fetch(PDO::FETCH_ASSOC)) !== false) {
            if (is_array($row) && is_string($row['CONSTRAINT_NAME'] ?? null) && is_string($row['REFERENCED_TABLE_NAME'] ?? null)) {
                $foreignKeyNames[$row['CONSTRAINT_NAME']] = $row['REFERENCED_TABLE_NAME'];
            }
        }
        self::assertSame($prefix . 'device_types', $foreignKeyNames[$prefix . 'fk_devices_device_type'] ?? null, $prefix);
        self::assertSame($prefix . 'users', $foreignKeyNames[$prefix . 'fk_device_types_owner'] ?? null, $prefix);
        self::assertArrayNotHasKey('fk_devices_vehicle', $foreignKeyNames, $prefix);
        self::assertArrayNotHasKey('fk_vehicles_owner', $foreignKeyNames, $prefix);
    }

    private function assertSchemaTables(string $prefix): void
    {
        $statement = $this->pdo->query('SELECT TABLE_NAME, ENGINE, TABLE_COLLATION FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE()');
        if ($statement === false) {
            self::fail('The information_schema table query failed.');
        }
        $byName = [];
        while (($row = $statement->fetch(PDO::FETCH_ASSOC)) !== false) {
            if (!is_array($row) || !is_string($row['TABLE_NAME'] ?? null)) {
                self::fail('The information_schema table row is invalid.');
            }
            $name = $row['TABLE_NAME'];
            if (str_starts_with($name, $prefix)) {
                $byName[$name] = $row;
            }
        }

        $expected = array_map(static fn(string $name): string => $prefix . $name, self::APPLICATION_TABLES);
        $expected[] = $prefix . 'schema_migrations';
        $expected[] = $prefix . 'schema_migration_steps';
        sort($expected);
        $actual = array_keys($byName);
        sort($actual);
        self::assertSame($expected, $actual, $prefix);
        foreach ($byName as $name => $row) {
            self::assertSame('InnoDB', $row['ENGINE'] ?? null, $name);
            self::assertSame('utf8mb4_unicode_ci', $row['TABLE_COLLATION'] ?? null, $name);
        }
    }

    private function assertForeignKeysStayWithinPrefix(string $prefix): void
    {
        $statement = $this->pdo->query('SELECT TABLE_NAME, REFERENCED_TABLE_NAME, CONSTRAINT_NAME FROM information_schema.KEY_COLUMN_USAGE WHERE TABLE_SCHEMA = DATABASE() AND REFERENCED_TABLE_NAME IS NOT NULL');
        if ($statement === false) {
            self::fail('The information_schema foreign-key query failed.');
        }
        $count = 0;
        while (($row = $statement->fetch(PDO::FETCH_ASSOC)) !== false) {
            if (!is_array($row) || !is_string($row['TABLE_NAME'] ?? null) || !is_string($row['REFERENCED_TABLE_NAME'] ?? null) || !is_string($row['CONSTRAINT_NAME'] ?? null)) {
                self::fail('The information_schema foreign-key row is invalid.');
            }
            if (!str_starts_with($row['TABLE_NAME'], $prefix)) {
                continue;
            }
            $count++;
            self::assertTrue(str_starts_with($row['REFERENCED_TABLE_NAME'], $prefix), $row['TABLE_NAME']);
            self::assertTrue(str_starts_with($row['CONSTRAINT_NAME'], $prefix), $row['CONSTRAINT_NAME']);
        }
        self::assertGreaterThan(0, $count, $prefix);
    }

    private function dropPrefix(string $prefix): void
    {
        $statement = $this->pdo->query('SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE()');
        if ($statement === false) {
            throw new \RuntimeException('The cleanup table query failed.');
        }
        $names = [];
        foreach ($statement->fetchAll(PDO::FETCH_COLUMN) as $name) {
            if (is_string($name) && str_starts_with($name, $prefix) && preg_match('/\A[a-z][a-z0-9_]*\z/D', $name) === 1) {
                $names[] = $name;
            }
        }
        $this->pdo->exec('SET FOREIGN_KEY_CHECKS = 0');
        try {
            foreach ($names as $name) {
                $this->pdo->exec('DROP TABLE `' . $name . '`');
            }
        } finally {
            $this->pdo->exec('SET FOREIGN_KEY_CHECKS = 1');
        }
    }
}
