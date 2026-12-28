<?php

declare(strict_types=1);

namespace TrackingPlatform\Sharing;

if (PHP_SAPI !== 'cli') {
    $scriptFilename = $_SERVER['SCRIPT_FILENAME'] ?? null;
    if (is_string($scriptFilename) && realpath($scriptFilename) === realpath(__FILE__)) {
        http_response_code(404);
        exit;
    }
}

use DateTimeImmutable;
use TrackingPlatform\Auth\AccessPolicy;
use TrackingPlatform\Shared\Security\TokenService;
use TrackingPlatform\Shared\Time\Clock;

final class SharingService
{
    public function __construct(
        private readonly PdoSharingRepository $repository,
        private readonly AccessPolicy $access,
        private readonly Clock $clock,
        private readonly TokenService $tokens = new TokenService(),
    ) {}

    public function grant(int $actorUserId, int $ownerUserId, int $granteeUserId, string $scopeKind, ?int $deviceId, string $permission): GrantRecord
    {
        $result = $this->repository->transaction(function () use ($actorUserId, $ownerUserId, $granteeUserId, $scopeKind, $deviceId, $permission): GrantRecord {
            $userIds = array_unique([$ownerUserId, $granteeUserId]);
            sort($userIds, SORT_NUMERIC);
            $locked = [];
            foreach ($userIds as $userId) {
                $locked[$userId] = $this->repository->lockUserForUpdate($userId);
            }
            if (!$locked[$ownerUserId] || !$this->access->canManageGrants($actorUserId, $ownerUserId)) {
                throw new SharingException('forbidden');
            }
            if (!$locked[$granteeUserId] || !$this->repository->activeUser($granteeUserId)) {
                throw new SharingException('grantee_inactive');
            }
            if ($granteeUserId === $ownerUserId) {
                throw new SharingException('grant_values');
            }
            $this->assertGrantValues($ownerUserId, $scopeKind, $deviceId, $permission);
            if ($this->repository->findActiveGrant($ownerUserId, $granteeUserId, $scopeKind, $deviceId) !== null) {
                // Revoked grants do not block re-creation; only one active grant per combination.
                throw new SharingException('grant_exists');
            }

            return $this->repository->insertGrant($ownerUserId, $granteeUserId, $scopeKind, $deviceId, $permission, $this->now());
        });
        if (!$result instanceof GrantRecord) {
            throw new SharingException('grant_create');
        }
        return $result;
    }

    public function revokeGrant(int $actorUserId, int $grantId): void
    {
        $existing = $this->repository->findGrant($grantId);
        if ($existing === null) {
            throw new SharingException('forbidden');
        }
        $this->repository->transaction(function () use ($grantId, $actorUserId, $existing): void {
            if (!$this->repository->lockUserForUpdate($existing->ownerUserId)) {
                throw new SharingException('forbidden');
            }
            $grant = $this->repository->lockGrant($grantId);
            if ($grant === null || $grant->ownerUserId !== $existing->ownerUserId || !$this->access->canManageGrants($actorUserId, $grant->ownerUserId)) {
                throw new SharingException('forbidden');
            }
            if ($grant->revokedAt !== null) {
                throw new SharingException('grant_not_active');
            }
            $this->repository->revokeGrant($grantId, $actorUserId, $this->now());
        });
    }

    public function updateGrant(int $actorUserId, int $grantId, string $permission): void
    {
        $existing = $this->repository->findGrant($grantId);
        if ($existing === null) {
            throw new SharingException('forbidden');
        }
        $this->repository->transaction(function () use ($actorUserId, $grantId, $permission, $existing): void {
            if (!$this->repository->lockUserForUpdate($existing->ownerUserId)) {
                throw new SharingException('forbidden');
            }
            $grant = $this->repository->lockGrant($grantId);
            if ($grant === null || $grant->ownerUserId !== $existing->ownerUserId || !$this->access->canManageGrants($actorUserId, $grant->ownerUserId)) {
                throw new SharingException('forbidden');
            }
            if ($grant->revokedAt !== null) {
                throw new SharingException('grant_not_active');
            }
            // Editing changes only the permission; scope and device stay as stored.
            if (!in_array($permission, ['read', 'manage'], true)) {
                throw new SharingException('grant_values');
            }
            $this->repository->updateGrant($grantId, $grant->scopeKind, $grant->deviceId, $permission);
        });
    }

    /** @return list<GrantRecord> */
    public function listGrantsForOwner(int $actorUserId, int $ownerUserId): array
    {
        if (!$this->access->canManageGrants($actorUserId, $ownerUserId)) {
            throw new SharingException('forbidden');
        }
        return $this->repository->grantsForOwner($ownerUserId);
    }

    /** @return list<GrantRecord> */
    public function listGrantsForDevice(int $actorUserId, int $deviceId): array
    {
        $ownerUserId = $this->repository->deviceOwner($deviceId);
        if ($ownerUserId === null || !$this->access->canManageGrants($actorUserId, $ownerUserId)) {
            throw new SharingException('forbidden');
        }
        return $this->repository->grantsForDevice($ownerUserId, $deviceId);
    }

    /** @return array{link: AnonymousLinkRecord, token: string} */
    public function createAnonymousLink(int $actorUserId, int $deviceId, string $name): array
    {
        if (!mb_check_encoding($name, 'UTF-8') || trim($name) === '' || mb_strlen($name, 'UTF-8') > 255) {
            throw new SharingException('share_name');
        }
        $token = $this->tokens->generate('shr_');
        $prefix = $this->tokens->prefix($token);
        $ownerUserId = $this->repository->deviceOwner($deviceId);
        if ($ownerUserId === null) {
            throw new SharingException('forbidden');
        }
        $result = $this->repository->transaction(function () use ($actorUserId, $deviceId, $name, $prefix, $token, $ownerUserId): AnonymousLinkRecord {
            if (!$this->repository->lockUserForUpdate($ownerUserId) || $this->repository->lockDeviceOwner($deviceId) !== $ownerUserId || !$this->access->canManageGrants($actorUserId, $ownerUserId)) {
                throw new SharingException('forbidden');
            }

            return $this->repository->insertLink($deviceId, trim($name), $prefix, $this->tokens->hash($token), $this->now());
        });
        if (!$result instanceof AnonymousLinkRecord) {
            throw new SharingException('share_create');
        }
        $link = $result;
        return ['link' => $link, 'token' => $token];
    }

    public function revokeAnonymousLink(int $actorUserId, int $linkId): void
    {
        $existing = $this->repository->findLinkById($linkId);
        if ($existing === null) {
            throw new SharingException('share_not_found');
        }
        $ownerUserId = $this->repository->deviceOwner($existing->deviceId);
        if ($ownerUserId === null) {
            throw new SharingException('forbidden');
        }
        $this->repository->transaction(function () use ($actorUserId, $linkId, $existing, $ownerUserId): void {
            if (!$this->repository->lockUserForUpdate($ownerUserId) || $this->repository->lockDeviceOwner($existing->deviceId) !== $ownerUserId || !$this->access->canManageGrants($actorUserId, $ownerUserId)) {
                throw new SharingException('forbidden');
            }
            $link = $this->repository->lockLink($linkId);
            if ($link === null || $link->deviceId !== $existing->deviceId) {
                throw new SharingException('share_not_found');
            }
            if ($link->revokedAt !== null) {
                throw new SharingException('share_not_active');
            }
            $this->repository->revokeLink($linkId, $this->now());
        });
    }

    public function revokeAnonymousLinkByPublicId(int $actorUserId, string $publicId): void
    {
        $link = $this->repository->findLinkByPublicId($publicId);
        if ($link === null) {
            throw new SharingException('share_not_found');
        }
        $ownerUserId = $this->repository->deviceOwner($link->deviceId);
        if ($ownerUserId === null) {
            throw new SharingException('forbidden');
        }
        $this->repository->transaction(function () use ($actorUserId, $link, $ownerUserId): void {
            if (!$this->repository->lockUserForUpdate($ownerUserId) || $this->repository->lockDeviceOwner($link->deviceId) !== $ownerUserId || !$this->access->canManageGrants($actorUserId, $ownerUserId)) {
                throw new SharingException('forbidden');
            }
            $locked = $this->repository->lockLink($link->id);
            if ($locked === null || $locked->deviceId !== $link->deviceId) {
                throw new SharingException('share_not_found');
            }
            if ($locked->revokedAt !== null) {
                throw new SharingException('share_not_active');
            }
            $this->repository->revokeLink($locked->id, $this->now());
        });
    }

    public function anonymousPosition(string $token): AnonymousPosition
    {
        if (!$this->tokens->valid($token, 'shr_')) {
            throw new SharingException('share_unavailable');
        }
        $position = $this->repository->findPublicPosition($this->tokens->hash($token), $this->now());
        if ($position === null) {
            throw new SharingException('share_unavailable');
        }
        return $position;
    }

    /** @return list<AnonymousLinkRecord> */
    public function listAnonymousLinks(int $actorUserId, int $deviceId): array
    {
        $ownerUserId = $this->repository->deviceOwner($deviceId);
        if ($ownerUserId === null || !$this->access->canManageGrants($actorUserId, $ownerUserId)) {
            throw new SharingException('forbidden');
        }
        return $this->repository->linksForDevice($deviceId);
    }

    private function now(): DateTimeImmutable
    {
        return $this->clock->now();
    }

    private function assertGrantValues(int $ownerUserId, string $scopeKind, ?int $deviceId, string $permission): void
    {
        if (!in_array($scopeKind, ['account', 'device'], true) || !in_array($permission, ['read', 'manage'], true)) {
            throw new SharingException('grant_values');
        }
        if ($scopeKind === 'account' && $deviceId !== null) {
            throw new SharingException('grant_scope');
        }
        if ($scopeKind === 'device' && ($deviceId === null || $this->repository->deviceOwner($deviceId) !== $ownerUserId)) {
            throw new SharingException('grant_scope');
        }
    }
}
