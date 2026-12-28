<?php

declare(strict_types=1);

namespace TrackingPlatform\Tests\Unit\Telemetry;

use PHPUnit\Framework\TestCase;
use TrackingPlatform\Telemetry\TelemetryModuleRegistry;
use TrackingPlatform\Telemetry\Modules\AuditThresholdModule;
use TrackingPlatform\Shared\Logging\FileLogger;
use TrackingPlatform\Shared\Storage\ProtectedFileStore;

final class TelemetryModuleTest extends TestCase
{
    public function testModuleKeysPreserveCaseWhitespaceNumbersAndTheUnicodeLimit(): void
    {
        $fixtures = dirname(__DIR__, 2) . '/fixtures/telemetry';
        require_once $fixtures . '/AuditThresholdModule.php';
        try {
            foreach (['test_key', 'TEST_KEY', 'test_key ', '1', str_repeat('🌍', 128)] as $key) {
                AuditThresholdModule::$moduleKey = $key;
                $module = (new TelemetryModuleRegistry($fixtures))->find($key);
                self::assertNotNull($module);
                self::assertSame($key, $module->key());
            }
        } finally {
            AuditThresholdModule::$moduleKey = 'audit_threshold';
        }
    }

    public function testInvalidModuleKeysAreSkippedAndLoggedWithoutTheKeyBytes(): void
    {
        $fixtures = dirname(__DIR__, 2) . '/fixtures/telemetry';
        require_once $fixtures . '/AuditThresholdModule.php';
        $directory = sys_get_temp_dir() . '/tracking-module-key-' . bin2hex(random_bytes(8));
        self::assertTrue(mkdir($directory, 0700));
        $store = new ProtectedFileStore($directory);
        $logger = new FileLogger($store, 'debug');
        try {
            foreach (['', str_repeat('x', 129), str_repeat('🌍', 129), "\xC3\x28", "key\0suffix", "key\nsuffix"] as $key) {
                AuditThresholdModule::$moduleKey = $key;
                self::assertSame([], (new TelemetryModuleRegistry($fixtures, $logger))->all());
            }
            $logs = glob($directory . '/application-????-??-??.php');
            self::assertIsArray($logs);
            self::assertCount(1, $logs);
            $payload = $store->read(basename($logs[0]));
            self::assertSame(6, substr_count($payload, 'module_key'));
            self::assertStringContainsString('AuditThresholdModule', $payload);
            self::assertStringNotContainsString('suffix', $payload);
            self::assertStringNotContainsString(str_repeat('x', 129), $payload);
        } finally {
            AuditThresholdModule::$moduleKey = 'audit_threshold';
            foreach (glob($directory . '/*') ?: [] as $file) {
                unlink($file);
            }
            rmdir($directory);
        }
    }

    public function testRegistryDiscoversExactlyTheThreeMvpModules(): void
    {
        $registry = new TelemetryModuleRegistry();

        self::assertSame(['gnss_fix', 'signal_dbm', 'tracker_voltage'], array_keys($registry->all()));
        self::assertSame('1', $registry->find('tracker_voltage')?->version());
        foreach ($registry->all() as $module) {
            self::assertFalse($module->supportsWarnings());
        }
    }

    public function testTrackerVoltageRejectsStringsAndNegativeValues(): void
    {
        $module = (new TelemetryModuleRegistry())->find('tracker_voltage');
        self::assertNotNull($module);
        self::assertTrue($module->parse(3.42)->isValid());
        self::assertSame('null', $module->parse(null)->status);
        self::assertSame('invalid', $module->parse('3.42')->status);
        self::assertSame('invalid', $module->parse(-1)->status);
    }

    public function testSignalAndGnssModulesUseTheirExactWireTypes(): void
    {
        $registry = new TelemetryModuleRegistry();
        $signal = $registry->find('signal_dbm');
        $gnss = $registry->find('gnss_fix');
        self::assertNotNull($signal);
        self::assertNotNull($gnss);
        self::assertTrue($signal->parse(-83)->isValid());
        self::assertSame('invalid', $signal->parse(0)->status);
        self::assertTrue($gnss->parse(false)->isValid());
        self::assertSame('invalid', $gnss->parse(0)->status);
    }
}
