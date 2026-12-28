<?php

declare(strict_types=1);

namespace TrackingPlatform\Tests\Integration\Devices;

use DateTimeImmutable;
use DateTimeZone;
use PDO;
use ReflectionMethod;
use TrackingPlatform\Auth\AccessPolicy;
use TrackingPlatform\Auth\CsrfService;
use TrackingPlatform\Auth\PdoAccessRepository;
use TrackingPlatform\Auth\PdoAccountStore;
use TrackingPlatform\Auth\PdoSessionStore;
use TrackingPlatform\Auth\PasswordService;
use TrackingPlatform\Auth\SessionService;
use TrackingPlatform\Devices\DeviceController;
use TrackingPlatform\Devices\DeviceDeletionService;
use TrackingPlatform\Devices\DeviceRecord;
use TrackingPlatform\Devices\DeviceService;
use TrackingPlatform\Devices\PdoDeviceTrackConfigurationRepository;
use TrackingPlatform\Devices\PdoOperationModeConfigurationRepository;
use TrackingPlatform\Firmware\FirmwareReadService;
use TrackingPlatform\Firmware\PdoFirmwareReadRepository;
use TrackingPlatform\Positions\PdoPositionReadRepository;
use TrackingPlatform\Positions\PositionReadService;
use TrackingPlatform\Shared\Config\SessionConfig;
use TrackingPlatform\Shared\Database\MigrationCatalog;
use TrackingPlatform\Shared\Database\MigrationRunner;
use TrackingPlatform\Shared\Database\NullSchemaPreflight;
use TrackingPlatform\Shared\Database\ProtectedMigrationSourceReader;
use TrackingPlatform\Shared\Database\SchemaMigrationsRepository;
use TrackingPlatform\Shared\Database\SqlScriptParser;
use TrackingPlatform\Shared\Database\TableNameResolver;
use TrackingPlatform\Shared\Http\Request;
use TrackingPlatform\Shared\Http\Router;
use TrackingPlatform\Shared\Security\TokenService;
use TrackingPlatform\Shared\Storage\ProtectedFileStore;
use TrackingPlatform\Telemetry\PdoTelemetryReadRepository;
use TrackingPlatform\Telemetry\TelemetryModuleRegistry;
use TrackingPlatform\Telemetry\TelemetryService;
use TrackingPlatform\DeviceTypes\PdoDeviceTypeRepository;
use TrackingPlatform\DeviceTypes\DeviceTypeService;
use TrackingPlatform\Tests\Support\DatabaseTestCase;
use TrackingPlatform\Tests\Support\FrozenClock;

final class DeviceControllerTest extends DatabaseTestCase
{
    private FrozenClock $clock;
    private PasswordService $passwords;

    protected function setUp(): void
    {
        parent::setUp();
        $directory = dirname(__DIR__, 3) . '/source/database/migrations';
        $store = new ProtectedFileStore($directory);
        $catalog = new MigrationCatalog($directory, new ProtectedMigrationSourceReader($store));
        (new MigrationRunner($this->pdo, $catalog, $this->tables, new SchemaMigrationsRepository($this->tables), new SqlScriptParser(), new NullSchemaPreflight()))->apply();
        $this->clock = new FrozenClock(new DateTimeImmutable('2026-10-15 12:00:00.000', new DateTimeZone('UTC')));
        $this->passwords = new PasswordService(str_repeat('p', 32), false);
    }

    public function testFirmwareWarningUsesLatestTerminalResultAndKeepsAssignmentHistory(): void
    {
        [$userId, $device] = $this->userAndDevice();
        $releaseId = $this->release($userId);
        $failed = $this->assignment($userId, $device->id, $releaseId, 'failed', $this->clock->now());
        $pending = $this->assignment($userId, $device->id, $releaseId, 'downloading', $this->clock->now()->modify('+1 minute'));
        $firmware = $this->firmwareRead();
        $controller = $this->controller($firmware);

        $snapshot = $firmware->snapshot($userId, $device);
        self::assertCount(2, $snapshot['assignments']);
        $overview = $this->overview($controller, $userId, $device, $snapshot);
        self::assertSame(['firmware_update_failed'], array_column($overview['warnings'], 'key'));

        $date = $this->clock->now()->modify('+2 minutes')->format('Y-m-d H:i:s.v');
        $this->pdo->prepare('UPDATE ' . $this->tables->resolve('firmware_update_assignments') . ' SET status = \'successful\', completed_at = ?, updated_at = ? WHERE id = ?')->execute([$date, $date, $pending]);
        $successfulSnapshot = $firmware->snapshot($userId, $device);
        self::assertCount(2, $successfulSnapshot['assignments']);
        $successfulOverview = $this->overview($controller, $userId, $device, $successfulSnapshot);
        self::assertSame([], $successfulOverview['warnings']);
        self::assertGreaterThan(0, $failed);
    }

    public function testDeviceListAndRefreshExposeOverviewFieldsAndDeterministicWarningOrder(): void
    {
        [$userId, $criticalMany] = $this->userAndDevice('Tie Device');
        $devices = $this->devices();
        $criticalTieA = $devices->create($userId, $userId, 'Tie Device');
        $criticalTieB = $devices->create($userId, $userId, 'Tie Device');
        $pendingWarning = $devices->create($userId, $userId, 'Warning Device');
        $noData = $devices->create($userId, $userId, 'No Data Device');
        $releaseId = $this->release($userId);

        $this->setDeviceContact($criticalMany->id, $this->clock->now()->modify('-1 minute'));
        $this->setDeviceContact($pendingWarning->id, $this->clock->now()->modify('-2 minutes'));
        $this->insertValidPosition($criticalMany->id, 47.8561, 12.3468, 3.70, $this->clock->now()->modify('-1 minute'));
        $this->insertNoFixTelemetry($pendingWarning->id, 3.55, $this->clock->now()->modify('-2 minutes'));

        $this->assignment($userId, $criticalMany->id, $releaseId, 'failed', $this->clock->now());
        $this->assignment($userId, $criticalTieA->id, $releaseId, 'failed', $this->clock->now());
        $this->assignment($userId, $criticalTieB->id, $releaseId, 'failed', $this->clock->now());
        $this->hardwareCommand($userId, $criticalMany->id, 'pending', $this->clock->now());
        $this->hardwareCommand($userId, $pendingWarning->id, 'pending', $this->clock->now());

        $controller = $this->controller($this->firmwareRead(), new PositionReadService($this->devices(), new PdoPositionReadRepository($this->pdo, $this->tables)), new TelemetryService($this->devices(), new PdoTelemetryReadRepository($this->pdo, $this->tables), new TelemetryModuleRegistry(), new AccessPolicy(new PdoAccessRepository($this->pdo, $this->tables))));
        $router = new Router();
        $controller->registerRoutes($router);
        $session = $this->sessionToken($userId);
        $html = $router->dispatch(new Request('GET', 'de/geraete', cookies: ['controller_test' => $session]));
        self::assertSame(200, $html->status);
        self::assertIsString($html->body);
        $htmlBody = $html->body;
        self::assertStringContainsString('Tracker-Spannung: 3,70 V', $htmlBody);
        preg_match('/<p data-device-last-contact[^>]*><time datetime="([^"]+)" data-local-time="([^"]+)"/', $htmlBody, $contactMatch);
        self::assertSame('2026-10-15T11:59:00.000Z', $contactMatch[1] ?? null);
        self::assertSame('2026-10-15T11:59:00.000Z', $contactMatch[2] ?? null);
        self::assertStringContainsString('47.8561', $htmlBody);
        self::assertStringContainsString('Keine gültige Position', $htmlBody);
        self::assertStringContainsString('Noch kein Kontakt', $htmlBody);
        self::assertSame(0, substr_count($htmlBody, 'data-device-map'));
        self::assertSame(5, substr_count($htmlBody, 'data-device-details'));
        self::assertStringNotContainsString('index.php?route=de%2Fgeraete%2F' . $criticalMany->publicId . '%2Fkarte', $htmlBody);
        self::assertStringNotContainsString('Firmwareupdate fehlgeschlagen', $htmlBody);
        self::assertStringNotContainsString('Hardwarebericht ausstehend', $htmlBody);
        self::assertSame(4, substr_count($htmlBody, 'data-device-warning href='));
        self::assertSame(1, substr_count($htmlBody, 'data-device-warning hidden'));
        self::assertStringContainsString('aria-label="Warnungen anzeigen"', $htmlBody);
        self::assertStringContainsString('#device-warnings', $htmlBody);
        $detail = $router->dispatch(new Request('GET', 'de/geraete/' . $criticalMany->publicId, cookies: ['controller_test' => $session]));
        self::assertSame(200, $detail->status);
        self::assertIsString($detail->body);
        self::assertStringContainsString('id="device-warnings"', $detail->body);
        self::assertStringContainsString('Firmwareupdate fehlgeschlagen', $detail->body);
        self::assertStringContainsString('Hardwarebericht ausstehend', $detail->body);

        $tieDevices = [$criticalTieA, $criticalTieB];
        usort($tieDevices, static fn(DeviceRecord $left, DeviceRecord $right): int => strcmp($left->publicId, $right->publicId));
        $expectedOrder = [$criticalMany->publicId, $tieDevices[0]->publicId, $tieDevices[1]->publicId, $pendingWarning->publicId, $noData->publicId];
        preg_match_all('/data-device-id="([^"]+)"/', $htmlBody, $matches);
        self::assertSame($expectedOrder, $matches[1]);

        $refresh = $router->dispatch(new Request('GET', 'api/v1/web/devices', query: ['lang' => 'de'], cookies: ['controller_test' => $session]));
        self::assertSame(200, $refresh->status);
        self::assertIsString($refresh->body);
        $rows = $this->refreshRows($refresh->body);
        self::assertSame($expectedOrder, array_column($rows, 'id'));
        self::assertSame(2, $rows[0]['overview']['warning_count']);
        self::assertSame(3, $rows[0]['overview']['warning_rank']);
        self::assertSame(3.7, $rows[0]['overview']['voltage']);
        $firstPosition = $rows[0]['overview']['position'];
        self::assertIsArray($firstPosition);
        self::assertSame(47.8561, $firstPosition['latitude']);
        self::assertSame([], $rows[4]['overview']['warnings']);
        self::assertNull($rows[4]['overview']['voltage']);
        self::assertNull($rows[4]['overview']['position']);
        self::assertNull($rows[4]['last_contact_at']);
    }

    public function testDeviceLabelsUseTheSelectedLanguage(): void
    {
        [$userId, $device] = $this->userAndDevice();
        $this->setDeviceContact($device->id, new DateTimeImmutable('-10 minutes', new DateTimeZone('UTC')));
        $date = $this->clock->now()->format('Y-m-d H:i:s.v');
        $this->pdo->prepare('INSERT INTO ' . $this->tables->resolve('device_hardware_state') . ' (device_id, board_target, board_revision, reported_at, updated_at) VALUES (?, ?, ?, ?, ?)')->execute([$device->id, 'h707', '0', $date, $date]);
        $router = new Router();
        $this->controller($this->firmwareRead())->registerRoutes($router);
        $session = $this->sessionToken($userId);
        foreach (['de' => 'geraete', 'en' => 'devices'] as $locale => $route) {
            $response = $router->dispatch(new Request('GET', $locale . '/' . $route . '/' . $device->publicId, cookies: ['controller_test' => $session]));
            self::assertSame(200, $response->status);
            self::assertIsString($response->body);
            self::assertStringContainsString('<span class="status-badge is-inactive">' . ($locale === 'de' ? 'Inaktiv' : 'Inactive') . '</span>', $response->body);
            self::assertStringNotContainsString('<dt>' . ($locale === 'de' ? 'Berichtet am' : 'Reported at') . '</dt>', $response->body);
            self::assertStringNotContainsString('<dt>' . ($locale === 'de' ? 'Board-Revision' : 'Board revision') . '</dt>', $response->body);
            $refresh = $router->dispatch(new Request('GET', 'api/v1/web/devices/' . $device->publicId . '/detail', query: ['lang' => $locale], cookies: ['controller_test' => $session]));
            $payload = json_decode($refresh->body, true, 512, JSON_THROW_ON_ERROR);
            self::assertStringContainsString('<dt>' . ($locale === 'de' ? 'Berichtet am' : 'Reported at') . '</dt>', $payload['content_html']);
            self::assertStringContainsString('<dt>' . ($locale === 'de' ? 'Board-Revision' : 'Board revision') . '</dt><dd>0</dd>', $payload['content_html']);
            if ($locale === 'en') {
                self::assertStringNotContainsString('Berichtet am', $response->body);
            }
        }
    }

    public function testOverviewUsesVoltageModuleLabelUnitAndPrecision(): void
    {
        require_once dirname(__DIR__, 2) . '/fixtures/telemetry/AuditThresholdModule.php';
        \TrackingPlatform\Telemetry\Modules\AuditThresholdModule::$moduleKey = 'tracker_voltage';
        try {
            [$userId, $device] = $this->userAndDevice();
            $this->insertValidPosition($device->id, 47.5, 12.5, 3.7, $this->clock->now());
            $telemetry = new TelemetryService($this->devices(), new PdoTelemetryReadRepository($this->pdo, $this->tables), new TelemetryModuleRegistry(dirname(__DIR__, 2) . '/fixtures/telemetry'), new AccessPolicy(new PdoAccessRepository($this->pdo, $this->tables)));
            $router = new Router();
            $this->controller($this->firmwareRead(), null, $telemetry)->registerRoutes($router);
            $session = $this->sessionToken($userId);
            foreach (['de' => ['de/geraete', 'Audit: 3,7'], 'en' => ['en/devices', 'Audit: 3.7']] as $locale => [$base, $expected]) {
                foreach ([$base, $base . '/' . $device->publicId, 'api/v1/web/devices'] as $route) {
                    $response = $router->dispatch(new Request('GET', $route, query: ['lang' => $locale], cookies: ['controller_test' => $session]));
                    self::assertSame(200, $response->status);
                    self::assertStringContainsString($expected, $response->body);
                    self::assertStringNotContainsString($expected . ' V', $response->body);
                    if ($route === $base) {
                        self::assertStringNotContainsString('index.php?route=' . rawurlencode($base . '/' . $device->publicId . ($locale === 'en' ? '/map' : '/karte')), $response->body);
                    }
                }
            }
        } finally {
            \TrackingPlatform\Telemetry\Modules\AuditThresholdModule::$moduleKey = 'audit_threshold';
        }
    }

    public function testRetainedTelemetryWarningsUseModuleTranslationsInHtmlAndRefresh(): void
    {
        require_once dirname(__DIR__, 2) . '/fixtures/telemetry/AuditThresholdModule.php';
        [$userId, $device] = $this->userAndDevice();
        $token = (new TokenService())->generate('dvt_');
        $this->devices()->importToken($userId, $device->id, $token);
        $ingest = new \TrackingPlatform\Positions\IngestService(new \TrackingPlatform\Positions\PdoPositionRepository($this->pdo, $this->tables));
        foreach ([1.0, null] as $index => $value) {
            $point = ['timestamp' => $this->clock->now()->modify('+' . $index . ' minutes')->format('Y-m-d\TH:i:s.v\Z'), 'latitude' => null, 'longitude' => null, 'telemetry' => ['audit_threshold' => $value]];
            self::assertSame(200, $ingest->ingest($token, self::positionBatch(json_encode([$point], JSON_THROW_ON_ERROR)), $this->clock->now()->modify('+' . $index . ' minutes'))->status);
        }
        $telemetry = new TelemetryService($this->devices(), new PdoTelemetryReadRepository($this->pdo, $this->tables), new TelemetryModuleRegistry(dirname(__DIR__, 2) . '/fixtures/telemetry'), new AccessPolicy(new PdoAccessRepository($this->pdo, $this->tables)));
        $router = new Router();
        $this->controller($this->firmwareRead(), null, $telemetry)->registerRoutes($router);
        $session = $this->sessionToken($userId);
        foreach (['de' => 'Testwert zu niedrig', 'en' => 'Test value too low'] as $locale => $message) {
            $base = $locale === 'de' ? 'de/geraete' : 'en/devices';
            foreach ([$base, $base . '/' . $device->publicId, 'api/v1/web/devices'] as $route) {
                $response = $router->dispatch(new Request('GET', $route, query: ['lang' => $locale], cookies: ['controller_test' => $session]));
                self::assertSame(200, $response->status);
                self::assertIsString($response->body);
                if ($route === $base) {
                    self::assertStringNotContainsString($message, $response->body);
                    self::assertStringContainsString('aria-label="' . ($locale === 'de' ? 'Warnungen anzeigen' : 'View warnings') . '"', $response->body);
                } else {
                    self::assertStringContainsString($message, $response->body);
                }
            }
        }
    }

    public function testRefreshIncludesOwnerAndCurrentDeviceType(): void
    {
        [$userId, $device] = $this->userAndDevice();
        $types = new DeviceTypeService(new PdoDeviceTypeRepository($this->pdo, $this->tables), new AccessPolicy(new PdoAccessRepository($this->pdo, $this->tables)), $this->clock);
        $type = $types->create($userId, $userId, 'Initial type');
        $router = new Router();
        $this->controller($this->firmwareRead())->registerRoutes($router);
        $session = $this->sessionToken($userId);
        self::assertNotNull($device->ownerEmail);
        foreach ([null, 'Initial type', 'Renamed type', null] as $typeName) {
            if ($typeName !== null) {
                $types->update($userId, $type->publicId, $typeName);
            }
            $this->devices()->update($userId, $device->id, $device->name, deviceTypeId: $typeName === null ? null : $type->id);
            $response = $router->dispatch(new Request('GET', 'api/v1/web/devices', cookies: ['controller_test' => $session]));
            self::assertSame(200, $response->status);
            self::assertIsString($response->body);
            $payload = json_decode($response->body, true, 32, JSON_THROW_ON_ERROR);
            self::assertIsArray($payload);
            self::assertIsArray($payload['devices'] ?? null);
            $row = $payload['devices'][0] ?? null;
            self::assertIsArray($row);
            self::assertSame($device->ownerEmail, $row['owner_email'] ?? null);
            self::assertArrayHasKey('device_type_name', $row);
            self::assertSame($typeName, $row['device_type_name']);
        }
    }

    public function testOwnerAndReaderSeeLiveDeviceDetailsAndOnlyManagersReachSettings(): void
    {
        [$owner, $device] = $this->userAndDevice();
        $type = (new DeviceTypeService(new PdoDeviceTypeRepository($this->pdo, $this->tables), new AccessPolicy(new PdoAccessRepository($this->pdo, $this->tables)), $this->clock))->create($owner, $owner, 'Visible device type');
        $this->devices()->update($owner, $device->id, $device->name, null, $type->id);
        $accounts = new PdoAccountStore($this->pdo, $this->tables);
        $reader = $accounts->createPendingUser('grouped-reader@example.test', 'unused hash', 'de', $this->clock->now());
        $accounts->activateUser($reader->id, $this->clock->now());
        (new \TrackingPlatform\Sharing\PdoSharingRepository($this->pdo, $this->tables))->insertGrant($owner, $reader->id, 'device', $device->id, 'read', $this->clock->now());
        $token = (new TokenService())->generate('dvt_');
        $this->devices()->importToken($owner, $device->id, $token);
        $body = '[{"timestamp":"2026-10-15T12:00:00.000Z","latitude":47.5,"longitude":12.5,"telemetry":{"tracker_voltage":0,"signal_dbm":-83,"gnss_fix":true}}]';
        self::assertSame(200, (new \TrackingPlatform\Positions\IngestService(new \TrackingPlatform\Positions\PdoPositionRepository($this->pdo, $this->tables)))->ingest($token, self::positionBatch($body), $this->clock->now())->status);
        $telemetry = new TelemetryService($this->devices(), new PdoTelemetryReadRepository($this->pdo, $this->tables), new TelemetryModuleRegistry(), new AccessPolicy(new PdoAccessRepository($this->pdo, $this->tables)));
        $positions = new PositionReadService($this->devices(), new PdoPositionReadRepository($this->pdo, $this->tables));
        $router = new Router();
        $this->controller($this->firmwareRead(), $positions, $telemetry)->registerRoutes($router);
        foreach ([$owner, $reader->id] as $actor) {
            $session = $this->sessionToken($actor);
            foreach (['de' => 'de/geraete/', 'en' => 'en/devices/'] as $locale => $base) {
                $response = $router->dispatch(new Request('GET', $base . $device->publicId, cookies: ['controller_test' => $session]));
                self::assertSame(200, $response->status);
                self::assertIsString($response->body);
                self::assertStringContainsString($locale === 'de' ? '0,00 V' : '0.00 V', $response->body);
                self::assertStringNotContainsString('data-device-content', $response->body);
                self::assertStringNotContainsString('data-telemetry-group=', $response->body);
                self::assertStringNotContainsString('Trackerhardware', $response->body);
                self::assertStringNotContainsString('Tracker hardware', $response->body);
                self::assertStringContainsString('Visible device type', $response->body);
                self::assertStringContainsString('id="tracking-map"', $response->body);
                self::assertStringContainsString('data-external-refresh="true"', $response->body);
                self::assertStringContainsString('data-track-navigation-endpoint=', $response->body);
                self::assertStringContainsString('data-history-track-newer', $response->body);
                self::assertStringContainsString('data-history-track-older', $response->body);
                self::assertStringContainsString('data-history-last-track', $response->body);
                self::assertStringContainsString('data-history-today', $response->body);
                self::assertStringContainsString('data-follow-mode checked', $response->body);
                self::assertStringContainsString('name="from"', $response->body);
                self::assertStringContainsString('name="to"', $response->body);
                $removedMapRoute = $base . $device->publicId . ($locale === 'de' ? '/karte' : '/map');
                self::assertStringNotContainsString('index.php?route=' . rawurlencode($removedMapRoute), $response->body);
                self::assertStringNotContainsString('id="device-name"', $response->body);
                self::assertStringNotContainsString('src="assets/telemetry.js"', $response->body);
                self::assertSame(1, preg_match('/<nav class="device-detail-nav"[^>]*>\s*<a[^>]*href="([^"]+)"[^>]*>([^<]+)<\/a>/s', $response->body, $navigationStart));
                self::assertSame('index.php?route=' . ($locale === 'de' ? 'de%2Fgeraete' : 'en%2Fdevices'), $navigationStart[1] ?? null);
                self::assertSame($locale === 'de' ? 'Zurück' : 'Back', $navigationStart[2] ?? null);
                $refresh = $router->dispatch(new Request('GET', 'api/v1/web/devices/' . $device->publicId . '/detail', query: ['lang' => $locale], cookies: ['controller_test' => $session]));
                self::assertSame(200, $refresh->status);
                $payload = json_decode($refresh->body, true, 512, JSON_THROW_ON_ERROR);
                self::assertIsArray($payload);
                self::assertIsString($payload['status_html'] ?? null);
                self::assertIsString($payload['content_html'] ?? null);
                self::assertStringContainsString('Visible device type', $payload['status_html']);
                self::assertStringContainsString('2026-10-15T12:00:00.000Z', $payload['status_html']);
                self::assertStringContainsString('47.5, 12.5', $payload['content_html']);
                self::assertStringNotContainsString('csrf_token', $payload['content_html']);
                self::assertIsString($payload['updates_html'] ?? null);
                self::assertStringContainsString($locale === 'de' ? 'Noch keine Updateaufträge vorhanden.' : 'No update assignments yet.', $payload['updates_html']);
                self::assertStringNotContainsString('csrf_token', $payload['updates_html']);
                $firmwareRoute = $base . $device->publicId . '/firmware';
                $legacyRoute = $base . $device->publicId . ($locale === 'de' ? '/updateauftraege' : '/updates');
                $settingsRoute = $base . $device->publicId . ($locale === 'de' ? '/einstellungen' : '/settings');
                self::assertStringNotContainsString('index.php?route=' . rawurlencode($legacyRoute), $response->body);
                self::assertStringNotContainsString($locale === 'de' ? 'Updateaufträge' : 'Update assignments', $response->body);
                try {
                    $router->dispatch(new Request('GET', $legacyRoute, cookies: ['controller_test' => $session]));
                    self::fail('Removed legacy update route must return 404.');
                } catch (\TrackingPlatform\Shared\Http\HttpException $exception) {
                    self::assertSame(404, $exception->status);
                }
                $updates = $router->dispatch(new Request('GET', $firmwareRoute, cookies: ['controller_test' => $session]));
                self::assertSame(200, $updates->status);
                self::assertStringContainsString('data-device-updates', $updates->body);
                self::assertStringContainsString($locale === 'de' ? 'Noch keine Updateaufträge vorhanden.' : 'No update assignments yet.', $updates->body);
                self::assertSame(1, preg_match('/<nav class="device-detail-nav"[^>]*>.*?<\/nav>/s', $updates->body, $updatesNavigation));
                self::assertSame(1, substr_count($updatesNavigation[0], '<a '));
                self::assertStringContainsString('index.php?route=' . rawurlencode($settingsRoute), $updatesNavigation[0]);
                self::assertStringNotContainsString('id="tracking-map"', $updates->body);
                if ($actor === $owner) {
                    self::assertStringContainsString($locale === 'de' ? 'Firmwareupdate zuweisen' : 'Assign firmware update', $updates->body);
                } else {
                    self::assertStringNotContainsString($locale === 'de' ? 'Firmwareupdate zuweisen' : 'Assign firmware update', $updates->body);
                    self::assertStringNotContainsString('action="index.php?route=' . rawurlencode($firmwareRoute) . '"', $updates->body);
                }
                try {
                    $settings = $router->dispatch(new Request('GET', $settingsRoute, cookies: ['controller_test' => $session]));
                    self::assertSame($owner, $actor, 'Readers must not reach the management page.');
                    self::assertSame(200, $settings->status);
                    self::assertStringContainsString('id="device-name"', $settings->body);
                    self::assertStringNotContainsString('data-reauthentication-required', $settings->body);
                    self::assertStringContainsString($locale === 'de' ? '<h2>Firmwareupdate</h2>' : '<h2>Firmware update</h2>', $settings->body);
                    self::assertStringContainsString('index.php?route=' . rawurlencode($firmwareRoute), $settings->body);
                    self::assertStringNotContainsString('id="release_public_id"', $settings->body);
                    self::assertStringNotContainsString('id="tracking-map"', $settings->body);
                } catch (\TrackingPlatform\Shared\Http\HttpException $exception) {
                    self::assertSame($reader->id, $actor);
                    self::assertSame(403, $exception->status);
                }
            }
        }
    }

    public function testUpdatePageKeepsHistoryAndRejectsAnonymousAndForeignAccess(): void
    {
        [$owner, $device] = $this->userAndDevice();
        $release = $this->release($owner);
        $this->assignment($owner, $device->id, $release, 'failed', $this->clock->now());
        $current = $this->assignment($owner, $device->id, $release, 'downloading', $this->clock->now()->modify('+1 minute'));
        $router = new Router();
        $this->controller($this->firmwareRead())->registerRoutes($router);
        $session = $this->sessionToken($owner);
        foreach (['de/geraete/', 'en/devices/'] as $base) {
            $route = $base . $device->publicId . '/firmware';
            self::assertSame(303, $router->dispatch(new Request('GET', $route))->status);
            $page = $router->dispatch(new Request('GET', $route, cookies: ['controller_test' => $session]));
            self::assertSame(200, $page->status);
            self::assertSame(2, substr_count($page->body, '<tr><td>'));
            self::assertStringContainsString($base === 'en/devices/' ? 'Downloading' : 'Wird geladen', $page->body);
        }
        $this->pdo->prepare('UPDATE ' . $this->tables->resolve('firmware_update_assignments') . " SET status='successful' WHERE id=?")->execute([$current]);
        $response = $router->dispatch(new Request('GET', 'api/v1/web/devices/' . $device->publicId . '/detail', query: ['lang' => 'en'], cookies: ['controller_test' => $session]));
        $payload = json_decode($response->body, true, 512, JSON_THROW_ON_ERROR);
        self::assertStringContainsString('Successful', $payload['updates_html']);
        self::assertStringContainsString('Failed', $payload['updates_html']);
        self::assertStringNotContainsString('Downloading', $payload['updates_html']);
        self::assertSame(2, substr_count($payload['updates_html'], '<tr><td>'));
        $accounts = new PdoAccountStore($this->pdo, $this->tables);
        $foreign = $accounts->createPendingUser('updates-foreign@example.test', 'unused hash', 'en', $this->clock->now());
        $accounts->activateUser($foreign->id, $this->clock->now());
        $foreignSession = $this->sessionToken($foreign->id);
        foreach (['de/geraete/' . $device->publicId . '/firmware', 'en/devices/' . $device->publicId . '/firmware'] as $route) {
            try {
                $router->dispatch(new Request('GET', $route, cookies: ['controller_test' => $foreignSession]));
                self::fail('Foreign device must not expose update assignments.');
            } catch (\TrackingPlatform\Shared\Http\HttpException $exception) {
                self::assertSame(404, $exception->status);
            }
        }
    }

    public function testPositionReadFailureIsNotConvertedToFakeEmptyPosition(): void
    {
        [$userId, $device] = $this->userAndDevice();
        $badPositions = new PositionReadService($this->devices(), new PdoPositionReadRepository($this->pdo, new TableNameResolver('missing_')));
        $controller = $this->controller($this->firmwareRead(), $badPositions);

        $this->expectException(\PDOException::class);
        $this->overview($controller, $userId, $device, $this->emptySnapshot());
    }

    public function testTelemetryReadFailureIsNotConvertedToFakeEmptyTelemetry(): void
    {
        [$userId, $device] = $this->userAndDevice();
        $badTelemetry = new TelemetryService(
            $this->devices(),
            new PdoTelemetryReadRepository($this->pdo, new TableNameResolver('missing_')),
            new TelemetryModuleRegistry(),
            new AccessPolicy(new PdoAccessRepository($this->pdo, $this->tables)),
        );
        $controller = $this->controller($this->firmwareRead(), null, $badTelemetry);

        $this->expectException(\PDOException::class);
        $this->overview($controller, $userId, $device, $this->emptySnapshot());
    }

    /** @return array{0:int,1:\TrackingPlatform\Devices\DeviceRecord} */
    public function testOperationModeRequiresOperatorGrantAndShowsConfirmedStateSeparately(): void
    {
        [$owner, $device] = $this->userAndDevice();
        $repository = new PdoOperationModeConfigurationRepository($this->pdo, $this->tables);
        $router = new Router();
        $this->controller($this->firmwareRead())->registerRoutes($router);
        $base = 'de/geraete/' . $device->publicId;
        $sharing = new \TrackingPlatform\Sharing\PdoSharingRepository($this->pdo, $this->tables);
        $accounts = new PdoAccountStore($this->pdo, $this->tables);

        // The owner has manage but is not an operator: the operation-mode tile is hidden
        // and the endpoint is forbidden.
        $ownerSession = $this->sessionToken($owner);
        $ownerCookies = ['controller_test' => $ownerSession];
        $hidden = $router->dispatch(new Request('GET', $base . '/einstellungen', cookies: $ownerCookies));
        self::assertSame(200, $hidden->status);
        self::assertStringNotContainsString('name="operation_mode"', $hidden->body);
        try {
            $router->dispatch(new Request('POST', $base . '/betriebsmodus', form: ['csrf_token' => (new CsrfService())->issue($ownerSession), 'operation_mode' => 'debug'], cookies: $ownerCookies));
            self::fail('Non-operator owner changed operation mode.');
        } catch (\TrackingPlatform\Shared\Http\HttpException $exception) {
            self::assertSame(403, $exception->status);
        }

        // An operator granted manage can see and change the operation-mode tile.
        $operator = $accounts->createPendingUser('operation-mode-operator@example.test', 'unused hash', 'de', $this->clock->now());
        $operatorId = $accounts->activateUser($operator->id, $this->clock->now())->id;
        $sharing->insertGrant($owner, $operatorId, 'device', $device->id, 'manage', $this->clock->now());
        $role = $this->pdo->prepare('INSERT INTO ' . $this->tables->resolve('user_roles') . ' (user_id, role_key, granted_by_user_id, granted_at, revoked_at) VALUES (?, ?, ?, ?, NULL)');
        $role->execute([$operatorId, 'operator', $operatorId, $this->clock->now()->format('Y-m-d H:i:s.v')]);

        $session = $this->sessionToken($operatorId);
        $csrf = (new CsrfService())->issue($session);
        $cookies = ['controller_test' => $session];
        $initial = $router->dispatch(new Request('GET', $base . '/einstellungen', cookies: $cookies));
        self::assertSame(200, $initial->status);
        self::assertStringContainsString('name="operation_mode"', $initial->body);
        self::assertStringContainsString('value="debug_awake"', $initial->body);
        self::assertStringContainsString('noch keine Gerätebestätigung', $initial->body);
        $form = ['csrf_token' => $csrf, 'operation_mode' => 'debug_awake'];
        self::assertSame(303, $router->dispatch(new Request('POST', $base . '/betriebsmodus', form: $form, cookies: $cookies))->status);
        $state = $repository->read($device->id);
        self::assertSame('1', $state['desired_revision']);
        self::assertSame('debug_awake', $state['operation_mode']);
        self::assertNull($state['applied_revision']);
        $pending = $router->dispatch(new Request('GET', $base . '/einstellungen', cookies: $cookies));
        self::assertStringContainsString('Bestätigung des Trackers steht noch aus', $pending->body);
        $repository->applied($device->id, ['operation_revision' => '1', 'operation_mode' => 'debug_awake'], $this->clock->now());
        $confirmed = $router->dispatch(new Request('GET', $base . '/einstellungen', cookies: $cookies));
        self::assertStringContainsString('Der Tracker hat diesen Modus bestätigt.', $confirmed->body);
        $invalid = $form;
        $invalid['operation_mode'] = 'debug-awake';
        self::assertSame(422, $router->dispatch(new Request('POST', $base . '/betriebsmodus', form: $invalid, cookies: $cookies))->status);
        try {
            $router->dispatch(new Request('POST', $base . '/betriebsmodus', form: ['csrf_token' => 'wrong', 'operation_mode' => 'off'], cookies: $cookies));
            self::fail('Invalid CSRF accepted.');
        } catch (\TrackingPlatform\Shared\Http\HttpException $exception) {
            self::assertSame(403, $exception->status);
        }

        // A read-only grant (not an operator) cannot change the operation mode.
        $reader = $accounts->createPendingUser('operation-mode-reader@example.test', 'unused hash', 'de', $this->clock->now());
        $accounts->activateUser($reader->id, $this->clock->now());
        $sharing->insertGrant($owner, $reader->id, 'device', $device->id, 'read', $this->clock->now());
        $readerSession = $this->sessionToken($reader->id);
        try {
            $router->dispatch(new Request(
                'POST',
                $base . '/betriebsmodus',
                form: ['csrf_token' => (new CsrfService())->issue($readerSession), 'operation_mode' => 'debug'],
                cookies: ['controller_test' => $readerSession],
            ));
            self::fail('Reader changed operation mode.');
        } catch (\TrackingPlatform\Shared\Http\HttpException $exception) {
            self::assertSame(403, $exception->status);
        }
        self::assertSame('1', $repository->read($device->id)['desired_revision']);
    }

    public function testTrackConfigurationSettingsRespectCanManagePermissionsValidationAndCreateNoRecomputeJobs(): void
    {
        $trackConfigurations = new PdoDeviceTrackConfigurationRepository($this->pdo, $this->tables);
        $router = new Router();
        $this->controller($this->firmwareRead())->registerRoutes($router);
        [$owner, $device] = $this->userAndDevice('Track configuration owner');
        $base = 'de/geraete/' . $device->publicId;
        $sharing = new \TrackingPlatform\Sharing\PdoSharingRepository($this->pdo, $this->tables);
        $accounts = new PdoAccountStore($this->pdo, $this->tables);

        $ownerSession = $this->sessionToken($owner);
        $ownerCookies = ['controller_test' => $ownerSession];
        $settings = $router->dispatch(new Request('GET', $base . '/einstellungen', cookies: $ownerCookies));
        self::assertSame(200, $settings->status);
        self::assertStringContainsString('name="stopped_seconds"', $settings->body);
        self::assertStringContainsString('value="600"', $settings->body);
        self::assertStringContainsString('name="stillness_radius_meters"', $settings->body);
        self::assertStringContainsString('value="50"', $settings->body);
        self::assertStringContainsString('name="minimum_movement_meters"', $settings->body);
        self::assertStringContainsString('value="100"', $settings->body);

        $saved = $router->dispatch(new Request(
            'POST',
            $base . '/track-einstellungen',
            form: [
                'csrf_token' => (new CsrfService())->issue($ownerSession),
                'stopped_seconds' => '300',
                'stillness_radius_meters' => '25.5',
                'minimum_movement_meters' => '150',
            ],
            cookies: $ownerCookies,
        ));
        self::assertSame(303, $saved->status);
        $stored = $trackConfigurations->read($device->id);
        self::assertSame(300, $stored['stopped_seconds']);
        self::assertSame(25.5, $stored['stillness_radius_meters']);
        self::assertSame(150.0, $stored['minimum_movement_meters']);
        self::assertNotNull($stored['updated_at']);

        $jobsCount = $this->pdo->prepare('SELECT COUNT(*) FROM ' . $this->tables->resolve('tracking_recompute_jobs') . ' WHERE device_id = ?');
        $jobsCount->execute([$device->id]);
        self::assertSame(0, (int) $jobsCount->fetchColumn());

        $manager = $accounts->createPendingUser('track-config-manager@example.test', 'unused hash', 'de', $this->clock->now());
        $managerId = $accounts->activateUser($manager->id, $this->clock->now())->id;
        $sharing->insertGrant($owner, $managerId, 'device', $device->id, 'manage', $this->clock->now());
        $managerSession = $this->sessionToken($managerId);
        $managerCookies = ['controller_test' => $managerSession];
        self::assertSame(200, $router->dispatch(new Request('GET', $base . '/einstellungen', cookies: $managerCookies))->status);
        self::assertSame(303, $router->dispatch(new Request(
            'POST',
            $base . '/track-einstellungen',
            form: [
                'csrf_token' => (new CsrfService())->issue($managerSession),
                'stopped_seconds' => '420',
                'stillness_radius_meters' => '30',
                'minimum_movement_meters' => '120',
            ],
            cookies: $managerCookies,
        ))->status);
        $managed = $trackConfigurations->read($device->id);
        self::assertSame(420, $managed['stopped_seconds']);
        self::assertSame(30.0, $managed['stillness_radius_meters']);
        self::assertSame(120.0, $managed['minimum_movement_meters']);

        $reader = $accounts->createPendingUser('track-config-reader@example.test', 'unused hash', 'de', $this->clock->now());
        $readerId = $accounts->activateUser($reader->id, $this->clock->now())->id;
        $sharing->insertGrant($owner, $readerId, 'device', $device->id, 'read', $this->clock->now());
        $readerSession = $this->sessionToken($readerId);
        $readerCookies = ['controller_test' => $readerSession];
        try {
            $router->dispatch(new Request('GET', $base . '/einstellungen', cookies: $readerCookies));
            self::fail('Reader accessed device settings.');
        } catch (\TrackingPlatform\Shared\Http\HttpException $exception) {
            self::assertSame(403, $exception->status);
        }
        try {
            $router->dispatch(new Request(
                'POST',
                $base . '/track-einstellungen',
                form: [
                    'csrf_token' => (new CsrfService())->issue($readerSession),
                    'stopped_seconds' => '240',
                    'stillness_radius_meters' => '20',
                    'minimum_movement_meters' => '80',
                ],
                cookies: $readerCookies,
            ));
            self::fail('Reader updated track configuration.');
        } catch (\TrackingPlatform\Shared\Http\HttpException $exception) {
            self::assertSame(403, $exception->status);
        }

        foreach ([
            ['stopped_seconds' => '59', 'stillness_radius_meters' => '30', 'minimum_movement_meters' => '120'],
            ['stopped_seconds' => '3601', 'stillness_radius_meters' => '30', 'minimum_movement_meters' => '120'],
            ['stopped_seconds' => '420', 'stillness_radius_meters' => '4.9', 'minimum_movement_meters' => '120'],
            ['stopped_seconds' => '420', 'stillness_radius_meters' => '500.1', 'minimum_movement_meters' => '120'],
            ['stopped_seconds' => '420', 'stillness_radius_meters' => '30', 'minimum_movement_meters' => '9.9'],
            ['stopped_seconds' => '420', 'stillness_radius_meters' => '30', 'minimum_movement_meters' => '5000.1'],
            ['stopped_seconds' => 'abc', 'stillness_radius_meters' => '30', 'minimum_movement_meters' => '120'],
        ] as $invalid) {
            $response = $router->dispatch(new Request(
                'POST',
                $base . '/track-einstellungen',
                form: ['csrf_token' => (new CsrfService())->issue($ownerSession)] + $invalid,
                cookies: $ownerCookies,
            ));
            self::assertSame(422, $response->status);
        }

        $unchanged = $trackConfigurations->read($device->id);
        self::assertSame(420, $unchanged['stopped_seconds']);
        self::assertSame(30.0, $unchanged['stillness_radius_meters']);
        self::assertSame(120.0, $unchanged['minimum_movement_meters']);
        $jobsCount->execute([$device->id]);
        self::assertSame(0, (int) $jobsCount->fetchColumn());
    }

    private function userAndDevice(string $name = 'Controller test device'): array
    {
        $accounts = new PdoAccountStore($this->pdo, $this->tables);
        $user = $accounts->createPendingUser('device-controller-' . bin2hex(random_bytes(4)) . '@example.test', $this->passwords->hash('owner password 12'), 'de', $this->clock->now());
        $userId = $accounts->activateUser($user->id, $this->clock->now())->id;
        $device = $this->devices()->create($userId, $userId, $name);

        return [$userId, $device];
    }

    private function sessionToken(int $userId): string
    {
        $accounts = new PdoAccountStore($this->pdo, $this->tables);
        $sessions = new SessionService(new PdoSessionStore($this->pdo, $this->tables), $this->clock, new SessionConfig('controller_test', false, true, 'Lax', 3600, 86400), new TokenService(), str_repeat('k', 32), userStatus: $accounts);
        return $sessions->create($userId)->token;
    }

    private function setDeviceContact(int $deviceId, DateTimeImmutable $at): void
    {
        $date = $at->format('Y-m-d H:i:s.v');
        $this->pdo->prepare('UPDATE ' . $this->tables->resolve('devices') . ' SET last_contact_at = ?, updated_at = ? WHERE id = ?')->execute([$date, $date, $deviceId]);
    }

    private function insertValidPosition(int $deviceId, float $latitude, float $longitude, float $voltage, DateTimeImmutable $at): void
    {
        $token = (new TokenService())->generate('dvt_');
        $ownerQuery = $this->pdo->query('SELECT owner_user_id FROM ' . $this->tables->resolve('devices') . ' WHERE id = ' . $deviceId);
        self::assertNotFalse($ownerQuery);
        $this->devices()->importToken((int) $ownerQuery->fetchColumn(), $deviceId, $token);
        $tokenId = $this->activeTokenId($deviceId);
        $date = $at->format('Y-m-d H:i:s.v');
        $raw = json_encode(['timestamp' => $at->format('Y-m-d\TH:i:s.v\Z'), 'latitude' => $latitude, 'longitude' => $longitude, 'telemetry' => ['tracker_voltage' => $voltage]], JSON_THROW_ON_ERROR);
        $this->insertPosition($deviceId, $tokenId, 'measured_at', random_bytes(32), $date, $date, $latitude, $longitude, $raw, 1, 'valid_position', '[]');
    }

    private function insertNoFixTelemetry(int $deviceId, float $voltage, DateTimeImmutable $at): void
    {
        $ownerQuery = $this->pdo->query('SELECT owner_user_id FROM ' . $this->tables->resolve('devices') . ' WHERE id = ' . $deviceId);
        self::assertNotFalse($ownerQuery);
        $owner = (int) $ownerQuery->fetchColumn();
        $this->devices()->importToken($owner, $deviceId, (new TokenService())->generate('dvt_'));
        $tokenId = $this->activeTokenId($deviceId);
        $date = $at->format('Y-m-d H:i:s.v');
        $raw = json_encode(['timestamp' => $at->format('Y-m-d\TH:i:s.v\Z'), 'latitude' => null, 'longitude' => null, 'telemetry' => ['tracker_voltage' => $voltage, 'gnss_fix' => false]], JSON_THROW_ON_ERROR);
        $this->insertPosition($deviceId, $tokenId, 'fallback', random_bytes(32), null, $date, null, null, $raw, 0, 'invalid_position', '["invalid_position"]');
    }

    private function activeTokenId(int $deviceId): int
    {
        $statement = $this->pdo->prepare('SELECT id FROM ' . $this->tables->resolve('device_tokens') . ' WHERE device_id = ? AND status = \'active\' ORDER BY id DESC LIMIT 1');
        self::assertNotFalse($statement);
        $statement->execute([$deviceId]);
        return (int) $statement->fetchColumn();
    }

    /** @return list<array{id:string,last_contact_at:string|null,overview:array{warning_count:int,warning_rank:int,voltage:float|null,position:array{latitude:float,longitude:float,measured_at:string}|null,warnings:list<mixed>}}> */
    private function refreshRows(string $body): array
    {
        $payload = json_decode($body, true, 32, JSON_THROW_ON_ERROR);
        if (!is_array($payload) || !is_array($payload['devices'] ?? null)) {
            self::fail('The device refresh payload is invalid.');
        }
        $rows = [];
        foreach ($payload['devices'] as $row) {
            if (!is_array($row) || !is_string($row['id'] ?? null)) {
                self::fail('The device refresh row is invalid.');
            }
            $lastContact = $row['last_contact_at'] ?? null;
            if ($lastContact !== null && !is_string($lastContact)) {
                self::fail('The device refresh contact is invalid.');
            }
            $overview = $row['overview'] ?? null;
            if (!is_array($overview) || !is_int($overview['warning_count'] ?? null) || !is_int($overview['warning_rank'] ?? null)) {
                self::fail('The device refresh overview is invalid.');
            }
            $voltage = $overview['voltage'] ?? null;
            if ($voltage !== null && !is_int($voltage) && !is_float($voltage)) {
                self::fail('The device refresh voltage is invalid.');
            }
            $position = $overview['position'] ?? null;
            if ($position !== null && (!is_array($position) || (!is_int($position['latitude'] ?? null) && !is_float($position['latitude'] ?? null)) || (!is_int($position['longitude'] ?? null) && !is_float($position['longitude'] ?? null)) || !is_string($position['measured_at'] ?? null))) {
                self::fail('The device refresh position is invalid.');
            }
            $warnings = $overview['warnings'] ?? null;
            if (!is_array($warnings) || !array_is_list($warnings)) {
                self::fail('The device refresh warnings are invalid.');
            }
            $typedPosition = null;
            if (is_array($position)) {
                $typedPosition = ['latitude' => (float) $position['latitude'], 'longitude' => (float) $position['longitude'], 'measured_at' => $position['measured_at']];
            }
            $rows[] = ['id' => $row['id'], 'last_contact_at' => $lastContact, 'overview' => ['warning_count' => $overview['warning_count'], 'warning_rank' => $overview['warning_rank'], 'voltage' => $voltage === null ? null : (float) $voltage, 'position' => $typedPosition, 'warnings' => $warnings]];
        }
        return $rows;
    }

    private function insertPosition(int $deviceId, int $tokenId, string $identityKind, string $identityHash, ?string $measuredAt, string $receivedAt, ?float $latitude, ?float $longitude, string $raw, int $usable, string $validationStatus, string $validationErrors): void
    {
        $statement = $this->pdo->prepare('INSERT INTO ' . $this->tables->resolve('positions') . ' (device_id, device_token_id, identity_kind, recording_id, identity_hash, measured_at, sequence, received_at, latitude, longitude, raw_payload, payload_hash, ingest_request_hash, batch_index, validation_status, validation_errors, usable_position, created_at) VALUES (?, ?, ?, NULL, ?, ?, NULL, ?, ?, ?, ?, ?, ?, 0, ?, ?, ?, ?)');
        $statement->execute([$deviceId, $tokenId, $identityKind, $identityHash, $measuredAt, $receivedAt, $latitude, $longitude, $raw, hash('sha256', $raw, true), random_bytes(32), $validationStatus, $validationErrors, $usable, $receivedAt]);
    }

    private function hardwareCommand(int $userId, int $deviceId, string $status, DateTimeImmutable $createdAt): void
    {
        $date = $createdAt->format('Y-m-d H:i:s.v');
        $completed = in_array($status, ['failed', 'timed_out'], true) ? $date : null;
        $statement = $this->pdo->prepare('INSERT INTO ' . $this->tables->resolve('device_commands') . ' (public_id, device_id, created_by_user_id, command_type, command_payload, status, created_at, delivered_at, completed_at, timeout_at, result_success, result_code, result_payload, result_validation_status, result_validation_errors, result_received_at, result_payload_hash, updated_at) VALUES (?, ?, ?, \'report_hardware\', \'{}\', ?, ?, NULL, ?, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, ?)');
        $statement->execute(['cmd_hardware_' . bin2hex(random_bytes(8)), $deviceId, $userId, $status, $date, $completed, $date]);
    }

    public function testCreateDeviceWithOptionalTokenAndSettingsActionsWithoutPassword(): void
    {
        [$userId, $existing] = $this->userAndDevice('Existing');
        $router = new Router();
        $this->controller($this->firmwareRead())->registerRoutes($router);
        $session = $this->sessionToken($userId);
        $csrf = (new CsrfService())->issue($session);

        $form = $router->dispatch(new Request('GET', 'de/geraete/neu', cookies: ['controller_test' => $session]));
        self::assertSame(200, $form->status);
        self::assertIsString($form->body);
        self::assertStringContainsString('name="device_token"', $form->body);
        self::assertStringContainsString('Geräteeinstellungen', $form->body);

        $ownerEmail = (string) $this->pdo->query('SELECT email FROM ' . $this->tables->resolve('users') . ' WHERE id = ' . $userId)->fetchColumn();
        $invalid = $router->dispatch(new Request(
            'POST',
            'de/geraete/neu',
            cookies: ['controller_test' => $session],
            form: ['csrf_token' => $csrf, 'name' => 'Bad token tracker', 'description' => 'desc', 'owner_email' => $ownerEmail, 'device_type_public_id' => '', 'device_token' => 'not-a-valid-token'],
        ));
        self::assertSame(422, $invalid->status);
        self::assertIsString($invalid->body);
        self::assertStringContainsString('Das Device Token ist ungültig', $invalid->body);
        self::assertStringContainsString('value="not-a-valid-token"', $invalid->body);
        self::assertSame(1, (int) $this->pdo->query('SELECT COUNT(*) FROM ' . $this->tables->resolve('devices'))->fetchColumn());

        $token = (new TokenService())->generate('dvt_');
        $created = $router->dispatch(new Request(
            'POST',
            'de/geraete/neu',
            cookies: ['controller_test' => $session],
            form: ['csrf_token' => $csrf, 'name' => 'Token tracker', 'description' => '', 'owner_email' => $ownerEmail, 'device_type_public_id' => '', 'device_token' => $token],
        ));
        self::assertSame(303, $created->status);
        $createdId = (int) $this->pdo->query('SELECT id FROM ' . $this->tables->resolve('devices') . ' WHERE id <> ' . $existing->id)->fetchColumn();
        $createdPublic = (string) $this->pdo->query('SELECT public_id FROM ' . $this->tables->resolve('devices') . ' WHERE id = ' . $createdId)->fetchColumn();
        self::assertTrue($this->devices()->hasActiveToken($userId, $createdId));

        $settings = $router->dispatch(new Request('GET', 'de/geraete/' . $createdPublic . '/einstellungen', cookies: ['controller_test' => $session]));
        self::assertSame(200, $settings->status);
        self::assertIsString($settings->body);
        self::assertStringNotContainsString('data-reauthentication-required', $settings->body);
        self::assertStringNotContainsString('name="current_password"', $settings->body);

        $rotated = (new TokenService())->generate('dvt_');
        $rotateResp = $router->dispatch(new Request('POST', 'de/geraete/' . $createdPublic . '/token', cookies: ['controller_test' => $session], form: ['csrf_token' => $csrf, 'device_token' => $rotated]));
        self::assertSame(303, $rotateResp->status);
        $revokeResp = $router->dispatch(new Request('POST', 'de/geraete/' . $createdPublic . '/token/revoke', cookies: ['controller_test' => $session], form: ['csrf_token' => $csrf]));
        self::assertSame(303, $revokeResp->status);
        self::assertFalse($this->devices()->hasActiveToken($userId, $createdId));
        $deleteResp = $router->dispatch(new Request('POST', 'de/geraete/' . $createdPublic . '/loeschen', cookies: ['controller_test' => $session], form: ['csrf_token' => $csrf]));
        self::assertSame(303, $deleteResp->status);
        self::assertNull($this->devices()->findByPublicId($createdPublic));
    }

    private function devices(): DeviceService
    {
        $repository = new \TrackingPlatform\Devices\PdoDeviceRepository($this->pdo, $this->tables);
        return new DeviceService(
            $repository,
            new AccessPolicy(new PdoAccessRepository($this->pdo, $this->tables)),
            new PdoAccountStore($this->pdo, $this->tables),
            new DeviceDeletionService($repository),
            new \TrackingPlatform\Shared\Config\LimitsConfig(10, 100),
            $this->clock,
        );
    }

    private function firmwareRead(): FirmwareReadService
    {
        return new FirmwareReadService(new PdoFirmwareReadRepository($this->pdo, $this->tables), new AccessPolicy(new PdoAccessRepository($this->pdo, $this->tables)));
    }

    private function controller(FirmwareReadService $firmware, ?PositionReadService $positions = null, ?TelemetryService $telemetry = null): DeviceController
    {
        $accounts = new PdoAccountStore($this->pdo, $this->tables);
        $sessions = new SessionService(new PdoSessionStore($this->pdo, $this->tables), $this->clock, new SessionConfig('controller_test', false, true, 'Lax', 3600, 86400), new TokenService(), str_repeat('k', 32), userStatus: $accounts);
        $access = new AccessPolicy(new PdoAccessRepository($this->pdo, $this->tables));

        return new DeviceController(
            $this->devices(),
            $accounts,
            new DeviceTypeService(new PdoDeviceTypeRepository($this->pdo, $this->tables), $access, $this->clock),
            $firmware,
            $sessions,
            new CsrfService(),
            new SessionConfig('controller_test', false, true, 'Lax', 3600, 86400),
            dirname(__DIR__, 3) . '/source/templates',
            $positions,
            $telemetry,
            operationModes: new PdoOperationModeConfigurationRepository($this->pdo, $this->tables),
            trackConfigurations: new PdoDeviceTrackConfigurationRepository($this->pdo, $this->tables),
        );
    }

    /** @param array<string, mixed> $snapshot
     * @return array{voltage: float|null, position: array{latitude: float, longitude: float, measured_at: string}|null, warnings: list<array{level: string, key: string, label: string}>, warning_rank: int, warning_count: int}
     */
    private function overview(DeviceController $controller, int $userId, \TrackingPlatform\Devices\DeviceRecord $device, array $snapshot): array
    {
        $method = new ReflectionMethod($controller, 'overview');
        $result = $method->invoke($controller, $userId, $device, 'de', $snapshot);
        if (!is_array($result)) {
            throw new \RuntimeException('The overview result is invalid.');
        }
        $voltage = $result['voltage'] ?? null;
        if ($voltage !== null && !is_int($voltage) && !is_float($voltage)) {
            throw new \RuntimeException('The overview voltage is invalid.');
        }
        $position = $result['position'] ?? null;
        $typedPosition = null;
        if ($position !== null) {
            if (!is_array($position)) {
                throw new \RuntimeException('The overview position is invalid.');
            }
            $latitude = is_int($position['latitude'] ?? null) || is_float($position['latitude'] ?? null) ? (float) $position['latitude'] : null;
            $longitude = is_int($position['longitude'] ?? null) || is_float($position['longitude'] ?? null) ? (float) $position['longitude'] : null;
            $measuredAt = is_string($position['measured_at'] ?? null) ? $position['measured_at'] : null;
            if ($latitude === null || $longitude === null || $measuredAt === null) {
                throw new \RuntimeException('The overview position is invalid.');
            }
            $typedPosition = ['latitude' => $latitude, 'longitude' => $longitude, 'measured_at' => $measuredAt];
        }
        $rawWarnings = $result['warnings'] ?? null;
        if (!is_array($rawWarnings)) {
            throw new \RuntimeException('The overview warnings are invalid.');
        }
        $warnings = [];
        foreach ($rawWarnings as $warning) {
            if (!is_array($warning) || !is_string($warning['level'] ?? null) || !is_string($warning['key'] ?? null) || !is_string($warning['label'] ?? null)) {
                throw new \RuntimeException('The overview warning entry is invalid.');
            }
            $warnings[] = ['level' => $warning['level'], 'key' => $warning['key'], 'label' => $warning['label']];
        }
        $warningRank = $result['warning_rank'] ?? null;
        $warningCount = $result['warning_count'] ?? null;
        if (!is_int($warningRank) || !is_int($warningCount)) {
            throw new \RuntimeException('The overview warning counters are invalid.');
        }

        return ['voltage' => $voltage === null ? null : (float) $voltage, 'position' => $typedPosition, 'warnings' => $warnings, 'warning_rank' => $warningRank, 'warning_count' => $warningCount];
    }

    /** @return array{hardware:null,firmware:null,assignments:list<array<string,mixed>>,hardware_report_command:null} */
    private function emptySnapshot(): array
    {
        return ['hardware' => null, 'firmware' => null, 'assignments' => [], 'hardware_report_command' => null];
    }

    private function release(int $userId): int
    {
        $date = $this->clock->now()->format('Y-m-d H:i:s.v');
        $statement = $this->pdo->prepare(
            'INSERT INTO ' . $this->tables->resolve('firmware_releases') . ' (public_id, version, status, board_target, board_revision, original_filename, storage_key, package_size_bytes, package_sha256, payload_size_bytes, payload_sha256, build_reference, release_notes, created_by_user_id, published_by_user_id, published_at, withdrawn_by_user_id, withdrawn_at, created_at, updated_at)'
            . ' VALUES (?, \'release_controller_test\', \'published\', \'h707\', \'\', \'test.gtfw\', \'test/storage\', 8, ?, 4, ?, NULL, NULL, ?, ?, ?, NULL, NULL, ?, ?)',
        );
        $statement->execute(['rel_controller_test', hash('sha256', 'package', true), hash('sha256', 'payload', true), $userId, $userId, $date, $date, $date]);

        return (int) $this->pdo->lastInsertId();
    }

    private function assignment(int $userId, int $deviceId, int $releaseId, string $status, DateTimeImmutable $createdAt): int
    {
        $date = $createdAt->format('Y-m-d H:i:s.v');
        $command = $this->pdo->prepare('INSERT INTO ' . $this->tables->resolve('device_commands') . ' (public_id, device_id, created_by_user_id, command_type, command_payload, status, created_at, updated_at) VALUES (?, ?, ?, \'firmware_update\', \'{}\', \'pending\', ?, ?)');
        $command->execute(['cmd_controller_' . bin2hex(random_bytes(8)), $deviceId, $userId, $date, $date]);
        $commandId = (int) $this->pdo->lastInsertId();
        $assignment = $this->pdo->prepare(
            'INSERT INTO ' . $this->tables->resolve('firmware_update_assignments') . ' (public_id, device_id, firmware_release_id, initiated_by_user_id, command_id, update_policy, status, observed_board_target, observed_board_revision, failure_code, created_at, updated_at) VALUES (?, ?, ?, ?, ?, \'wifi_only\', ?, \'h707\', NULL, NULL, ?, ?)',
        );
        $assignment->execute(['fua_controller_' . bin2hex(random_bytes(8)), $deviceId, $releaseId, $userId, $commandId, $status, $date, $date]);

        return (int) $this->pdo->lastInsertId();
    }
}
