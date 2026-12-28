<?php

declare(strict_types=1);

namespace TrackingPlatform\Tests\Integration\Sharing;

use DateTimeImmutable;
use DateTimeZone;
use PHPUnit\Framework\TestCase;
use TrackingPlatform\Auth\AccessPolicy;
use TrackingPlatform\Auth\PdoAccessRepository;
use TrackingPlatform\Auth\PdoAccountStore;
use TrackingPlatform\Auth\PasswordService;
use TrackingPlatform\Devices\DeviceDeletionService;
use TrackingPlatform\Devices\DeviceException;
use TrackingPlatform\Devices\DeviceService;
use TrackingPlatform\Devices\PdoDeviceRepository;
use TrackingPlatform\Shared\Config\LimitsConfig;
use TrackingPlatform\Shared\Database\MigrationCatalog;
use TrackingPlatform\Shared\Database\MigrationRunner;
use TrackingPlatform\Shared\Database\NullSchemaPreflight;
use TrackingPlatform\Shared\Database\ProtectedMigrationSourceReader;
use TrackingPlatform\Shared\Database\SchemaMigrationsRepository;
use TrackingPlatform\Shared\Database\SqlScriptParser;
use TrackingPlatform\Shared\Database\TableNameResolver;
use TrackingPlatform\Shared\Security\TokenService;
use TrackingPlatform\Shared\Storage\ProtectedFileStore;
use TrackingPlatform\Sharing\PdoSharingRepository;
use TrackingPlatform\Sharing\SharingException;
use TrackingPlatform\Sharing\SharingService;
use TrackingPlatform\Tests\Support\DatabaseTestCase;
use TrackingPlatform\Tests\Support\FrozenClock;

final class SharingServiceTest extends DatabaseTestCase
{
    private PasswordService $passwords;
    private FrozenClock $clock;

    protected function setUp(): void
    {
        parent::setUp();
        $this->migrate();
        $this->passwords = new PasswordService(str_repeat('p', 32), false);
        $this->clock = new FrozenClock(new DateTimeImmutable('2026-10-15 12:00:00.000', new DateTimeZone('UTC')));
    }

    public function testAccountManageGrantAllowsManagerToCreateForOwnersAccount(): void
    {
        $owner = $this->user('share-owner@example.test');
        $manager = $this->user('share-manager@example.test');
        $sharing = $this->sharing();
        $sharing->grant($owner, $owner, $manager, 'account', null, 'manage');

        $deviceService = $this->devices();
        $device = $deviceService->create($manager, $owner, 'Employee tracker');

        self::assertSame($owner, $device->ownerUserId);
    }

    public function testAccountReadGrantCoversFutureDevicesButCannotManageThem(): void
    {
        $owner = $this->user('share-read-owner@example.test');
        $reader = $this->user('share-reader@example.test');
        $sharing = $this->sharing();
        $sharing->grant($owner, $owner, $reader, 'account', null, 'read');
        $devices = $this->devices();
        $first = $devices->create($owner, $owner, 'First tracker');
        $second = $devices->create($owner, $owner, 'Future tracker');

        self::assertSame([$first->id, $second->id], array_map(static fn($device): int => $device->id, $devices->list($reader)));
        $this->expectException(DeviceException::class);
        $devices->update($reader, $first->id, 'Reader cannot rename');
    }

    public function testDeviceManagerCanUpdateAndDeleteOnlyGrantedDevice(): void
    {
        $owner = $this->user('share-device-owner@example.test');
        $manager = $this->user('share-device-manager@example.test');
        $devices = $this->devices();
        $device = $devices->create($owner, $owner, 'Managed tracker');
        $this->sharing()->grant($owner, $owner, $manager, 'device', $device->id, 'manage');

        $updated = $devices->update($manager, $device->id, 'Managed tracker renamed');
        self::assertSame('Managed tracker renamed', $updated->name);
        $devices->delete($manager, $device->id);
        self::assertNull($devices->findByPublicId($device->publicId));
    }

    public function testAnonymousLinkReturnsOnlyLatestValidPositionAndRevocationBlocksIt(): void
    {
        $owner = $this->user('share-position-owner@example.test');
        $deviceService = $this->devices();
        $device = $deviceService->create($owner, $owner, 'Tracker');
        $deviceToken = (new TokenService())->generate('dvt_');
        $deviceService->importToken($owner, $device->id, $deviceToken);
        $query = $this->pdo->query('SELECT id FROM ' . $this->tables->resolve('device_tokens') . ' WHERE device_id = ' . $device->id);
        self::assertNotFalse($query);
        $tokenId = (int) $query->fetchColumn();
        $measuredAt = '2026-10-15 11:59:00.000';
        $insert = $this->pdo->prepare(
            'INSERT INTO ' . $this->tables->resolve('positions')
            . ' (device_id, device_token_id, identity_kind, recording_id, identity_hash, measured_at, sequence, received_at, latitude, longitude, raw_payload, payload_hash, ingest_request_hash, batch_index, validation_status, validation_errors, usable_position, created_at)'
            . ' VALUES (:device, :token, :kind, NULL, :identity, :measured, NULL, :received, :latitude, :longitude, :raw, :payload, :request, 0, :status, :errors, 1, :created)',
        );
        $insert->execute([
            'device' => $device->id,
            'token' => $tokenId,
            'kind' => 'measured_at',
            'identity' => random_bytes(32),
            'measured' => $measuredAt,
            'received' => $measuredAt,
            'latitude' => '47.8561000',
            'longitude' => '12.3468000',
            'raw' => '{}',
            'payload' => random_bytes(32),
            'request' => random_bytes(32),
            'status' => 'valid_position',
            'errors' => '[]',
            'created' => $measuredAt,
        ]);

        $sharing = $this->sharing();
        $created = $sharing->createAnonymousLink($owner, $device->id, 'Family');
        $position = $sharing->anonymousPosition($created['token']);
        self::assertSame(47.8561, $position->latitude);
        self::assertSame(12.3468, $position->longitude);
        $newer = $this->clock->now()->modify('+1 hour');
        $this->pdo->prepare('UPDATE ' . $this->tables->resolve('devices') . ' SET current_measured_at=?,current_latitude=?,current_longitude=? WHERE id=?')
            ->execute([$newer->format('Y-m-d H:i:s.v'), 48.5, 11.5, $device->id]);
        $marker = $sharing->anonymousPosition($created['token']);
        self::assertSame(48.5, $marker->latitude);
        self::assertEquals($newer, $marker->measuredAt);
        $repository = new PdoSharingRepository($this->pdo, $this->tables);
        $later = $this->clock->now()->modify('+10 seconds');
        self::assertNotNull($repository->findPublicPosition(hash('sha256', $created['token'], true), $later));
        self::assertNotNull($repository->findPublicPosition(hash('sha256', $created['token'], true), $this->clock->now()));
        self::assertEquals($later, $repository->findLinkById($created['link']->id)?->lastUsedAt);
        $this->clock->advance('PT11S');

        $sharing->revokeAnonymousLink($owner, $created['link']->id);
        $this->expectException(SharingException::class);
        $this->expectExceptionMessage('share_unavailable');
        $sharing->anonymousPosition($created['token']);
    }

    public function testDelegatedManagerCannotCreateOrRevokeAnonymousLinks(): void
    {
        $owner = $this->user('share-owner-2@example.test');
        $manager = $this->user('share-manager-2@example.test');
        $device = $this->devices()->create($owner, $owner, 'Tracker');
        $this->sharing()->grant($owner, $owner, $manager, 'device', $device->id, 'manage');

        $this->expectException(SharingException::class);
        $this->expectExceptionMessage('forbidden');
        $this->sharing()->createAnonymousLink($manager, $device->id, 'No');
    }

    public function testOwnerEditsOnlyPermissionAndKeepsScopeAndDevice(): void
    {
        $owner = $this->user('share-owner-edit@example.test');
        $grantee = $this->user('share-grantee-edit@example.test');
        $device = $this->devices()->create($owner, $owner, 'Tracker')->id;
        $sharing = $this->sharing();
        $grant = $sharing->grant($owner, $owner, $grantee, 'device', $device, 'read');

        $sharing->updateGrant($owner, $grant->id, 'manage');
        self::assertSame('device', $sharing->listGrantsForDevice($owner, $device)[0]->scopeKind);
        self::assertSame($device, $sharing->listGrantsForDevice($owner, $device)[0]->deviceId);
        self::assertSame('manage', $sharing->listGrantsForDevice($owner, $device)[0]->permission);
        self::assertSame('share-grantee-edit@example.test', $sharing->listGrantsForDevice($owner, $device)[0]->granteeEmail);

        $link = $sharing->createAnonymousLink($owner, $device, 'Public');
        $sharing->revokeAnonymousLinkByPublicId($owner, $link['link']->publicId);
        $statement = $this->pdo->prepare('SELECT revoked_at FROM ' . $this->tables->resolve('device_share_links') . ' WHERE public_id = ?');
        $statement->execute([$link['link']->publicId]);
        self::assertIsString($statement->fetchColumn());
    }

    public function testDuplicateActiveGrantIsRejectedEvenWithDifferentPermission(): void
    {
        $owner = $this->user('share-owner-dup@example.test');
        $grantee = $this->user('share-grantee-dup@example.test');
        $device = $this->devices()->create($owner, $owner, 'Tracker')->id;
        $sharing = $this->sharing();
        $sharing->grant($owner, $owner, $grantee, 'device', $device, 'read');

        $this->expectException(SharingException::class);
        $this->expectExceptionMessage('grant_exists');
        $sharing->grant($owner, $owner, $grantee, 'device', $device, 'manage');
    }

    public function testGrantToSelfIsRejected(): void
    {
        $owner = $this->user('share-owner-self@example.test');
        $sharing = $this->sharing();

        $this->expectException(SharingException::class);
        $this->expectExceptionMessage('grant_values');
        $sharing->grant($owner, $owner, $owner, 'account', null, 'read');
    }

    public function testDuplicateActiveAccountGrantIsRejected(): void
    {
        $owner = $this->user('share-owner-dup-account@example.test');
        $grantee = $this->user('share-grantee-dup-account@example.test');
        $sharing = $this->sharing();
        $sharing->grant($owner, $owner, $grantee, 'account', null, 'read');

        $this->expectException(SharingException::class);
        $this->expectExceptionMessage('grant_exists');
        $sharing->grant($owner, $owner, $grantee, 'account', null, 'manage');
    }

    public function testGrantCanBeRecreatedAfterRevoke(): void
    {
        $owner = $this->user('share-owner-recreate@example.test');
        $grantee = $this->user('share-grantee-recreate@example.test');
        $device = $this->devices()->create($owner, $owner, 'Tracker')->id;
        $sharing = $this->sharing();
        $grant = $sharing->grant($owner, $owner, $grantee, 'device', $device, 'read');
        $sharing->revokeGrant($owner, $grant->id);

        $recreated = $sharing->grant($owner, $owner, $grantee, 'device', $device, 'manage');
        self::assertSame($device, $recreated->deviceId);
        self::assertSame('manage', $recreated->permission);
        self::assertNull($recreated->revokedAt);
    }

    public function testUpdateAfterRevokeCannotReportSuccessOrChangeTheGrant(): void
    {
        $owner = $this->user('share-owner-revoked@example.test');
        $grantee = $this->user('share-grantee-revoked@example.test');
        $device = $this->devices()->create($owner, $owner, 'Tracker')->id;
        $sharing = $this->sharing();
        $grant = $sharing->grant($owner, $owner, $grantee, 'device', $device, 'read');
        $sharing->revokeGrant($owner, $grant->id);

        $this->expectException(SharingException::class);
        try {
            $sharing->updateGrant($owner, $grant->id, 'manage');
        } finally {
            $statement = $this->pdo->prepare('SELECT scope_kind, device_id, permission, revoked_at FROM ' . $this->tables->resolve('device_access_grants') . ' WHERE id = ?');
            $statement->execute([$grant->id]);
            $row = $statement->fetch(\PDO::FETCH_ASSOC);
            self::assertIsArray($row);
            self::assertSame('device', $row['scope_kind']);
            if (!is_int($row['device_id']) && !is_string($row['device_id'])) {
                self::fail('The grant device id must be numeric.');
            }
            self::assertSame((string) $device, (string) $row['device_id']);
            self::assertSame('read', $row['permission']);
            self::assertNotNull($row['revoked_at']);
        }
    }

    private function sharing(): SharingService
    {
        return new SharingService(
            new PdoSharingRepository($this->pdo, $this->tables),
            new AccessPolicy(new PdoAccessRepository($this->pdo, $this->tables)),
            $this->clock,
        );
    }

    private function devices(): DeviceService
    {
        $repository = new PdoDeviceRepository($this->pdo, $this->tables);
        return new DeviceService(
            $repository,
            new AccessPolicy(new PdoAccessRepository($this->pdo, $this->tables)),
            new PdoAccountStore($this->pdo, $this->tables),
            new DeviceDeletionService($repository),
            new LimitsConfig(10, 100),
            $this->clock,
        );
    }

    private function user(string $email): int
    {
        $accounts = new PdoAccountStore($this->pdo, $this->tables);
        $now = $this->clock->now();
        $user = $accounts->createPendingUser($email, $this->passwords->hash('owner password 12'), 'de', $now);
        return $accounts->activateUser($user->id, $now)->id;
    }

    private function migrate(): void
    {
        $directory = dirname(__DIR__, 3) . '/source/database/migrations';
        $store = new ProtectedFileStore($directory);
        $catalog = new MigrationCatalog($directory, new ProtectedMigrationSourceReader($store));
        (new MigrationRunner($this->pdo, $catalog, $this->tables, new SchemaMigrationsRepository($this->tables), new SqlScriptParser(), new NullSchemaPreflight()))->apply();
    }
}
