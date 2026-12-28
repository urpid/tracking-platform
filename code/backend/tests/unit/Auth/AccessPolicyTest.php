<?php

declare(strict_types=1);

namespace TrackingPlatform\BackendTests\Unit\Auth;

use PHPUnit\Framework\TestCase;
use TrackingPlatform\Auth\AccessPolicy;
use TrackingPlatform\Auth\AccessRepository;

final class AccessPolicyTest extends TestCase
{
    public function testOwnerHasManageAndAccountOrDeviceGrantsUseHighestPermission(): void
    {
        $repository = new PolicyRepository();
        $repository->activeUsers = [10, 20];
        $repository->permissions = ['20:10:7' => ['read', 'manage']];
        $policy = new AccessPolicy($repository);

        self::assertSame('manage', $policy->effectiveDevicePermission(10, 10, 7));
        self::assertSame('manage', $policy->effectiveDevicePermission(20, 10, 7));
        self::assertTrue($policy->canReadDevice(20, 10, 7));
        self::assertTrue($policy->canManageDevice(20, 10, 7));
    }

    public function testInactiveOwnerOrGranteeCannotUseAGrant(): void
    {
        $repository = new PolicyRepository();
        $repository->permissions = ['20:10:7' => ['manage']];
        $repository->activeUsers = [20];
        $policy = new AccessPolicy($repository);

        self::assertNull($policy->effectiveDevicePermission(20, 10, 7));
    }

    public function testAccountManageGrantAllowsCreatingForAnOwnersAccount(): void
    {
        $repository = new PolicyRepository();
        $repository->activeUsers = [10, 20];
        $repository->accountManagers = ['20:10'];
        $policy = new AccessPolicy($repository);

        self::assertTrue($policy->canManageAccount(20, 10));
        self::assertTrue($policy->canManageAccount(10, 10));
    }

    public function testOperatorRoleDoesNotGrantForeignDeviceReadAccess(): void
    {
        $repository = new PolicyRepository();
        $repository->activeUsers = [10, 20];
        $repository->operators = [20];
        $policy = new AccessPolicy($repository);

        self::assertTrue($policy->isOperator(20));
        self::assertFalse($policy->canReadDevice(20, 10, 7));
        self::assertFalse($policy->canManageDevice(20, 10, 7));
    }

    public function testLastActiveOperatorCannotBeDeletedOrSuspended(): void
    {
        $repository = new PolicyRepository();
        $repository->activeUsers = [1, 2];
        $repository->operators = [1, 2];
        $repository->operatorCount = 1;
        $policy = new AccessPolicy($repository);

        self::assertFalse($policy->canDeleteUser(1, 1));
        self::assertFalse($policy->canChangeUserStatus(1, 1, true));
        self::assertTrue($policy->canChangeUserStatus(1, 1, false));
    }
}

final class PolicyRepository implements AccessRepository
{
    /** @var list<int> */
    public array $activeUsers = [];
    /** @var list<int> */
    public array $operators = [];
    /** @var array<string, list<string>> */
    public array $permissions = [];
    public int $operatorCount = 0;
    /** @var list<string> */
    public array $accountManagers = [];

    public function isActiveUser(int $userId): bool
    {
        return in_array($userId, $this->activeUsers, true);
    }

    public function isActiveOperator(int $userId): bool
    {
        return in_array($userId, $this->operators, true);
    }

    public function effectiveDevicePermissions(int $granteeUserId, int $ownerUserId, int $deviceId): array
    {
        return $this->permissions[$granteeUserId . ':' . $ownerUserId . ':' . $deviceId] ?? [];
    }

    public function canManageAccount(int $granteeUserId, int $ownerUserId): bool
    {
        return in_array($granteeUserId . ':' . $ownerUserId, $this->accountManagers, true);
    }

    public function countActiveOperators(): int
    {
        return $this->operatorCount;
    }
}
