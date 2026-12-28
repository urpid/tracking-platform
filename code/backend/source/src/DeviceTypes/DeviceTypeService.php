<?php

declare(strict_types=1);

namespace TrackingPlatform\DeviceTypes;

if (PHP_SAPI !== 'cli') {
    $scriptFilename = $_SERVER['SCRIPT_FILENAME'] ?? null;
    if (is_string($scriptFilename) && realpath($scriptFilename) === realpath(__FILE__)) {
        http_response_code(404);
        exit;
    }
}

use DateTimeImmutable;
use TrackingPlatform\Auth\AccessPolicy;
use TrackingPlatform\Shared\Time\Clock;

final class DeviceTypeService
{
    public function __construct(
        private readonly PdoDeviceTypeRepository $repository,
        private readonly AccessPolicy $access,
        private readonly Clock $clock,
    ) {}

    public function create(int $actorUserId, int $ownerUserId, string $name, ?string $description = null): DeviceTypeRecord
    {
        $this->assertManage($actorUserId, $ownerUserId);
        $this->assertValues($name, $description);
        $result = $this->repository->transaction(fn(): DeviceTypeRecord => $this->repository->insert($ownerUserId, trim($name), $this->nullableDescription($description), $this->now()));
        if (!$result instanceof DeviceTypeRecord) {
            throw new DeviceTypeException('device_type_create');
        }

        return $result;
    }

    /** @return list<DeviceTypeRecord> */
    public function list(int $actorUserId, int $ownerUserId): array
    {
        $this->assertManage($actorUserId, $ownerUserId);

        return $this->repository->listByOwner($ownerUserId);
    }

    public function find(int $actorUserId, string $publicId, ?int $ownerUserId = null): DeviceTypeRecord
    {
        $deviceType = $this->repository->findByPublicId($publicId);
        if ($deviceType === null) {
            throw new DeviceTypeException('forbidden');
        }
        if (($ownerUserId !== null && $deviceType->ownerUserId !== $ownerUserId) || !$this->access->canManageAccount($actorUserId, $deviceType->ownerUserId)) {
            throw new DeviceTypeException('forbidden');
        }

        return $deviceType;
    }

    public function update(int $actorUserId, string $publicId, string $name, ?string $description = null): DeviceTypeRecord
    {
        $deviceType = $this->find($actorUserId, $publicId);
        $this->assertValues($name, $description);
        $result = $this->repository->transaction(function () use ($actorUserId, $deviceType, $name, $description): DeviceTypeRecord {
            $locked = $this->repository->lockById($deviceType->id);
            if ($locked === null || !$this->access->canManageAccount($actorUserId, $locked->ownerUserId)) {
                throw new DeviceTypeException('forbidden');
            }

            return $this->repository->update($locked->id, trim($name), $this->nullableDescription($description), $this->now());
        });
        if (!$result instanceof DeviceTypeRecord) {
            throw new DeviceTypeException('device_type_update');
        }

        return $result;
    }

    public function delete(int $actorUserId, string $publicId): void
    {
        $deviceType = $this->find($actorUserId, $publicId);
        $this->repository->transaction(function () use ($actorUserId, $deviceType): void {
            $locked = $this->repository->lockById($deviceType->id);
            if ($locked === null || !$this->access->canManageAccount($actorUserId, $locked->ownerUserId)) {
                throw new DeviceTypeException('forbidden');
            }
            $this->repository->delete($locked->id);
        });
    }

    private function assertManage(int $actorUserId, int $ownerUserId): void
    {
        if (!$this->access->canManageAccount($actorUserId, $ownerUserId)) {
            throw new DeviceTypeException('forbidden');
        }
    }

    private function assertValues(string $name, ?string $description): void
    {
        if (!mb_check_encoding($name, 'UTF-8') || trim($name) === '' || mb_strlen($name, 'UTF-8') > 255) {
            throw new DeviceTypeException('device_type_name');
        }
        if ($description !== null && (!mb_check_encoding($description, 'UTF-8') || mb_strlen($description, 'UTF-8') > 65535)) {
            throw new DeviceTypeException('device_type_description');
        }
    }

    private function nullableDescription(?string $description): ?string
    {
        return $description === null || trim($description) === '' ? null : $description;
    }

    private function now(): DateTimeImmutable
    {
        return $this->clock->now();
    }
}
