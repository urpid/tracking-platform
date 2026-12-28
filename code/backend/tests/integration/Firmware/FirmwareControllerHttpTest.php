<?php

declare(strict_types=1);

namespace TrackingPlatform\Tests\Integration\Firmware;

use DateTimeImmutable;
use DateTimeZone;
use PDO;
use PHPUnit\Framework\TestCase;
use TrackingPlatform\Auth\AccessPolicy;
use TrackingPlatform\Auth\CsrfService;
use TrackingPlatform\Auth\PdoAccessRepository;
use TrackingPlatform\Auth\PdoAccountStore;
use TrackingPlatform\Auth\PasswordService;
use TrackingPlatform\Auth\PdoSessionStore;
use TrackingPlatform\Auth\SessionService;
use TrackingPlatform\Commands\CommandService;
use TrackingPlatform\Commands\PdoCommandRepository;
use TrackingPlatform\Devices\DeviceDeletionService;
use TrackingPlatform\Devices\DeviceService;
use TrackingPlatform\Devices\PdoDeviceRepository;
use TrackingPlatform\Firmware\FirmwareController;
use TrackingPlatform\Firmware\FirmwareException;
use TrackingPlatform\Firmware\FirmwareReadService;
use TrackingPlatform\Firmware\FirmwareService;
use TrackingPlatform\Firmware\PdoFirmwareReadRepository;
use TrackingPlatform\Firmware\PdoFirmwareRepository;
use TrackingPlatform\Positions\PdoPositionRepository;
use TrackingPlatform\Shared\Config\LimitsConfig;
use TrackingPlatform\Shared\Config\SessionConfig;
use TrackingPlatform\Shared\Database\MigrationRunnerFactory;
use TrackingPlatform\Shared\Http\HttpException;
use TrackingPlatform\Shared\Http\Request;
use TrackingPlatform\Shared\Http\Router;
use TrackingPlatform\Shared\Http\UrlGenerator;
use TrackingPlatform\Shared\Security\TokenService;
use TrackingPlatform\Shared\Storage\ProtectedFileStore;
use TrackingPlatform\Tests\Support\DatabaseTestCase;
use TrackingPlatform\Tests\Support\FrozenClock;

final class FirmwareControllerHttpTest extends DatabaseTestCase
{
    private FrozenClock $clock;
    private PasswordService $passwords;
    private TokenService $tokens;
    private PdoAccountStore $accounts;
    private int $operatorId;
    private int $ownerId;
    private int $deviceId;
    private string $deviceToken;
    private string $storageDirectory;
    private FirmwareService $firmware;
    private Router $router;
    private SessionService $sessions;

    protected function setUp(): void
    {
        parent::setUp();
        MigrationRunnerFactory::create($this->pdo, $this->tables, dirname(__DIR__, 3) . '/source/database/migrations')->apply();
        $this->clock = new FrozenClock(new DateTimeImmutable('2026-10-15 12:00:00.000', new DateTimeZone('UTC')));
        $this->passwords = new PasswordService(str_repeat('p', 32), false);
        $this->tokens = new TokenService();
        $this->accounts = new PdoAccountStore($this->pdo, $this->tables);
        $this->operatorId = $this->user('firmware-http-operator');
        $this->ownerId = $this->user('firmware-http-owner');
        $this->insertOperator($this->operatorId);
        $deviceRepository = new PdoDeviceRepository($this->pdo, $this->tables);
        $devices = new DeviceService($deviceRepository, new AccessPolicy(new PdoAccessRepository($this->pdo, $this->tables)), $this->accounts, new DeviceDeletionService($deviceRepository), new LimitsConfig(10, 100), $this->clock, $this->tokens);
        $this->deviceId = $devices->create($this->ownerId, $this->ownerId, 'Firmware HTTP tracker')->id;
        $this->deviceToken = $this->tokens->generate('dvt_');
        $devices->importToken($this->ownerId, $this->deviceId, $this->deviceToken);
        $this->insertHardware();
        $this->storageDirectory = sys_get_temp_dir() . '/tracking-platform-firmware-http-' . bin2hex(random_bytes(8));
        self::assertTrue(mkdir($this->storageDirectory, 0700, true));
        $commands = new CommandService(new PdoCommandRepository($this->pdo, $this->tables), $this->clock);
        $this->firmware = new FirmwareService(new PdoFirmwareRepository($this->pdo, $this->tables), $commands, new AccessPolicy(new PdoAccessRepository($this->pdo, $this->tables)), new ProtectedFileStore($this->storageDirectory), $this->clock, new UrlGenerator('https://example.test/tracker'));
        $read = new FirmwareReadService(new PdoFirmwareReadRepository($this->pdo, $this->tables), new AccessPolicy(new PdoAccessRepository($this->pdo, $this->tables)));
        $sessions = new SessionService(new PdoSessionStore($this->pdo, $this->tables), $this->clock, new SessionConfig('tracking_session', true, true, 'Lax', 43200, 2592000), $this->tokens, str_repeat('k', 32), userStatus: $this->accounts);
        $this->sessions = $sessions;
        $controller = new FirmwareController($this->firmware, $read, $devices, new PdoPositionRepository($this->pdo, $this->tables), $sessions, new CsrfService(), new SessionConfig('tracking_session', true, true, 'Lax', 43200, 2592000), dirname(__DIR__, 3) . '/source/templates', $this->tokens);
        $this->router = new Router();
        $controller->registerRoutes($this->router);
    }

    protected function tearDown(): void
    {
        if (isset($this->storageDirectory)) {
            foreach (glob($this->storageDirectory . '/*') ?: [] as $file) {
                unlink($file);
            }
            @rmdir($this->storageDirectory);
        }
        parent::tearDown();
    }

    public function testAuthenticatedDownloadReturnsOriginalBytesAndWithdrawalBlocksNewDownload(): void
    {
        $bytes = $this->package('0.5.0', 'http-firmware-package');
        $release = $this->firmware->upload($this->operatorId, 'http.gtfw', $bytes);
        $this->firmware->publish($this->operatorId, $release->publicId);
        $command = $this->firmware->assign($this->ownerId, $this->deviceId, $release->publicId, 'wifi_only');
        $assignment = $this->assignmentPublicId($command->id);
        $response = $this->router->dispatch(new Request('GET', 'api/v1/firmware/' . $assignment . '/download', ['authorization' => 'Bearer ' . $this->deviceToken]));
        self::assertSame(200, $response->status);
        self::assertSame($bytes, $response->body);
        $this->firmware->receiveUpdateResult($this->deviceId, $command->id, false, 'download_failed', []);

        $withdrawn = $this->firmware->upload($this->operatorId, 'http-withdrawn.gtfw', $this->package('0.5.1', 'withdrawn-package'));
        $this->firmware->publish($this->operatorId, $withdrawn->publicId);
        $withdrawnCommand = $this->firmware->assign($this->ownerId, $this->deviceId, $withdrawn->publicId, 'wifi_only');
        $withdrawnAssignment = $this->assignmentPublicId($withdrawnCommand->id);
        $this->firmware->withdraw($this->operatorId, $withdrawn->publicId);
        $this->expectException(HttpException::class);
        $this->expectExceptionMessage('download_unavailable');
        $this->router->dispatch(new Request('GET', 'api/v1/firmware/' . $withdrawnAssignment . '/download', ['authorization' => 'Bearer ' . $this->deviceToken]));
    }

    public function testDownloadAuthenticationMaps401AndSuspended403(): void
    {
        $release = $this->firmware->upload($this->operatorId, 'http-auth.gtfw', $this->package('0.5.2', 'auth-package'));
        $this->firmware->publish($this->operatorId, $release->publicId);
        $command = $this->firmware->assign($this->ownerId, $this->deviceId, $release->publicId, 'wifi_only');
        $assignment = $this->assignmentPublicId($command->id);
        try {
            $this->router->dispatch(new Request('GET', 'api/v1/firmware/' . $assignment . '/download'));
            self::fail('Missing bearer token was accepted.');
        } catch (HttpException $exception) {
            self::assertSame(401, $exception->status);
            self::assertSame('60', $exception->headers['Retry-After']);
        }
        $this->pdo->prepare('UPDATE ' . $this->tables->resolve('users') . ' SET status = ?, suspended_at = ? WHERE id = ?')->execute(['suspended', $this->clock->now()->format('Y-m-d H:i:s.v'), $this->ownerId]);
        try {
            $this->router->dispatch(new Request('GET', 'api/v1/firmware/' . $assignment . '/download', ['authorization' => 'Bearer ' . $this->deviceToken]));
            self::fail('Suspended account was accepted.');
        } catch (HttpException $exception) {
            self::assertSame(403, $exception->status);
            self::assertSame('account_suspended', $exception->error);
            self::assertSame('900', $exception->headers['Retry-After']);
        }
    }

    public function testHeadDownloadIsRejectedWithoutStartingDownload(): void
    {
        $bytes = $this->package('0.5.6', 'head-firmware-package');
        $release = $this->firmware->upload($this->operatorId, 'head.gtfw', $bytes);
        $this->firmware->publish($this->operatorId, $release->publicId);
        $command = $this->firmware->assign($this->ownerId, $this->deviceId, $release->publicId, 'wifi_only');
        $assignment = $this->assignmentPublicId($command->id);

        try {
            $this->router->dispatch(new Request('HEAD', 'api/v1/firmware/' . $assignment . '/download', ['authorization' => 'Bearer ' . $this->deviceToken]));
            self::fail('HEAD firmware download was accepted.');
        } catch (HttpException $exception) {
            self::assertSame(405, $exception->status);
            self::assertSame('GET', $exception->headers['Allow']);
        }

        $statement = $this->pdo->prepare('SELECT download_started_at FROM ' . $this->tables->resolve('firmware_update_assignments') . ' WHERE public_id = ?');
        $statement->execute([$assignment]);
        self::assertNull($statement->fetchColumn());
    }

    public function testOpenCommandHasTranslatedBrowserErrorInsteadOfServerFailure(): void
    {
        $release = $this->firmware->upload($this->operatorId, 'busy.gtfw', $this->package('0.5.7', 'busy-package'));
        $this->firmware->publish($this->operatorId, $release->publicId);
        $this->firmware->assign($this->ownerId, $this->deviceId, $release->publicId, 'wifi_only');
        $session = $this->sessions->create($this->ownerId);
        $device = (new PdoDeviceRepository($this->pdo, $this->tables))->findById($this->deviceId);
        self::assertNotNull($device);
        foreach (['de/geraete' => 'Für dieses Gerät ist bereits ein offener Auftrag vorhanden.', 'en/devices' => 'There is already an open command for this device.'] as $base => $message) {
            $response = $this->router->dispatch(new Request('POST', $base . '/' . $device->publicId . '/firmware', form: ['csrf_token' => (new CsrfService())->issue($session->token), 'release_public_id' => $release->publicId, 'update_policy' => 'wifi_only'], cookies: ['tracking_session' => $session->token]));
            self::assertSame(422, $response->status);
            self::assertIsString($response->body);
            self::assertStringContainsString($message, $response->body);
        }
    }

    public function testBrowserAssignRedirectsToDeviceFirmwareSubpage(): void
    {
        $release = $this->firmware->upload($this->operatorId, 'redirect.gtfw', $this->package('0.5.6', 'redirect-package'));
        $this->firmware->publish($this->operatorId, $release->publicId);
        $session = $this->sessions->create($this->ownerId);
        $device = (new PdoDeviceRepository($this->pdo, $this->tables))->findById($this->deviceId);
        self::assertNotNull($device);
        foreach (['de/geraete', 'en/devices'] as $base) {
            $response = $this->router->dispatch(new Request(
                'POST',
                $base . '/' . $device->publicId . '/firmware',
                form: ['csrf_token' => (new CsrfService())->issue($session->token), 'release_public_id' => $release->publicId, 'update_policy' => 'wifi_only'],
                cookies: ['tracking_session' => $session->token],
            ));
            self::assertSame(303, $response->status);
            self::assertSame('index.php?route=' . rawurlencode($base . '/' . $device->publicId . '/firmware'), $response->headers['Location'] ?? null);
            $statement = $this->pdo->prepare('SELECT public_id FROM ' . $this->tables->resolve('device_commands') . ' WHERE device_id = ? ORDER BY id DESC LIMIT 1');
            $statement->execute([$this->deviceId]);
            $commandId = $statement->fetchColumn();
            self::assertIsString($commandId);
            $this->firmware->receiveUpdateResult($this->deviceId, $commandId, false, 'download_failed', []);
        }
    }

    public function testDamagedServerPackageProducesRetryableDownloadFailure(): void
    {
        $release = $this->firmware->upload($this->operatorId, 'damaged.gtfw', $this->package('0.5.8', 'intact-package'));
        $this->firmware->publish($this->operatorId, $release->publicId);
        $command = $this->firmware->assign($this->ownerId, $this->deviceId, $release->publicId, 'wifi_only');
        $assignment = $this->assignmentPublicId($command->id);
        (new ProtectedFileStore($this->storageDirectory))->write($release->storageKey, 'damaged bytes');
        try {
            $this->router->dispatch(new Request('GET', 'api/v1/firmware/' . $assignment . '/download', ['authorization' => 'Bearer ' . $this->deviceToken]));
            self::fail('The damaged package was sent.');
        } catch (HttpException $error) {
            self::assertSame(500, $error->status);
        }
    }

    public function testBearerSchemeCaseDoesNotChangeTokenAcceptance(): void
    {
        $release = $this->firmware->upload($this->operatorId, 'scheme.gtfw', $this->package('0.5.9', 'scheme-package'));
        $this->firmware->publish($this->operatorId, $release->publicId);
        $command = $this->firmware->assign($this->ownerId, $this->deviceId, $release->publicId, 'wifi_only');
        $route = 'api/v1/firmware/' . $this->assignmentPublicId($command->id) . '/download';
        foreach (['bearer', 'BEARER', 'bEaReR'] as $scheme) {
            self::assertSame(200, $this->router->dispatch(new Request('GET', $route, ['authorization' => $scheme . ' ' . $this->deviceToken]))->status);
        }
        try {
            $this->router->dispatch(new Request('GET', $route, ['authorization' => 'Bearer DVT_' . substr($this->deviceToken, 4)]));
            self::fail('The modified token was accepted.');
        } catch (HttpException $error) {
            self::assertSame(401, $error->status);
            self::assertSame('Bearer', $error->headers['WWW-Authenticate'] ?? null);
        }
    }

    private function user(string $prefix): int
    {
        $now = $this->clock->now();
        $user = $this->accounts->createPendingUser($prefix . '-' . bin2hex(random_bytes(4)) . '@example.test', $this->passwords->hash('owner password 12'), 'de', $now);
        return $this->accounts->activateUser($user->id, $now)->id;
    }

    private function insertOperator(int $userId): void
    {
        $statement = $this->pdo->prepare('INSERT INTO ' . $this->tables->resolve('user_roles') . ' (user_id, role_key, granted_by_user_id, granted_at, revoked_at) VALUES (?, ?, ?, ?, NULL)');
        $statement->execute([$userId, 'operator', $userId, $this->clock->now()->format('Y-m-d H:i:s.v')]);
    }

    private function insertHardware(): void
    {
        $date = $this->clock->now()->format('Y-m-d H:i:s.v');
        $this->pdo->prepare('INSERT INTO ' . $this->tables->resolve('device_hardware_state') . ' (device_id, hardware_instance, board_target, board_revision, reported_at, updated_at) VALUES (?, ?, ?, ?, ?, ?)')->execute([$this->deviceId, 'hw-http', 'h707', 'rev_1', $date, $date]);
    }

    private function package(string $version, string $payload): string
    {
        $manifest = json_encode(['format_version' => 3, 'icu_size' => 4, 'icu_sha256' => hash('sha256', 'icu!'), 'firmware_version' => $version, 'board_target' => 'h707', 'board_revision' => 'rev_1', 'payload_size' => strlen($payload), 'payload_sha256' => hash('sha256', $payload)], JSON_THROW_ON_ERROR);
        return pack('a4CCvVV', 'GTFW', 3, 0, 0, strlen($manifest), strlen($payload)) . $manifest . $payload;
    }

    private function assignmentPublicId(string $commandId): string
    {
        $statement = $this->pdo->prepare('SELECT a.public_id FROM ' . $this->tables->resolve('firmware_update_assignments') . ' a INNER JOIN ' . $this->tables->resolve('device_commands') . ' c ON c.id = a.command_id WHERE c.public_id = ?');
        $statement->execute([$commandId]);
        $value = $statement->fetchColumn();
        self::assertIsString($value);
        return $value;
    }
}
