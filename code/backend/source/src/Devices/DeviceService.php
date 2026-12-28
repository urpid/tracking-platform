<?php

declare(strict_types=1);

namespace TrackingPlatform\Devices;

if (PHP_SAPI !== 'cli') {
    $scriptFilename = $_SERVER['SCRIPT_FILENAME'] ?? null;
    if (is_string($scriptFilename) && realpath($scriptFilename) === realpath(__FILE__)) {
        http_response_code(404);
        exit;
    }
}

use DateTimeImmutable;
use TrackingPlatform\Auth\AccessPolicy;
use TrackingPlatform\Auth\AccountStore;
use TrackingPlatform\Shared\Config\LimitsConfig;
use TrackingPlatform\Shared\Security\TokenService;
use TrackingPlatform\Shared\Time\Clock;

final class DeviceService
{
    public function __construct(
        private readonly PdoDeviceRepository $repository,
        private readonly AccessPolicy $access,
        private readonly AccountStore $accounts,
        private readonly DeviceDeletionService $deletion,
        private readonly LimitsConfig $limits,
        private readonly Clock $clock,
        private readonly TokenService $tokens = new TokenService(),
    ) {}

    public function create(int $actorUserId, int $ownerUserId, string $name, ?string $description = null, ?int $deviceTypeId = null, ?string $deviceToken = null): DeviceRecord
    {
        $this->assertName($name);
        $this->assertDescription($description);
        $tokenHash = null;
        if ($deviceToken !== null) {
            if (!$this->tokens->valid($deviceToken, 'dvt_')) {
                throw new DeviceException('invalid_token');
            }
            $tokenHash = $this->tokens->hash($deviceToken);
            if ($this->repository->tokenByHash($tokenHash) !== null) {
                throw new DeviceException('token_already_registered');
            }
        }
        if (!$this->access->canManageAccount($actorUserId, $ownerUserId)) {
            throw new DeviceException('forbidden');
        }

        try {
            $result = $this->repository->transaction(function () use ($actorUserId, $ownerUserId, $name, $description, $deviceTypeId, $deviceToken, $tokenHash): DeviceRecord {
                if ($this->repository->countOwnedDevicesForUpdate($ownerUserId) >= $this->limits->devicesPerPrivateAccount) {
                    throw new DeviceException('device_limit');
                }
                if (!$this->access->canManageAccount($actorUserId, $ownerUserId)) {
                    throw new DeviceException('forbidden');
                }
                if ($deviceTypeId !== null && !$this->repository->deviceTypeBelongsToOwner($deviceTypeId, $ownerUserId)) {
                    throw new DeviceException('device_type_not_owned');
                }
                if ($deviceToken !== null && $tokenHash !== null && $this->repository->tokenByHash($tokenHash) !== null) {
                    throw new DeviceException('token_already_registered');
                }

                $now = $this->now();
                $device = $this->repository->insert($ownerUserId, $deviceTypeId, trim($name), $description, $now);
                if ($deviceToken !== null && $tokenHash !== null) {
                    $this->repository->insertToken($device->id, 1, $this->tokens->prefix($deviceToken), $tokenHash, $now);
                }

                return $device;
            });
        } catch (\PDOException $exception) {
            if ((string) $exception->getCode() === '23000') {
                throw new DeviceException('token_already_registered');
            }
            throw $exception;
        }
        if (!$result instanceof DeviceRecord) {
            throw new DeviceException('device_create');
        }
        return $result;
    }

    public function find(int $actorUserId, int $deviceId): DeviceRecord
    {
        $device = $this->repository->findById($deviceId);
        if ($device === null) {
            throw new DeviceException('device_not_found');
        }
        if (!$this->access->canReadDevice($actorUserId, $device->ownerUserId, $device->id)) {
            throw new DeviceException('forbidden');
        }

        return $device;
    }

    public function findByPublicId(string $publicId): ?DeviceRecord
    {
        return $this->repository->findByPublicId($publicId);
    }

    /** @return list<DeviceRecord> */
    public function list(int $actorUserId): array
    {
        if ($actorUserId < 1 || !$this->accounts->isSessionUserUsable($actorUserId)) {
            throw new DeviceException('forbidden');
        }
        return $this->repository->listAccessible($actorUserId);
    }

    public function update(int $actorUserId, int $deviceId, string $name, ?string $description = null, ?int $deviceTypeId = null): DeviceRecord
    {
        $this->assertName($name);
        $this->assertDescription($description);
        $device = $this->find($actorUserId, $deviceId);
        if (!$this->access->canManageDevice($actorUserId, $device->ownerUserId, $device->id)) {
            throw new DeviceException('forbidden');
        }

        $result = $this->repository->transaction(function () use ($actorUserId, $device, $name, $description, $deviceTypeId): DeviceRecord {
            $locked = $this->repository->lockById($device->id);
            if ($locked === null || !$this->access->canManageDevice($actorUserId, $locked->ownerUserId, $locked->id)) {
                throw new DeviceException('forbidden');
            }
            if ($deviceTypeId !== null && !$this->repository->deviceTypeBelongsToOwner($deviceTypeId, $locked->ownerUserId)) {
                throw new DeviceException('device_type_not_owned');
            }

            return $this->repository->update($locked->id, $deviceTypeId, trim($name), $description, $this->now());
        });
        if (!$result instanceof DeviceRecord) {
            throw new DeviceException('device_update');
        }
        return $result;
    }

    public function delete(int $actorUserId, int $deviceId): void
    {
        $device = $this->find($actorUserId, $deviceId);
        if (!$this->access->canManageDevice($actorUserId, $device->ownerUserId, $device->id)) {
            throw new DeviceException('forbidden');
        }
        $this->repository->transaction(function () use ($device, $actorUserId): void {
            $actor = $this->accounts->lockUserForUpdate($actorUserId);
            if ($actor === null || !$actor->isActive()) {
                throw new DeviceException('forbidden');
            }
            $this->deletion->delete($device->id, function (DeviceRecord $locked) use ($actorUserId): void {
                if (!$this->access->canManageDevice($actorUserId, $locked->ownerUserId, $locked->id)) {
                    throw new DeviceException('forbidden');
                }
            });
        });
    }

    public function hasActiveToken(int $actorUserId, int $deviceId): bool
    {
        $device = $this->find($actorUserId, $deviceId);
        if (!$this->access->canManageDevice($actorUserId, $device->ownerUserId, $device->id)) {
            throw new DeviceException('forbidden');
        }

        return $this->repository->activeToken($device->id) !== null;
    }

    public function importToken(int $actorUserId, int $deviceId, string $token): TokenImportResult
    {
        if (!$this->tokens->valid($token, 'dvt_')) {
            throw new DeviceException('invalid_token');
        }
        $device = $this->find($actorUserId, $deviceId);
        if (!$this->access->canManageDevice($actorUserId, $device->ownerUserId, $device->id)) {
            throw new DeviceException('forbidden');
        }
        $hash = $this->tokens->hash($token);
        $existing = $this->repository->tokenByHash($hash);
        if ($existing !== null) {
            throw new DeviceException('token_already_registered');
        }

        try {
            $result = $this->repository->transaction(function () use ($actorUserId, $device, $token, $hash): TokenImportResult {
                $actor = $this->accounts->lockUserForUpdate($actorUserId);
                if ($actor === null || !$actor->isActive()) {
                    throw new DeviceException('forbidden');
                }
                $locked = $this->repository->lockById($device->id);
                if ($locked === null) {
                    throw new DeviceException('device_not_found');
                }
                if (!$this->access->canManageDevice($actorUserId, $locked->ownerUserId, $locked->id)) {
                    throw new DeviceException('forbidden');
                }
                if ($this->repository->tokenByHash($hash) !== null) {
                    throw new DeviceException('token_already_registered');
                }
                $active = $this->repository->activeToken($locked->id);
                $generation = $this->repository->nextTokenGenerationForUpdate($locked->id);
                $prefix = $this->tokens->prefix($token);
                $newTokenId = $this->repository->insertToken($locked->id, $generation, $prefix, $hash, $this->now());
                if ($active !== null) {
                    $this->repository->revokeToken($this->numericId($active['id']), $newTokenId, 'replaced', $this->now());
                }

                return new TokenImportResult($locked, $prefix, $generation);
            });
        } catch (\PDOException $exception) {
            if ((string) $exception->getCode() === '23000') {
                throw new DeviceException('token_already_registered');
            }
            throw $exception;
        }
        if (!$result instanceof TokenImportResult) {
            throw new DeviceException('token_import');
        }
        return $result;
    }

    public function revokeToken(int $actorUserId, int $deviceId): void
    {
        $device = $this->find($actorUserId, $deviceId);
        if (!$this->access->canManageDevice($actorUserId, $device->ownerUserId, $device->id)) {
            throw new DeviceException('forbidden');
        }
        $this->repository->transaction(function () use ($actorUserId, $device): void {
            $actor = $this->accounts->lockUserForUpdate($actorUserId);
            if ($actor === null || !$actor->isActive()) {
                throw new DeviceException('forbidden');
            }
            $locked = $this->repository->lockById($device->id);
            if ($locked === null) {
                throw new DeviceException('device_not_found');
            }
            if (!$this->access->canManageDevice($actorUserId, $locked->ownerUserId, $locked->id)) {
                throw new DeviceException('forbidden');
            }
            $active = $this->repository->activeToken($locked->id);
            if ($active === null) {
                return;
            }
            $this->repository->revokeToken($this->numericId($active['id']), null, 'revoked', $this->now());
        });
    }

    private function numericId(mixed $value): int
    {
        if (is_int($value)) {
            return $value;
        }
        if (is_string($value) && preg_match('/\A[0-9]+\z/D', $value) === 1) {
            return (int) $value;
        }
        throw new DeviceException('device_field');
    }

    private function assertName(string $name): void
    {
        if (!mb_check_encoding($name, 'UTF-8') || trim($name) === '' || mb_strlen($name, 'UTF-8') > 255) {
            throw new DeviceException('device_name');
        }
    }

    private function assertDescription(?string $description): void
    {
        if ($description !== null && (!mb_check_encoding($description, 'UTF-8') || mb_strlen($description, 'UTF-8') > 65535)) {
            throw new DeviceException('device_description');
        }
    }

    private function now(): DateTimeImmutable
    {
        return $this->clock->now();
    }
}
