<?php

declare(strict_types=1);

namespace TrackingPlatform\Tests\Integration\Database;

use DateTimeImmutable;
use DateTimeZone;
use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use TrackingPlatform\Auth\AccessPolicy;
use TrackingPlatform\Auth\PasswordService;
use TrackingPlatform\Auth\PdoAccessRepository;
use TrackingPlatform\Auth\PdoAccountStore;
use TrackingPlatform\Devices\DeviceDeletionService;
use TrackingPlatform\Devices\DeviceService;
use TrackingPlatform\Devices\PdoDeviceRepository;
use TrackingPlatform\Devices\PdoDeviceTrackConfigurationRepository;
use TrackingPlatform\Shared\Config\LimitsConfig;
use TrackingPlatform\Shared\Database\MigrationRunnerFactory;
use TrackingPlatform\Shared\Database\SchemaInspector;
use TrackingPlatform\Tests\Support\DatabaseTestCase;
use TrackingPlatform\Tests\Support\FrozenClock;

final class IncrementalTrackingMigrationTest extends DatabaseTestCase
{
    public function testFreshTrackingSchemaMatchesItsForeignKeyContract(): void
    {
        $source = dirname(__DIR__, 3) . '/source/database';
        $runner = MigrationRunnerFactory::create($this->pdo, $this->tables, $source . '/migrations');
        self::assertSame(['0.2.0', '0.2.1'], array_column($runner->apply()->executed, 'version'));
        $expected = require $source . '/known-schema.php';
        $inspector = new SchemaInspector($this->tables);
        foreach ($expected['0.2.1'] as $name => $fingerprint) {
            self::assertSame($fingerprint, $inspector->read($this->pdo, $name)->fingerprint(), $name);
        }
    }

    public function testUpgradeFrom020To021CreatesDeviceTrackConfigurationAndDeletesWithDevice(): void
    {
        $source = dirname(__DIR__, 3) . '/source/database';
        $schema = require $source . '/known-schema.php';
        $steps = require $source . '/known-schema-steps.php';
        self::assertIsArray($schema);
        self::assertIsArray($steps);
        self::assertIsArray($schema['0.2.0'] ?? null);
        self::assertIsArray($steps['0.2.0'] ?? null);
        self::assertIsArray($schema['0.2.1'] ?? null);
        self::assertIsString($schema['0.2.1']['device_track_configuration'] ?? null);

        $tempDir = sys_get_temp_dir() . '/tracking-upgrade-021-' . bin2hex(random_bytes(8));
        $migrationsDir = $tempDir . '/migrations';
        $metadataDir = $tempDir . '/metadata';
        self::assertTrue(mkdir($migrationsDir, 0700, true));
        self::assertTrue(mkdir($metadataDir, 0700, true));
        try {
            self::assertTrue(copy($source . '/migrations/0.2.0.sql.php', $migrationsDir . '/0.2.0.sql.php'));
            file_put_contents(
                $metadataDir . '/known-schema.php',
                "<?php\ndeclare(strict_types=1);\nreturn " . var_export(['0.2.0' => $schema['0.2.0']], true) . ";\n",
            );
            file_put_contents(
                $metadataDir . '/known-schema-steps.php',
                "<?php\ndeclare(strict_types=1);\nreturn " . var_export(['0.2.0' => $steps['0.2.0']], true) . ";\n",
            );

            $runner020 = MigrationRunnerFactory::create(
                $this->pdo,
                $this->tables,
                $migrationsDir,
                knownSchemaPath: $metadataDir . '/known-schema.php',
            );
            self::assertSame(['0.2.0'], array_column($runner020->apply()->executed, 'version'));

            $now = new DateTimeImmutable('2026-10-15 12:00:00.000', new DateTimeZone('UTC'));
            $accounts = new PdoAccountStore($this->pdo, $this->tables);
            $passwords = new PasswordService(str_repeat('p', 32), false);
            $userId = $accounts->activateUser(
                $accounts->createPendingUser('upgrade-021@example.test', $passwords->hash('upgrade password 12'), 'de', $now)->id,
                $now,
            )->id;
            $repository = new PdoDeviceRepository($this->pdo, $this->tables);
            $devices = new DeviceService(
                $repository,
                new AccessPolicy(new PdoAccessRepository($this->pdo, $this->tables)),
                $accounts,
                new DeviceDeletionService($repository),
                new LimitsConfig(10, 100),
                new FrozenClock($now),
            );
            $device = $devices->create($userId, $userId, 'Upgrade device');

            self::assertTrue(copy($source . '/migrations/0.2.1.sql.php', $migrationsDir . '/0.2.1.sql.php'));
            self::assertTrue(copy($source . '/known-schema.php', $metadataDir . '/known-schema.php'));
            self::assertTrue(copy($source . '/known-schema-steps.php', $metadataDir . '/known-schema-steps.php'));

            $runner021 = MigrationRunnerFactory::create(
                $this->pdo,
                $this->tables,
                $migrationsDir,
                knownSchemaPath: $metadataDir . '/known-schema.php',
            );
            self::assertSame(['0.2.1'], array_column($runner021->apply()->executed, 'version'));

            $inspector = new SchemaInspector($this->tables);
            self::assertSame(
                $schema['0.2.1']['device_track_configuration'],
                $inspector->read($this->pdo, 'device_track_configuration')->fingerprint(),
            );

            $configRepo = new PdoDeviceTrackConfigurationRepository($this->pdo, $this->tables);
            $configRepo->save($device->id, 300, 25.0, 150.0, $now);
            $count = $this->pdo->prepare('SELECT COUNT(*) FROM ' . $this->tables->resolve('device_track_configuration') . ' WHERE device_id = ?');
            $count->execute([$device->id]);
            self::assertSame(1, (int) $count->fetchColumn());

            self::assertTrue($repository->deleteAggregate($device->id));
            $count->execute([$device->id]);
            self::assertSame(0, (int) $count->fetchColumn());
        } finally {
            $iterator = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($tempDir, FilesystemIterator::SKIP_DOTS),
                RecursiveIteratorIterator::CHILD_FIRST,
            );
            foreach ($iterator as $file) {
                /** @var \SplFileInfo $file */
                $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
            }
            @rmdir($tempDir);
        }
    }
}
