<?php

declare(strict_types=1);

namespace TrackingPlatform\Tests\Integration\DeviceTypes;

use DateTimeImmutable;
use DateTimeZone;
use PHPUnit\Framework\TestCase;
use TrackingPlatform\Auth\AccessPolicy;
use TrackingPlatform\Auth\PdoAccessRepository;
use TrackingPlatform\Auth\PdoAccountStore;
use TrackingPlatform\Auth\PasswordService;
use TrackingPlatform\Devices\DeviceDeletionService;
use TrackingPlatform\Devices\DeviceService;
use TrackingPlatform\Devices\PdoDeviceRepository;
use TrackingPlatform\Shared\Config\LimitsConfig;
use TrackingPlatform\Shared\Database\MigrationCatalog;
use TrackingPlatform\Shared\Database\MigrationRunner;
use TrackingPlatform\Shared\Database\NullSchemaPreflight;
use TrackingPlatform\Shared\Database\ProtectedMigrationSourceReader;
use TrackingPlatform\Shared\Database\SchemaMigrationsRepository;
use TrackingPlatform\Shared\Database\SqlScriptParser;
use TrackingPlatform\Shared\Storage\ProtectedFileStore;
use TrackingPlatform\Tests\Support\DatabaseTestCase;
use TrackingPlatform\Tests\Support\FrozenClock;
use TrackingPlatform\DeviceTypes\PdoDeviceTypeRepository;
use TrackingPlatform\DeviceTypes\DeviceTypeException;
use TrackingPlatform\DeviceTypes\DeviceTypeService;

final class DeviceTypeServiceTest extends DatabaseTestCase
{
    private PasswordService $passwords;
    private FrozenClock $clock;

    protected function setUp(): void
    {
        parent::setUp();
        $this->migrate();
        $this->clock = new FrozenClock(new DateTimeImmutable('2026-10-15 12:00:00.000', new DateTimeZone('UTC')));
        $this->passwords = new PasswordService(str_repeat('p', 32), false);
    }

    public function testDescriptionsRoundTripTheFullCharacterLimitIncludingMultibyteText(): void
    {
        $owner = $this->user('unicode-type-description@example.test');
        $service = $this->service();
        foreach (['a', 'ä', '🙂'] as $character) {
            $description = str_repeat($character, 65535);
            $type = $service->create($owner, $owner, 'Description test', $description);
            self::assertSame($description, $service->find($owner, $type->publicId)->description);
            self::assertSame($description, $service->update($owner, $type->publicId, 'Updated', $description)->description);
        }
        $this->expectException(DeviceTypeException::class);
        $this->expectExceptionMessage('device_type_description');
        $service->create($owner, $owner, 'Too long', str_repeat('🙂', 65536));
    }

    public function testOwnerCreatesUpdatesAndListsDeviceType(): void
    {
        $owner = $this->user('device_type-owner@example.test');
        $service = $this->service();

        $deviceType = $service->create($owner, $owner, 'Mercedes', 'Oldtimer');
        self::assertStringStartsWith('dty_', $deviceType->publicId);
        self::assertSame('Mercedes', $service->list($owner, $owner)[0]->name);

        $updated = $service->update($owner, $deviceType->publicId, 'Mercedes 280', null);
        self::assertSame('Mercedes 280', $updated->name);
        self::assertNull($updated->description);
    }

    public function testManagerMayManageOnlyGrantedAccountDeviceTypes(): void
    {
        $owner = $this->user('device_type-owner-2@example.test');
        $manager = $this->user('device_type-manager@example.test');
        $grant = $this->tables->resolve('device_access_grants');
        $statement = $this->pdo->prepare('INSERT INTO ' . $grant . ' (owner_user_id, grantee_user_id, scope_kind, device_id, permission, created_at, revoked_at, revoked_by_user_id) VALUES (?, ?, ?, NULL, ?, ?, NULL, NULL)');
        $statement->execute([$owner, $manager, 'account', 'manage', $this->clock->now()->format('Y-m-d H:i:s.v')]);

        $deviceType = $this->service()->create($manager, $owner, 'Dienstwagen');
        self::assertSame($owner, $deviceType->ownerUserId);
    }

    public function testDeviceTypeInUseCannotBeDeleted(): void
    {
        $owner = $this->user('device_type-owner-3@example.test');
        $deviceType = $this->service()->create($owner, $owner, 'Assigned');
        $deviceRepository = new PdoDeviceRepository($this->pdo, $this->tables);
        $devices = new DeviceService(
            $deviceRepository,
            new AccessPolicy(new PdoAccessRepository($this->pdo, $this->tables)),
            new PdoAccountStore($this->pdo, $this->tables),
            new DeviceDeletionService($deviceRepository),
            new LimitsConfig(10, 100),
            $this->clock,
        );
        $devices->create($owner, $owner, 'Tracker', null, $deviceType->id);

        $this->expectException(DeviceTypeException::class);
        $this->expectExceptionMessage('device_type_in_use');
        $this->service()->delete($owner, $deviceType->publicId);
    }

    private function service(): DeviceTypeService
    {
        return new DeviceTypeService(
            new PdoDeviceTypeRepository($this->pdo, $this->tables),
            new AccessPolicy(new PdoAccessRepository($this->pdo, $this->tables)),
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
