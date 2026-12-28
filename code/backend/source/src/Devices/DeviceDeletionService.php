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

use Closure;

final class DeviceDeletionService
{
    public function __construct(private readonly PdoDeviceRepository $repository) {}

    public function delete(int $deviceId, ?Closure $authorize = null): void
    {
        $this->repository->transaction(function () use ($deviceId, $authorize): void {
            $locked = $this->repository->lockById($deviceId);
            if ($locked === null) {
                throw new DeviceException('device_not_found');
            }
            if ($authorize !== null) {
                $authorize($locked);
            }
            if (!$this->repository->deleteAggregate($deviceId)) {
                throw new DeviceException('device_not_found');
            }
        });
    }
}
