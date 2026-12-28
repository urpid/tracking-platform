<?php

declare(strict_types=1);

namespace TrackingPlatform\Activities;

if (PHP_SAPI !== 'cli') {
    $scriptFilename = $_SERVER['SCRIPT_FILENAME'] ?? null;
    if (is_string($scriptFilename) && realpath($scriptFilename) === realpath(__FILE__)) {
        http_response_code(404);
        exit;
    }
}

use TrackingPlatform\Devices\DeviceService;

final class ActivityService
{
    public function __construct(
        private readonly DeviceService $devices,
        private readonly PdoActivityRepository $repository,
    ) {}

    public function listPageForUser(int $userId, int $deviceId, int $limit = 100, int $offset = 0): ActivityListPage
    {
        $this->devices->find($userId, $deviceId);

        return $this->repository->listPage($deviceId, $limit, $offset);
    }

    /** @return array{activity: ActivityRecord, positions: ActivityPositionPage} */
    public function detailPageForUser(int $userId, int $deviceId, string $publicId, int $limit = 500, int $offset = 0): array
    {
        $this->devices->find($userId, $deviceId);
        $activity = $this->repository->find($deviceId, $publicId);
        if ($activity === null) {
            throw new ActivityException('activity_not_found');
        }

        return ['activity' => $activity, 'positions' => $this->repository->positionsPage($deviceId, $activity->id, $limit, $offset)];
    }
}
