<?php

declare(strict_types=1);

namespace TrackingPlatform\Tests\Integration\Telemetry;

use DateTimeImmutable;
use TrackingPlatform\Auth\PdoAccountStore;
use TrackingPlatform\Devices\PdoDeviceRepository;
use TrackingPlatform\Shared\Database\MigrationRunnerFactory;
use TrackingPlatform\Telemetry\PdoTelemetryReadRepository;
use TrackingPlatform\Tests\Support\DatabaseTestCase;

final class TelemetrySettingsRepositoryTest extends DatabaseTestCase
{
    public function testSettingsAndExactModuleKeysSurviveDatabaseRoundTrip(): void
    {
        MigrationRunnerFactory::create($this->pdo, $this->tables, dirname(__DIR__, 3) . '/source/database/migrations')->apply();
        $now = new DateTimeImmutable('2026-10-15T12:00:00.000Z');
        $accounts = new PdoAccountStore($this->pdo, $this->tables);
        $user = $accounts->createPendingUser('settings@example.test', 'synthetic-hash', 'de', $now);
        $accounts->activateUser($user->id, $now);
        $device = (new PdoDeviceRepository($this->pdo, $this->tables))->insert($user->id, null, 'Settings fixture', null, $now);
        $repository = new PdoTelemetryReadRepository($this->pdo, $this->tables);
        $settings = ['threshold' => 3.5, 'nested' => ['exact' => true, 'limits' => [1, 2]]];

        $repository->saveOverrides($device->id, ['test_module' => ['enabled' => false, 'settings' => $settings]], $now);
        // JCS sorts object keys; list order and scalar types must still survive.
        self::assertSame(['enabled' => false, 'settings' => ['nested' => $settings['nested'], 'threshold' => 3.5]], $repository->overrides($device->id)['test_module']);

        $repository->saveOverrides($device->id, ['test_module' => ['enabled' => true, 'settings' => ['threshold' => 3.25]]], $now);
        self::assertSame(['enabled' => true, 'settings' => ['threshold' => 3.25]], $repository->overrides($device->id)['test_module']);
        $count = $this->pdo->query('SELECT COUNT(*) FROM ' . $this->tables->resolve('device_telemetry_module_overrides'));
        self::assertNotFalse($count);
        self::assertSame(1, (int) $count->fetchColumn());
        $keys = ['test_module', 'TEST_MODULE', 'test_module ', '1', str_repeat('🌍', 128)];
        $updates = [];
        foreach ($keys as $index => $key) {
            $updates[$key] = ['enabled' => $index % 2 === 0, 'settings' => ['threshold' => $index]];
        }
        $repository->saveOverrides($device->id, $updates, $now);
        $stored = $repository->overrides($device->id);
        self::assertCount(5, $stored);
        foreach ($keys as $index => $key) {
            self::assertSame(['enabled' => $index % 2 === 0, 'settings' => ['threshold' => $index]], $stored[$key]);
        }
    }
}
