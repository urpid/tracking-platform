<?php

declare(strict_types=1);

namespace TrackingPlatform\Auth;

if (PHP_SAPI !== 'cli') {
    $scriptFilename = $_SERVER['SCRIPT_FILENAME'] ?? null;
    if (is_string($scriptFilename) && realpath($scriptFilename) === realpath(__FILE__)) {
        http_response_code(404);
        exit;
    }
}

final class AccessPolicy
{
    public function __construct(private readonly AccessRepository $repository) {}

    public function isOperator(int $userId): bool
    {
        return $userId > 0 && $this->repository->isActiveOperator($userId);
    }

    public function effectiveDevicePermission(int $granteeUserId, int $ownerUserId, int $deviceId): ?string
    {
        if ($granteeUserId < 1 || $ownerUserId < 1 || $deviceId < 1) {
            return null;
        }
        if (!$this->repository->isActiveUser($granteeUserId) || !$this->repository->isActiveUser($ownerUserId)) {
            return null;
        }
        if ($granteeUserId === $ownerUserId) {
            return 'manage';
        }

        $permissions = $this->repository->effectiveDevicePermissions($granteeUserId, $ownerUserId, $deviceId);
        if (in_array('manage', $permissions, true)) {
            return 'manage';
        }
        if (in_array('read', $permissions, true)) {
            return 'read';
        }

        return null;
    }

    public function canReadDevice(int $userId, int $ownerUserId, int $deviceId): bool
    {
        return $this->effectiveDevicePermission($userId, $ownerUserId, $deviceId) !== null;
    }

    public function canManageDevice(int $userId, int $ownerUserId, int $deviceId): bool
    {
        return $this->effectiveDevicePermission($userId, $ownerUserId, $deviceId) === 'manage';
    }

    public function canManageAccount(int $granteeUserId, int $ownerUserId): bool
    {
        if ($granteeUserId < 1 || $ownerUserId < 1) {
            return false;
        }
        if (!$this->repository->isActiveUser($granteeUserId) || !$this->repository->isActiveUser($ownerUserId)) {
            return false;
        }
        if ($granteeUserId === $ownerUserId) {
            return true;
        }

        return $this->repository->canManageAccount($granteeUserId, $ownerUserId);
    }

    public function canManageGrants(int $actorUserId, int $ownerUserId): bool
    {
        return $actorUserId === $ownerUserId && $this->repository->isActiveUser($actorUserId);
    }

    public function canManageUsers(int $actorUserId): bool
    {
        return $this->isOperator($actorUserId);
    }

    public function canDeleteUser(int $actorUserId, int $targetUserId): bool
    {
        if ($actorUserId === $targetUserId) {
            return $this->repository->isActiveUser($actorUserId)
                && (!$this->repository->isActiveOperator($targetUserId) || $this->repository->countActiveOperators() > 1);
        }

        return $this->canManageUsers($actorUserId)
            && (!$this->repository->isActiveOperator($targetUserId) || $this->repository->countActiveOperators() > 1);
    }

    public function canChangeUserStatus(int $actorUserId, int $targetUserId, bool $suspend): bool
    {
        if (!$this->canManageUsers($actorUserId)) {
            return false;
        }
        if (!$suspend && $actorUserId === $targetUserId) {
            return true;
        }
        if ($this->repository->isActiveOperator($targetUserId) && $this->repository->countActiveOperators() < 2) {
            return false;
        }

        return true;
    }
}
