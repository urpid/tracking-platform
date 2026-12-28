<?php

declare(strict_types=1);

namespace TrackingPlatform\Positions;

if (PHP_SAPI !== 'cli') {
    $scriptFilename = $_SERVER['SCRIPT_FILENAME'] ?? null;
    if (is_string($scriptFilename) && realpath($scriptFilename) === realpath(__FILE__)) {
        http_response_code(404);
        exit;
    }
}

use DateTimeImmutable;
use TrackingPlatform\Devices\DeviceException;
use TrackingPlatform\Devices\DeviceService;

final class PositionReadService
{
    public function __construct(
        private readonly DeviceService $devices,
        private readonly PdoPositionReadRepository $positions,
    ) {}

    public function latest(int $actorUserId, int $deviceId): PositionPoint|CurrentPosition|null
    {
        $this->devices->find($actorUserId, $deviceId);
        return $this->positions->latestValid($deviceId);
    }

    /** @return list<PositionPoint> */
    public function history(int $actorUserId, int $deviceId, DateTimeImmutable $from, DateTimeImmutable $to, int $limit = 1000, int $offset = 0): array
    {
        return $this->historyPage($actorUserId, $deviceId, $from, $to, $limit, $offset)->points;
    }

    public function historyPage(int $actorUserId, int $deviceId, DateTimeImmutable $from, DateTimeImmutable $to, int $limit = 1000, int $offset = 0): PositionHistoryPage
    {
        if ($to < $from) {
            throw new PositionReadException('time_range');
        }
        $this->devices->find($actorUserId, $deviceId);
        return $this->positions->historyPage($deviceId, $from, $to, $limit, $offset);
    }

    /** @param list<int> $mandatoryPositionIds */
    public function historyForMap(int $actorUserId, int $deviceId, DateTimeImmutable $from, DateTimeImmutable $to, int $target = 1000, array $mandatoryPositionIds = []): PositionHistoryPage
    {
        if ($to < $from) {
            throw new PositionReadException('time_range');
        }
        $this->devices->find($actorUserId, $deviceId);
        return $this->positions->historyForMap($deviceId, $from, $to, $target, $mandatoryPositionIds);
    }
}
