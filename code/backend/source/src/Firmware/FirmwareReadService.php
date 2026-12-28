<?php

declare(strict_types=1);

namespace TrackingPlatform\Firmware;

if (PHP_SAPI !== 'cli') {
    $scriptFilename = $_SERVER['SCRIPT_FILENAME'] ?? null;
    if (is_string($scriptFilename) && realpath($scriptFilename) === realpath(__FILE__)) {
        http_response_code(404);
        exit;
    }
}

use TrackingPlatform\Auth\AccessPolicy;
use TrackingPlatform\Devices\DeviceRecord;

final class FirmwareReadService
{
    public function __construct(
        private readonly PdoFirmwareReadRepository $repository,
        private readonly AccessPolicy $access,
    ) {}

    /** @return list<FirmwareCatalogRecord> */
    public function catalog(int $actorUserId): array
    {
        if (!$this->access->isOperator($actorUserId)) {
            throw new FirmwareException('forbidden');
        }

        return $this->repository->listReleases();
    }

    public function isOperator(int $actorUserId): bool
    {
        return $this->access->isOperator($actorUserId);
    }

    /** @return list<FirmwareCatalogRecord> */
    public function compatibleForDevice(int $actorUserId, DeviceRecord $device): array
    {
        if (!$this->access->canManageDevice($actorUserId, $device->ownerUserId, $device->id)) {
            throw new FirmwareException('forbidden');
        }

        return $this->repository->compatiblePublishedReleases($device->id);
    }

    /** @return array{hardware: array<string, mixed>|null, firmware: array<string, mixed>|null, assignments: list<array<string, mixed>>, hardware_report_command: array{public_id: string, status: string, created_at: string, delivered_at: string|null, completed_at: string|null, result_received_at: string|null}|null} */
    public function snapshot(int $actorUserId, DeviceRecord $device): array
    {
        if (!$this->access->canReadDevice($actorUserId, $device->ownerUserId, $device->id)) {
            throw new FirmwareException('forbidden');
        }

        return $this->repository->deviceSnapshot($device->id);
    }
}
