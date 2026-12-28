<?php

declare(strict_types=1);

namespace TrackingPlatform\Telemetry;

if (PHP_SAPI !== 'cli') {
    $scriptFilename = $_SERVER['SCRIPT_FILENAME'] ?? null;
    if (is_string($scriptFilename) && realpath($scriptFilename) === realpath(__FILE__)) {
        http_response_code(404);
        exit;
    }
}

use TrackingPlatform\Devices\DeviceService;

final class HardwareReadService
{
    public function __construct(
        private readonly DeviceService $devices,
        private readonly PdoHardwareReadRepository $repository,
    ) {}

    /** @return array{hardware:HardwareState|null,firmware:array<string,mixed>|null} */
    public function latestForUser(int $actorUserId, int $deviceId): array
    {
        $this->devices->find($actorUserId, $deviceId);
        return ['hardware' => $this->repository->latest($deviceId), 'firmware' => $this->repository->firmware($deviceId)];
    }
}
