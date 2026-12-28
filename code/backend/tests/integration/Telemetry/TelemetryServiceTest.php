<?php

declare(strict_types=1);

namespace TrackingPlatform\Tests\Integration\Telemetry;

use DateTimeImmutable;
use TrackingPlatform\Auth\AccessPolicy;
use TrackingPlatform\Auth\PasswordService;
use TrackingPlatform\Auth\PdoAccessRepository;
use TrackingPlatform\Auth\PdoAccountStore;
use TrackingPlatform\Devices\DeviceDeletionService;
use TrackingPlatform\Devices\DeviceService;
use TrackingPlatform\Devices\PdoDeviceRepository;
use TrackingPlatform\Positions\IngestService;
use TrackingPlatform\Positions\PdoPositionRepository;
use TrackingPlatform\Shared\Config\LimitsConfig;
use TrackingPlatform\Shared\Database\MigrationRunnerFactory;
use TrackingPlatform\Shared\Logging\FileLogger;
use TrackingPlatform\Shared\Security\TokenService;
use TrackingPlatform\Shared\Storage\ProtectedFileStore;
use TrackingPlatform\Telemetry\Modules\AuditThresholdModule;
use TrackingPlatform\Telemetry\PdoTelemetryReadRepository;
use TrackingPlatform\Telemetry\TelemetryModuleRegistry;
use TrackingPlatform\Telemetry\TelemetryService;
use TrackingPlatform\Tests\Support\DatabaseTestCase;
use TrackingPlatform\Tests\Support\FrozenClock;

require_once dirname(__DIR__, 2) . '/fixtures/telemetry/AuditThresholdModule.php';

final class TelemetryServiceTest extends DatabaseTestCase
{
    private DeviceService $devices;
    private AccessPolicy $access;
    private PdoTelemetryReadRepository $repository;
    private FrozenClock $clock;
    private int $owner;
    private int $device;
    private string $token;
    private string $logDirectory;

    protected function setUp(): void
    {
        parent::setUp();
        MigrationRunnerFactory::create($this->pdo, $this->tables, dirname(__DIR__, 3) . '/source/database/migrations')->apply();
        $this->clock = new FrozenClock(new DateTimeImmutable('2026-10-15T12:00:00Z'));
        $accounts = new PdoAccountStore($this->pdo, $this->tables);
        $this->owner = $accounts->createPendingUser('telemetry-audit@example.test', 'unused synthetic hash', 'de', $this->clock->now())->id;
        $accounts->activateUser($this->owner, $this->clock->now());
        $repository = new PdoDeviceRepository($this->pdo, $this->tables);
        $this->access = new AccessPolicy(new PdoAccessRepository($this->pdo, $this->tables));
        $this->devices = new DeviceService($repository, $this->access, $accounts, new DeviceDeletionService($repository), new LimitsConfig(10, 100), $this->clock);
        $this->device = $this->devices->create($this->owner, $this->owner, 'Telemetry audit')->id;
        $this->token = (new TokenService())->generate('dvt_');
        $this->devices->importToken($this->owner, $this->device, $this->token);
        $this->repository = new PdoTelemetryReadRepository($this->pdo, $this->tables);
        $this->logDirectory = sys_get_temp_dir() . '/tracking-telemetry-audit-' . bin2hex(random_bytes(8));
        mkdir($this->logDirectory, 0700);
    }

    protected function tearDown(): void
    {
        AuditThresholdModule::$failParsing = false;
        AuditThresholdModule::$failMetadata = false;
        AuditThresholdModule::$warningsSupported = true;
        if (isset($this->logDirectory)) {
            foreach (glob($this->logDirectory . '/*') ?: [] as $file) {
                unlink($file);
            }
            rmdir($this->logDirectory);
        }
        parent::tearDown();
    }

    public function testNumericUnknownKeysRemainRawAndDoNotBreakKnownTelemetry(): void
    {
        $this->ingest('{"1":42,"tracker_voltage":3.4,"gnss_fix":null,"signal_dbm":"-83"}');
        $service = new TelemetryService($this->devices, $this->repository, new TelemetryModuleRegistry(), $this->access);
        $readings = $service->latestForUser($this->owner, $this->device);
        self::assertSame(['tracker_voltage'], array_column($readings, 'key'));
        self::assertSame(3.4, $readings[0]->parsed->value);
        $raw = $this->repository->latest($this->device)?->raw;
        self::assertNotNull($raw);
        self::assertSame(42, $raw->{'1'});
        self::assertNull($raw->gnss_fix);
        self::assertSame('-83', $raw->signal_dbm);
    }

    public function testMissingOverridesUseModuleDefaultsAndDisabledModulesDoNotParse(): void
    {
        $this->ingest('{"audit_threshold":1.2}');
        $service = $this->customService();
        self::assertSame(['below' => 2.5], $service->settingsForUser($this->owner, $this->device)[0]['settings']);
        $readings = $service->latestForUser($this->owner, $this->device);
        self::assertCount(1, $readings);
        self::assertSame('audit_low', $readings[0]->warning?->messageKey);
        $service->updateAllSettings($this->owner, $this->device, ['audit_threshold' => ['enabled' => true, 'settings' => ['below' => 1.0]]], $this->clock->now());
        self::assertNull($service->latestForUser($this->owner, $this->device)[0]->warning);
        $service->updateAllSettings($this->owner, $this->device, ['audit_threshold' => ['enabled' => false, 'settings' => ['below' => 1.0]]], $this->clock->now());
        AuditThresholdModule::$failParsing = true;
        self::assertSame([], $service->latestForUser($this->owner, $this->device));
        self::assertSame([], glob($this->logDirectory . '/*.php') ?: []);
    }

    public function testKnownMeasurementTimeTakesPriorityOverArrivalAndTimelessData(): void
    {
        $ingest = new IngestService(new PdoPositionRepository($this->pdo, $this->tables));
        $service = $this->customService();
        $recording = str_repeat('a', 32);
        foreach ([
            [null, 1, 1.0, 1.0],
            [null, 2, 1.1, 1.1],
            ['2026-10-15T12:00:00.000Z', null, 3.0, 3.0],
            ['2026-10-15T11:00:00.000Z', null, 0.5, 3.0],
            [null, 3, 0.1, 3.0],
        ] as $index => [$measuredAt, $sequence, $value, $expected]) {
            $point = ['timestamp' => $measuredAt, 'latitude' => null, 'longitude' => null, 'telemetry' => ['audit_threshold' => $value]];
            if ($sequence !== null) {
                $point['recording_id'] = $recording;
                $point['sequence'] = $sequence;
            }
            self::assertSame(200, $ingest->ingest($this->token, self::positionBatch(json_encode([$point], JSON_THROW_ON_ERROR)), $this->clock->now()->modify('+' . $index . ' minutes'))->status);
            $displayed = $service->latestForUser($this->owner, $this->device)[0]->parsed->value;
            self::assertIsNumeric($displayed);
            self::assertSame($expected, (float) $displayed);
        }
    }

    public function testWarningsSurviveMissingValuesAndClearWithNewerValidMeasurements(): void
    {
        $ingest = new IngestService(new PdoPositionRepository($this->pdo, $this->tables));
        $service = $this->customService();
        foreach ([
            ['audit_threshold' => 1.2],
            ['audit_threshold' => null],
            ['different_field' => true],
            ['audit_threshold' => 'invalid'],
        ] as $index => $values) {
            $at = $this->clock->now()->modify('+' . $index . ' minutes');
            $point = ['timestamp' => $at->format('Y-m-d\TH:i:s.v\Z'), 'latitude' => null, 'longitude' => null, 'telemetry' => $values];
            self::assertSame(200, $ingest->ingest($this->token, self::positionBatch(json_encode([$point], JSON_THROW_ON_ERROR)), $at)->status);
            $warnings = $service->warningsForUser($this->owner, $this->device);
            self::assertCount(1, $warnings);
            self::assertSame('audit_low', $warnings[0]->messageKey);
            if ($index > 0) {
                $retained = $service->latestForUser($this->owner, $this->device);
                self::assertCount(1, $retained);
                self::assertSame(1.2, $retained[0]->parsed->value);
                self::assertSame('2026-10-15T12:00:00.000Z', $retained[0]->measuredAt?->format('Y-m-d\TH:i:s.v\Z'));
                self::assertSame('2026-10-15T12:00:00.000Z', $retained[0]->receivedAt->format('Y-m-d\TH:i:s.v\Z'));
            }
        }
        $service->updateAllSettings($this->owner, $this->device, ['audit_threshold' => ['enabled' => false, 'settings' => ['below' => 2.5]]], $this->clock->now());
        AuditThresholdModule::$failParsing = true;
        self::assertSame([], $service->warningsForUser($this->owner, $this->device));
        AuditThresholdModule::$failParsing = false;
        $service->updateAllSettings($this->owner, $this->device, ['audit_threshold' => ['enabled' => true, 'settings' => ['below' => 2.5]]], $this->clock->now());
        self::assertCount(1, $service->warningsForUser($this->owner, $this->device));
        $point = ['timestamp' => '2026-10-15T12:04:00.000Z', 'latitude' => null, 'longitude' => null, 'telemetry' => ['audit_threshold' => 3.0]];
        self::assertSame(200, $ingest->ingest($this->token, self::positionBatch(json_encode([$point], JSON_THROW_ON_ERROR)), $this->clock->now()->modify('+4 minutes'))->status);
        self::assertSame([], $service->warningsForUser($this->owner, $this->device));
        $updated = $service->latestForUser($this->owner, $this->device);
        self::assertCount(1, $updated);
        self::assertIsNumeric($updated[0]->parsed->value);
        self::assertSame(3.0, (float) $updated[0]->parsed->value);
        self::assertSame('2026-10-15T12:04:00.000Z', $updated[0]->measuredAt?->format('Y-m-d\TH:i:s.v\Z'));
        $point['timestamp'] = '2026-10-15T11:00:00.000Z';
        $point['telemetry']['audit_threshold'] = 0.1;
        self::assertSame(200, $ingest->ingest($this->token, self::positionBatch(json_encode([$point], JSON_THROW_ON_ERROR)), $this->clock->now()->modify('+5 minutes'))->status);
        self::assertSame([], $service->warningsForUser($this->owner, $this->device));
        $afterBackfill = $service->latestForUser($this->owner, $this->device);
        self::assertCount(1, $afterBackfill);
        self::assertIsNumeric($afterBackfill[0]->parsed->value);
        self::assertSame(3.0, (float) $afterBackfill[0]->parsed->value);
        self::assertSame('2026-10-15T12:04:00.000Z', $afterBackfill[0]->measuredAt?->format('Y-m-d\TH:i:s.v\Z'));
        self::assertSame([], glob($this->logDirectory . '/*.php') ?: []);
    }

    public function testWarningLookupCrossesRawValuePagesAndFallsBackToTimelessValues(): void
    {
        $points = [['timestamp' => null, 'recording_id' => str_repeat('b', 32), 'sequence' => 1, 'latitude' => null, 'longitude' => null, 'telemetry' => ['audit_threshold' => 1.0]]];
        for ($index = 1; $index <= 36; ++$index) {
            $points[] = ['timestamp' => $this->clock->now()->modify('+' . $index . ' seconds')->format('Y-m-d\TH:i:s.v\Z'), 'latitude' => null, 'longitude' => null, 'telemetry' => ['audit_threshold' => 'invalid']];
        }
        $ingest = new IngestService(new PdoPositionRepository($this->pdo, $this->tables));
        self::assertSame(200, $ingest->ingest($this->token, self::positionBatch(json_encode($points, JSON_THROW_ON_ERROR)), $this->clock->now())->status);
        $timeless = [];
        for ($sequence = 2; $sequence <= 22; ++$sequence) {
            $timeless[] = ['timestamp' => null, 'recording_id' => str_repeat('b', 32), 'sequence' => $sequence, 'latitude' => null, 'longitude' => null, 'telemetry' => ['audit_threshold' => 'invalid']];
        }
        self::assertSame(200, $ingest->ingest($this->token, self::positionBatch(json_encode($timeless, JSON_THROW_ON_ERROR)), $this->clock->now()->modify('+1 minute'))->status);
        $service = $this->customService();
        $warnings = $service->warningsForUser($this->owner, $this->device);
        self::assertCount(1, $warnings);
        self::assertSame('audit_low', $warnings[0]->messageKey);
        self::assertSame('Testwert zu niedrig', \TrackingPlatform\Shared\I18n\Translator::translate($warnings[0]->messageKey, 'de'));
        self::assertSame('Test value too low', \TrackingPlatform\Shared\I18n\Translator::translate($warnings[0]->messageKey, 'en'));
        $fallback = $service->latestForUser($this->owner, $this->device);
        self::assertCount(1, $fallback);
        self::assertIsNumeric($fallback[0]->parsed->value);
        self::assertSame(1.0, (float) $fallback[0]->parsed->value);
        self::assertNull($fallback[0]->measuredAt);
        self::assertSame($this->clock->now()->format('Y-m-d\TH:i:s.v\Z'), $fallback[0]->receivedAt->format('Y-m-d\TH:i:s.v\Z'));
    }

    public function testLatestForUserRetainsPerMetricValidValuesWithDistinctTimestamps(): void
    {
        $ingest = new IngestService(new PdoPositionRepository($this->pdo, $this->tables));
        $service = new TelemetryService($this->devices, $this->repository, new TelemetryModuleRegistry(), $this->access);
        $t0 = $this->clock->now();
        $t5 = $t0->modify('+5 minutes');
        $t10 = $t0->modify('+10 minutes');
        $points = [
            [
                'timestamp' => $t0->format('Y-m-d\TH:i:s.v\Z'),
                'latitude' => null,
                'longitude' => null,
                'telemetry' => ['tracker_voltage' => 4.10, 'gnss_fix' => true, 'signal_dbm' => -83],
            ],
            [
                'timestamp' => $t5->format('Y-m-d\TH:i:s.v\Z'),
                'latitude' => null,
                'longitude' => null,
                'telemetry' => ['tracker_voltage' => 4.05, 'gnss_fix' => false, 'signal_dbm' => null],
            ],
            [
                'timestamp' => null,
                'recording_id' => str_repeat('c', 32),
                'sequence' => 1,
                'latitude' => null,
                'longitude' => null,
                'telemetry' => ['signal_dbm' => -91],
            ],
        ];
        self::assertSame(200, $ingest->ingest($this->token, self::positionBatch(json_encode($points, JSON_THROW_ON_ERROR)), $t10)->status);
        $byKey = [];
        foreach ($service->latestForUser($this->owner, $this->device) as $reading) {
            $byKey[$reading->key] = $reading;
        }
        self::assertSame(['gnss_fix', 'signal_dbm', 'tracker_voltage'], array_keys($byKey));
        self::assertSame(4.05, $byKey['tracker_voltage']->parsed->value);
        self::assertSame($t5->format('Y-m-d\TH:i:s.v\Z'), $byKey['tracker_voltage']->measuredAt?->format('Y-m-d\TH:i:s.v\Z'));
        self::assertSame($t10->format('Y-m-d\TH:i:s.v\Z'), $byKey['tracker_voltage']->receivedAt->format('Y-m-d\TH:i:s.v\Z'));
        self::assertFalse($byKey['gnss_fix']->parsed->value);
        self::assertSame($t5->format('Y-m-d\TH:i:s.v\Z'), $byKey['gnss_fix']->measuredAt?->format('Y-m-d\TH:i:s.v\Z'));
        self::assertSame(-83.0, $byKey['signal_dbm']->parsed->value);
        self::assertSame($t0->format('Y-m-d\TH:i:s.v\Z'), $byKey['signal_dbm']->measuredAt?->format('Y-m-d\TH:i:s.v\Z'));
    }

    public function testModuleWithoutWarningsDoesNotReadHistoricalValues(): void
    {
        AuditThresholdModule::$warningsSupported = false;
        $this->ingest('{"audit_threshold":1.2}');
        $service = $this->customService();
        $readings = $service->latestForUser($this->owner, $this->device);
        self::assertCount(1, $readings);
        self::assertSame(1.2, $readings[0]->parsed->value);
        self::assertNull($readings[0]->warning);
        AuditThresholdModule::$failParsing = true;
        $this->pdo->exec('RENAME TABLE ' . $this->tables->resolve('positions') . ' TO ' . $this->tables->resolve('positions_unavailable'));
        self::assertSame([], $service->warningsForUser($this->owner, $this->device));
        self::assertSame([], glob($this->logDirectory . '/*.php') ?: []);
    }

    public function testModuleFailuresAreIsolatedAndLoggedWithoutRawSecrets(): void
    {
        $this->ingest('{"audit_threshold":1.2}');
        $this->repository->saveOverrides($this->device, ['audit_threshold' => ['enabled' => true, 'settings' => ['below' => 2.5]]], $this->clock->now());
        $service = $this->customService();
        AuditThresholdModule::$failParsing = true;
        self::assertSame([], $service->latestForUser($this->owner, $this->device));
        AuditThresholdModule::$failMetadata = true;
        self::assertSame([], $service->settingsForUser($this->owner, $this->device));
        $files = glob($this->logDirectory . '/application-????-??-??.php') ?: [];
        self::assertCount(1, $files);
        $log = (new ProtectedFileStore($this->logDirectory))->read(basename($files[0]));
        self::assertStringContainsString('audit_threshold', $log);
        self::assertStringNotContainsString('PRIVATE_RAW_VALUE', $log);
        self::assertStringNotContainsString($this->token, $log);
    }

    private function customService(): TelemetryService
    {
        $registry = new TelemetryModuleRegistry(dirname(__DIR__, 2) . '/fixtures/telemetry', new FileLogger(new ProtectedFileStore($this->logDirectory), 'debug'));
        return new TelemetryService($this->devices, $this->repository, $registry, $this->access);
    }

    private function ingest(string $telemetry): void
    {
        $body = '[{"timestamp":"2026-10-15T12:00:00.000Z","latitude":null,"longitude":null,"telemetry":' . $telemetry . '}]';
        $result = (new IngestService(new PdoPositionRepository($this->pdo, $this->tables), clock: $this->clock))->ingest($this->token, self::positionBatch($body));
        self::assertSame(200, $result->status);
    }
}
