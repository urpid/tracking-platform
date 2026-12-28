<?php

declare(strict_types=1);

namespace TrackingPlatform\Tests\Integration\Activities;

use DateTimeImmutable;
use DateTimeZone;
use PDO;
use PHPUnitFrameworkTestCase;
use TrackingPlatform\Activities\ActivityController;
use TrackingPlatform\Activities\ActivityException;
use TrackingPlatform\Activities\ActivityService;
use TrackingPlatform\Auth\AccessPolicy;
use TrackingPlatform\Auth\CsrfService;
use TrackingPlatform\Auth\PdoAccessRepository;
use TrackingPlatform\Auth\PdoAccountStore;
use TrackingPlatform\Auth\PasswordService;
use TrackingPlatform\Auth\PdoSessionStore;
use TrackingPlatform\Auth\SessionService;
use TrackingPlatform\Devices\DeviceDeletionService;
use TrackingPlatform\Devices\DeviceException;
use TrackingPlatform\Devices\DeviceService;
use TrackingPlatform\Devices\PdoDeviceRepository;
use TrackingPlatform\Shared\Config\LimitsConfig;
use TrackingPlatform\Shared\Config\SessionConfig;
use TrackingPlatform\Shared\Database\MigrationRunnerFactory;
use TrackingPlatform\Shared\Http\HttpException;
use TrackingPlatform\Shared\Http\Request;
use TrackingPlatform\Shared\Http\Router;
use TrackingPlatform\Shared\Security\TokenService;
use TrackingPlatform\Shared\Storage\ProtectedFileStore;
use TrackingPlatform\Tests\Support\DatabaseTestCase;
use TrackingPlatform\Tests\Support\FrozenClock;

final class ActivityServiceTest extends DatabaseTestCase
{
    private FrozenClock $clock;
    private PasswordService $passwords;
    private TokenService $tokens;
    private PdoAccountStore $accounts;
    private DeviceService $devices;

    protected function setUp(): void
    {
        parent::setUp();
        MigrationRunnerFactory::create($this->pdo, $this->tables, dirname(__DIR__, 3) . '/source/database/migrations')->apply();
        $this->clock = new FrozenClock(new DateTimeImmutable('2026-10-15 12:00:00.000', new DateTimeZone('UTC')));
        $this->passwords = new PasswordService(str_repeat('a', 32), false);
        $this->tokens = new TokenService();
        $this->accounts = new PdoAccountStore($this->pdo, $this->tables);
        $repository = new PdoDeviceRepository($this->pdo, $this->tables);
        $this->devices = new DeviceService($repository, new AccessPolicy(new PdoAccessRepository($this->pdo, $this->tables)), $this->accounts, new DeviceDeletionService($repository), new LimitsConfig(10, 100), $this->clock, $this->tokens);
    }

    public function testOwnerAndReadonlyGranteeCanListDetailAndPagePositionsInUtc(): void
    {
        $owner = $this->user('activity-owner');
        $reader = $this->user('activity-reader');
        $device = $this->devices->create($owner, $owner, 'Activity tracker');
        $this->grantRead($owner, $reader, $device->id);
        $positions = $this->positions($device->id, 3);
        $this->pdo->prepare('UPDATE ' . $this->tables->resolve('positions') . ' SET satellites = 14, hdop = 0.8 WHERE id = ?')->execute([$positions[2]]);
        $activityPublicId = $this->activity($owner, $device->id, $positions);
        $otherDevice = $this->devices->create($owner, $owner, 'Other activity tracker');
        $crossDevicePosition = $this->positions($otherDevice->id, 1)[0];
        $this->linkPosition($activityPublicId, $crossDevicePosition);
        $this->activity($owner, $device->id, []);
        $service = $this->service();

        $list = $service->listPageForUser($owner, $device->id, 1, 0);
        self::assertCount(1, $list->activities);
        self::assertTrue($list->hasMore);
        self::assertSame('completed', $list->activities[0]->status);

        $detail = $service->detailPageForUser($reader, $device->id, $activityPublicId, 2, 0);
        self::assertSame($activityPublicId, $detail['activity']->publicId);
        self::assertCount(2, $detail['positions']->positions);
        self::assertTrue($detail['positions']->hasMore);
        self::assertSame('UTC', $detail['positions']->positions[0]->measuredAt->getTimezone()->getName());

        $secondPage = $service->detailPageForUser($reader, $device->id, $activityPublicId, 2, 2);
        self::assertCount(1, $secondPage['positions']->positions);
        self::assertFalse($secondPage['positions']->hasMore);
        self::assertSame(47.8563, $secondPage['positions']->positions[0]->latitude);
        self::assertNull($detail['positions']->positions[0]->satellites);
        self::assertNull($detail['positions']->positions[0]->hdop);
        self::assertSame(14, $secondPage['positions']->positions[0]->satellites);
        self::assertSame(0.8, $secondPage['positions']->positions[0]->hdop);
    }

    public function testForeignAndOperatorWithoutGrantAreForbiddenAndUnknownActivityIsNotFound(): void
    {
        $owner = $this->user('activity-owner-privacy');
        $foreign = $this->user('activity-foreign');
        $operator = $this->user('activity-operator');
        $this->operator($operator);
        $device = $this->devices->create($owner, $owner, 'Private activity tracker');
        $activityPublicId = $this->activity($owner, $device->id, $this->positions($device->id, 1));
        $service = $this->service();

        try {
            $service->listPageForUser($foreign, $device->id);
            self::fail('A foreign user listed activities.');
        } catch (DeviceException $exception) {
            self::assertSame('forbidden', $exception->reason);
        }
        try {
            $service->listPageForUser($operator, $device->id);
            self::fail('An operator without a device grant listed activities.');
        } catch (DeviceException $exception) {
            self::assertSame('forbidden', $exception->reason);
        }
        try {
            $service->detailPageForUser($owner, $device->id, 'act_unknown', 500, 0);
            self::fail('An unknown activity was returned.');
        } catch (ActivityException $exception) {
            self::assertSame('activity_not_found', $exception->reason);
        }

        $this->assertNoActivityMutationRoute($service, $device->publicId, $activityPublicId);
    }

    public function testControllerServesPrivateApiAndBrowserRoutesWithReadScope(): void
    {
        $owner = $this->user('activity-controller-owner');
        $reader = $this->user('activity-controller-reader');
        $foreign = $this->user('activity-controller-foreign');
        $device = $this->devices->create($owner, $owner, 'Controller activity tracker');
        $this->grantRead($owner, $reader, $device->id);
        $activityPublicId = $this->activity($owner, $device->id, $this->positions($device->id, 1));
        $sessions = new SessionService(new PdoSessionStore($this->pdo, $this->tables), $this->clock, new SessionConfig('activity_controller_session', false, true, 'Lax', 3600, 86400), $this->tokens, str_repeat('s', 32), userStatus: $this->accounts);
        $router = new Router();
        (new ActivityController($this->service(), $this->devices, $sessions, new CsrfService(), new SessionConfig('activity_controller_session', false, true, 'Lax', 3600, 86400), dirname(__DIR__, 3) . '/source/templates', new AccessPolicy(new PdoAccessRepository($this->pdo, $this->tables))))->registerRoutes($router);
        $ownerSession = $sessions->create($owner)->token;
        $readerSession = $sessions->create($reader)->token;
        $foreignSession = $sessions->create($foreign)->token;

        $ownerList = $router->dispatch(new Request('GET', 'api/v1/web/devices/' . $device->publicId . '/activities', cookies: ['activity_controller_session' => $ownerSession]));
        self::assertSame(200, $ownerList->status);
        self::assertIsString($ownerList->body);
        self::assertStringContainsString($activityPublicId, $ownerList->body);
        $readerDetail = $router->dispatch(new Request('GET', 'api/v1/web/devices/' . $device->publicId . '/activities/' . $activityPublicId, cookies: ['activity_controller_session' => $readerSession]));
        self::assertSame(200, $readerDetail->status);
        $browser = $router->dispatch(new Request('GET', 'de/geraete/' . $device->publicId . '/aktivitaeten', cookies: ['activity_controller_session' => $ownerSession]));
        self::assertSame(200, $browser->status);
        self::assertIsString($browser->body);
        self::assertStringContainsString('Controller activity tracker', $browser->body);

        try {
            $router->dispatch(new Request('GET', 'api/v1/web/devices/' . $device->publicId . '/activities', cookies: ['activity_controller_session' => $foreignSession]));
            self::fail('A foreign user accessed the activity API.');
        } catch (HttpException $exception) {
            self::assertSame(403, $exception->status);
        }
        try {
            $router->dispatch(new Request('GET', 'api/v1/web/devices/' . $device->publicId . '/activities/act_unknown', cookies: ['activity_controller_session' => $ownerSession]));
            self::fail('An unknown activity was returned by the API.');
        } catch (HttpException $exception) {
            self::assertSame(404, $exception->status);
        }
    }

    private function service(): ActivityService
    {
        return new ActivityService($this->devices, new \TrackingPlatform\Activities\PdoActivityRepository($this->pdo, $this->tables));
    }

    /** @param list<int> $positionIds */
    private function activity(int $ownerId, int $deviceId, array $positionIds): string
    {
        $publicId = 'act_' . bin2hex(random_bytes(8));
        $date = $this->clock->now()->format('Y-m-d H:i:s.v');
        $statement = $this->pdo->prepare('INSERT INTO ' . $this->tables->resolve('activities') . ' (public_id, device_id, created_by_user_id, client_activity_id, activity_type, status, started_at, ended_at, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
        $statement->execute([$publicId, $deviceId, $ownerId, 'client-' . bin2hex(random_bytes(4)), 'training', 'completed', '2026-10-15 11:00:00.000', '2026-10-15 11:30:00.000', $date, $date]);
        $activityId = (int) $this->pdo->lastInsertId();
        $link = $this->pdo->prepare('INSERT INTO ' . $this->tables->resolve('activity_positions') . ' (activity_id, position_id, created_at) VALUES (?, ?, ?)');
        foreach ($positionIds as $positionId) {
            $link->execute([$activityId, $positionId, $date]);
        }

        return $publicId;
    }

    /** @return list<int> */
    private function positions(int $deviceId, int $count): array
    {
        $token = $this->tokens->generate('dvt_');
        $this->devices->importToken($this->ownerIdForDevice($deviceId), $deviceId, $token);
        $tokenIdStatement = $this->pdo->prepare('SELECT id FROM ' . $this->tables->resolve('device_tokens') . ' WHERE device_id = ? ORDER BY id DESC LIMIT 1');
        $tokenIdStatement->execute([$deviceId]);
        $tokenId = (int) $tokenIdStatement->fetchColumn();
        $insert = $this->pdo->prepare('INSERT INTO ' . $this->tables->resolve('positions') . ' (device_id, device_token_id, identity_kind, recording_id, identity_hash, measured_at, sequence, received_at, latitude, longitude, raw_payload, payload_hash, ingest_request_hash, batch_index, validation_status, validation_errors, usable_position, created_at) VALUES (?, ?, ?, NULL, ?, ?, NULL, ?, ?, ?, ?, ?, ?, ?, ?, ?, 1, ?)');
        $ids = [];
        for ($index = 0; $index < $count; $index++) {
            $measured = sprintf('2026-10-15 11:%02d:00.000', $index);
            $raw = json_encode(['timestamp' => str_replace(' ', 'T', $measured), 'latitude' => 47.8561 + ($index / 10000), 'longitude' => 12.3468], JSON_THROW_ON_ERROR);
            $insert->execute([$deviceId, $tokenId, 'measured_at', random_bytes(32), $measured, $measured, 47.8561 + ($index / 10000), 12.3468, $raw, random_bytes(32), random_bytes(32), $index, 'valid_position', '[]', $measured]);
            $ids[] = (int) $this->pdo->lastInsertId();
        }

        return $ids;
    }

    private function ownerIdForDevice(int $deviceId): int
    {
        $statement = $this->pdo->prepare('SELECT owner_user_id FROM ' . $this->tables->resolve('devices') . ' WHERE id = ?');
        $statement->execute([$deviceId]);
        return (int) $statement->fetchColumn();
    }

    private function grantRead(int $ownerId, int $readerId, int $deviceId): void
    {
        $date = $this->clock->now()->format('Y-m-d H:i:s.v');
        $this->pdo->prepare('INSERT INTO ' . $this->tables->resolve('device_access_grants') . ' (owner_user_id, grantee_user_id, scope_kind, device_id, permission, created_at, revoked_at, revoked_by_user_id) VALUES (?, ?, ?, ?, ?, ?, NULL, NULL)')->execute([$ownerId, $readerId, 'device', $deviceId, 'read', $date]);
    }

    private function linkPosition(string $activityPublicId, int $positionId): void
    {
        $activity = $this->pdo->prepare('SELECT id FROM ' . $this->tables->resolve('activities') . ' WHERE public_id = ?');
        $activity->execute([$activityPublicId]);
        $activityId = (int) $activity->fetchColumn();
        $this->pdo->prepare('INSERT INTO ' . $this->tables->resolve('activity_positions') . ' (activity_id, position_id, created_at) VALUES (?, ?, ?)')->execute([$activityId, $positionId, $this->clock->now()->format('Y-m-d H:i:s.v')]);
    }

    private function operator(int $userId): void
    {
        $date = $this->clock->now()->format('Y-m-d H:i:s.v');
        $this->pdo->prepare('INSERT INTO ' . $this->tables->resolve('user_roles') . ' (user_id, role_key, granted_by_user_id, granted_at, revoked_at) VALUES (?, ?, ?, ?, NULL)')->execute([$userId, 'operator', $userId, $date]);
    }

    private function user(string $prefix): int
    {
        $now = $this->clock->now();
        $pending = $this->accounts->createPendingUser($prefix . '-' . bin2hex(random_bytes(4)) . '@example.test', $this->passwords->hash('activity password 12'), 'de', $now);
        return $this->accounts->activateUser($pending->id, $now)->id;
    }

    private function assertNoActivityMutationRoute(ActivityService $service, string $devicePublicId, string $activityPublicId): void
    {
        $sessions = new SessionService(new PdoSessionStore($this->pdo, $this->tables), $this->clock, new SessionConfig('activity_test_session', false, true, 'Lax', 3600, 86400), $this->tokens, str_repeat('s', 32), userStatus: $this->accounts);
        $controller = new ActivityController($service, $this->devices, $sessions, new CsrfService(), new SessionConfig('activity_test_session', false, true, 'Lax', 3600, 86400), dirname(__DIR__, 3) . '/source/templates', new AccessPolicy(new PdoAccessRepository($this->pdo, $this->tables)));
        $router = new Router();
        $controller->registerRoutes($router);
        try {
            $router->dispatch(new Request('POST', 'api/v1/web/devices/' . $devicePublicId . '/activities/' . $activityPublicId));
            self::fail('An activity mutation route was accepted.');
        } catch (HttpException $exception) {
            self::assertSame(405, $exception->status);
        }
    }
}
