<?php

declare(strict_types=1);

namespace TrackingPlatform\Tests\Integration\Devices;

use PHPUnit\Framework\TestCase;
use TrackingPlatform\Auth\AccessPolicy;
use TrackingPlatform\Auth\PdoAccessRepository;
use TrackingPlatform\Auth\PasswordService;
use TrackingPlatform\Auth\PdoAccountStore;
use TrackingPlatform\Devices\DeviceException;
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
use TrackingPlatform\Shared\Database\TableNameResolver;
use TrackingPlatform\Shared\Security\TokenService;
use TrackingPlatform\Shared\Storage\ProtectedFileStore;
use TrackingPlatform\Tests\Support\DatabaseTestCase;
use TrackingPlatform\Tests\Support\FrozenClock;

final class DeviceServiceTest extends DatabaseTestCase
{
    private PasswordService $passwords;
    private FrozenClock $clock;

    protected function setUp(): void
    {
        parent::setUp();
        $this->migrate();
        $this->passwords = new PasswordService(str_repeat('p', 32), false);
        $this->clock = new FrozenClock(new \DateTimeImmutable('2026-10-15 12:00:00.000', new \DateTimeZone('UTC')));
    }

    public function testDescriptionsRoundTripTheFullCharacterLimitIncludingMultibyteText(): void
    {
        $owner = $this->user('unicode-description@example.test', 'owner password 12');
        $service = $this->service(10);
        foreach (['a', 'ä', '🙂'] as $character) {
            $description = str_repeat($character, 65535);
            $device = $service->create($owner, $owner, 'Description test', $description);
            self::assertSame($description, $service->find($owner, $device->id)->description);
            self::assertSame($description, $service->update($owner, $device->id, 'Updated', $description)->description);
        }
        $this->expectException(DeviceException::class);
        $this->expectExceptionMessage('device_description');
        $service->create($owner, $owner, 'Too long', str_repeat('🙂', 65536));
    }

    public function testOwnerCreatesDeviceAndLimitIsEnforcedInTransaction(): void
    {
        $owner = $this->user('owner@example.test', 'owner password 12');
        $service = $this->service(1);

        $device = $service->create($owner, $owner, 'H707');
        self::assertStringStartsWith('dev_', $device->publicId);
        self::assertSame($owner, $device->ownerUserId);

        $this->expectException(DeviceException::class);
        $this->expectExceptionMessage('device_limit');
        $service->create($owner, $owner, 'second');
    }

    public function testCreateWithOptionalDeviceTokenAssignsActiveGenerationOneAtomically(): void
    {
        $owner = $this->user('create-token-owner@example.test', 'owner password 12');
        $service = $this->service(10);
        $tokens = new TokenService();
        $token = $tokens->generate('dvt_');

        $device = $service->create($owner, $owner, 'Tracker with token', null, null, $token);
        self::assertTrue($service->hasActiveToken($owner, $device->id));
        $query = $this->pdo->query('SELECT generation_no, status FROM ' . $this->tables->resolve('device_tokens') . ' WHERE device_id = ' . $device->id);
        self::assertNotFalse($query);
        self::assertSame([['generation_no' => 1, 'status' => 'active']], $query->fetchAll(\PDO::FETCH_ASSOC));

        try {
            $service->create($owner, $owner, 'Invalid token device', null, null, 'bad-token');
            self::fail('Invalid token must fail.');
        } catch (DeviceException $exception) {
            self::assertSame('invalid_token', $exception->reason);
        }
        try {
            $service->create($owner, $owner, 'Duplicate token device', null, null, $token);
            self::fail('Duplicate token must fail.');
        } catch (DeviceException $exception) {
            self::assertSame('token_already_registered', $exception->reason);
        }
        self::assertSame(1, (int) $this->pdo->query('SELECT COUNT(*) FROM ' . $this->tables->resolve('devices'))->fetchColumn());
    }

    public function testInitialImportAndReplacementRevokeOnlyPreviousActiveTokenWithoutPassword(): void
    {
        $owner = $this->user('token-owner@example.test', 'owner password 12');
        $service = $this->service(10);
        $device = $service->create($owner, $owner, 'Tracker');
        $tokens = new TokenService();
        $first = $tokens->generate('dvt_');
        $service->importToken($owner, $device->id, $first);
        $second = $tokens->generate('dvt_');
        $result = $service->importToken($owner, $device->id, $second);
        self::assertSame(2, $result->generation);

        $query = $this->pdo->query('SELECT status FROM ' . $this->tables->resolve('device_tokens') . ' WHERE device_id = ' . $device->id . ' ORDER BY generation_no');
        self::assertNotFalse($query);
        self::assertSame(['revoked', 'active'], $query->fetchAll(\PDO::FETCH_COLUMN));
    }

    public function testHasActiveTokenTracksAssignmentAndRevocation(): void
    {
        $owner = $this->user('active-token-owner@example.test', 'owner password 12');
        $service = $this->service(10);
        $device = $service->create($owner, $owner, 'Tracker');

        self::assertFalse($service->hasActiveToken($owner, $device->id));

        $service->importToken($owner, $device->id, (new TokenService())->generate('dvt_'));
        self::assertTrue($service->hasActiveToken($owner, $device->id));

        $service->revokeToken($owner, $device->id);
        self::assertFalse($service->hasActiveToken($owner, $device->id));
    }

    public function testSuspendedUserCannotListAccessibleDevicesThroughTheService(): void
    {
        $owner = $this->user('list-owner@example.test', 'owner password 12');
        $employee = $this->user('list-employee@example.test', 'employee password 12');
        $service = $this->service(10);
        $service->create($owner, $owner, 'Shared tracker');
        $grants = $this->tables->resolve('device_access_grants');
        $this->pdo->prepare(
            'INSERT INTO ' . $grants . ' (owner_user_id, grantee_user_id, scope_kind, device_id, permission, created_at, revoked_at, revoked_by_user_id)'
            . ' VALUES (?, ?, \'account\', NULL, \'read\', ?, NULL, NULL)',
        )->execute([$owner, $employee, $this->clock->now()->format('Y-m-d H:i:s.v')]);

        $this->pdo->prepare('UPDATE ' . $this->tables->resolve('users') . ' SET status = \'suspended\', suspended_at = ? WHERE id = ?')
            ->execute([$this->clock->now()->format('Y-m-d H:i:s.v'), $employee]);

        $this->expectException(DeviceException::class);
        $this->expectExceptionMessage('forbidden');
        $service->list($employee);
    }

    public function testReplacementAfterExplicitRevokeWorksWithoutPassword(): void
    {
        $owner = $this->user('revoke-rotation-owner@example.test', 'owner password 12');
        $service = $this->service(10);
        $tokens = new TokenService();
        $device = $service->create($owner, $owner, 'Tracker');
        $service->importToken($owner, $device->id, $tokens->generate('dvt_'));
        $service->revokeToken($owner, $device->id);

        $replacement = $service->importToken($owner, $device->id, $tokens->generate('dvt_'));
        self::assertSame(2, $replacement->generation);
        self::assertTrue($service->hasActiveToken($owner, $device->id));
    }

    public function testReplacementWithTokenServiceKeepsOneActiveGeneration(): void
    {
        $owner = $this->user('rotation-owner@example.test', 'owner password 12');
        $service = $this->service(10);
        $device = $service->create($owner, $owner, 'Tracker');
        $tokens = new TokenService();
        $service->importToken($owner, $device->id, $tokens->generate('dvt_'));
        $service->importToken($owner, $device->id, $tokens->generate('dvt_'));

        $query = $this->pdo->query('SELECT status FROM ' . $this->tables->resolve('device_tokens') . ' WHERE device_id = ' . $device->id . ' ORDER BY generation_no');
        self::assertNotFalse($query);
        $rows = $query->fetchAll(\PDO::FETCH_COLUMN);
        self::assertSame(['revoked', 'active'], $rows);
    }

    public function testSuspendedActorCannotDeleteOrModifyTokens(): void
    {
        $owner = $this->user('suspended-actor@example.test', 'owner password 12');
        $service = $this->service(10);
        $device = $service->create($owner, $owner, 'Tracker');
        $tokens = new TokenService();
        $service->importToken($owner, $device->id, $tokens->generate('dvt_'));
        $this->pdo->prepare('UPDATE ' . $this->tables->resolve('users') . ' SET status = \'suspended\', suspended_at = ? WHERE id = ?')
            ->execute([$this->clock->now()->format('Y-m-d H:i:s.v'), $owner]);

        foreach ([
            fn() => $service->importToken($owner, $device->id, $tokens->generate('dvt_')),
            fn() => $service->revokeToken($owner, $device->id),
            fn() => $service->delete($owner, $device->id),
        ] as $operation) {
            try {
                $operation();
                self::fail('Suspended actor must be forbidden.');
            } catch (DeviceException $exception) {
                self::assertSame('forbidden', $exception->reason);
            }
        }
    }

    public function testDeletionRemovesTheLogicalDeviceWithoutPassword(): void
    {
        $owner = $this->user('delete-success@example.test', 'owner password 12');
        $service = $this->service(10);
        $device = $service->create($owner, $owner, 'Tracker');
        $service->importToken($owner, $device->id, (new TokenService())->generate('dvt_'));

        $service->delete($owner, $device->id);

        $query = $this->pdo->query('SELECT 1 FROM ' . $this->tables->resolve('devices') . ' WHERE id = ' . $device->id);
        self::assertNotFalse($query);
        self::assertFalse((bool) $query->fetchColumn());
    }

    private function service(int $limit): DeviceService
    {
        $tables = $this->tables;
        $repository = new PdoDeviceRepository($this->pdo, $tables);
        return new DeviceService(
            $repository,
            new AccessPolicy(new PdoAccessRepository($this->pdo, $tables)),
            new PdoAccountStore($this->pdo, $tables),
            new DeviceDeletionService($repository),
            new LimitsConfig($limit, 100),
            $this->clock,
        );
    }

    private function user(string $email, string $password): int
    {
        $accounts = new PdoAccountStore($this->pdo, $this->tables);
        $now = $this->clock->now();
        $user = $accounts->createPendingUser($email, $this->passwords->hash($password), 'de', $now);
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
