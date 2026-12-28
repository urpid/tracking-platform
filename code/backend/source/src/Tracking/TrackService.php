<?php

declare(strict_types=1);

namespace TrackingPlatform\Tracking;

if (PHP_SAPI !== 'cli') {
    $scriptFilename = $_SERVER['SCRIPT_FILENAME'] ?? null;
    if (is_string($scriptFilename) && realpath($scriptFilename) === realpath(__FILE__)) {
        http_response_code(404);
        exit;
    }
}

use DateTimeImmutable;
use TrackingPlatform\Auth\AccessPolicy;
use TrackingPlatform\Devices\DeviceService;
use TrackingPlatform\Positions\PositionValidationResult;

final class TrackService
{
    public function __construct(
        private readonly DeviceService $devices,
        private readonly AccessPolicy $access,
        private readonly PdoTrackRepository $tracks,
        private readonly ?TrackRecomputeConfiguration $recomputeConfiguration = null,
    ) {}

    /** @return list<TrackRecord> */
    public function listForUser(int $userId, int $deviceId, int $limit = 100, int $offset = 0): array
    {
        return $this->listPageForUser($userId, $deviceId, $limit, $offset)->tracks;
    }

    public function listPageForUser(int $userId, int $deviceId, int $limit = 100, int $offset = 0): TrackListPage
    {
        $this->devices->find($userId, $deviceId);
        return $this->tracks->listPage($deviceId, $limit, $offset);
    }

    public function adjacentForUser(int $userId, int $deviceId, string $publicId, string $direction): ?TrackRecord
    {
        $this->devices->find($userId, $deviceId);
        return $this->tracks->adjacent($deviceId, $publicId, $direction);
    }

    /** @return array{track:TrackRecord,positions:list<\TrackingPlatform\Positions\PositionPoint>} */
    public function detailForUser(int $userId, int $deviceId, string $publicId): array
    {
        $this->devices->find($userId, $deviceId);
        return $this->tracks->readSnapshot(function () use ($deviceId, $publicId): array {
            $track = $this->tracks->find($deviceId, $publicId);
            if ($track === null) {
                throw new TrackException('track_not_found');
            }
            return ['track' => $track, 'positions' => $this->tracks->positions($track->id)];
        });
    }

    /** @return array{track:TrackRecord,positions:list<\TrackingPlatform\Positions\PositionPoint>,hasMore:bool} */
    public function detailPageForUser(int $userId, int $deviceId, string $publicId, int $limit = 500, int $offset = 0): array
    {
        $this->devices->find($userId, $deviceId);
        return $this->tracks->readSnapshot(function () use ($deviceId, $publicId, $limit, $offset): array {
            $track = $this->tracks->find($deviceId, $publicId);
            if ($track === null) {
                throw new TrackException('track_not_found');
            }
            $page = $this->tracks->positionsPage($track->id, $limit, $offset);
            return ['track' => $track, 'positions' => $page->positions, 'hasMore' => $page->hasMore];
        });
    }

    /** @return array{track:TrackRecord,positions:list<\TrackingPlatform\Positions\PositionPoint>,hasMore:bool,otherTracks:list<TrackRecord>,isLatest:bool} */
    public function adjustmentDetailPageForUser(int $userId, int $deviceId, string $publicId, int $limit = 500, int $offset = 0): array
    {
        $this->devices->find($userId, $deviceId);
        return $this->tracks->readSnapshot(function () use ($deviceId, $publicId, $limit, $offset): array {
            $track = $this->tracks->find($deviceId, $publicId);
            if ($track === null) {
                throw new TrackException('track_not_found');
            }
            $positions = $this->tracks->positionsPage($track->id, $limit, $offset);
            $otherTracks = [];
            $trackOffset = 0;
            do {
                $page = $this->tracks->listPage($deviceId, 100, $trackOffset);
                foreach ($page->tracks as $candidate) {
                    if ($candidate->id !== $track->id) {
                        $otherTracks[] = $candidate;
                    }
                }
                $trackOffset += count($page->tracks);
            } while ($page->hasMore);
            return ['track' => $track, 'positions' => $positions->positions, 'hasMore' => $positions->hasMore, 'otherTracks' => $otherTracks, 'isLatest' => $this->tracks->isLatestVisibleTrack($deviceId, $track->id)];
        });
    }

    /** @return array{date:?string,previous_day:?string,next_day:?string,tracks:list<TrackRecord>,has_more:bool,offset:int,total:int,invalid_tracks:int} */
    public function dayPageForUser(int $userId, int $deviceId, ?string $day, string $timezone, int $offset = 0): array
    {
        $this->devices->find($userId, $deviceId);
        return $this->tracks->readSnapshot(fn(): array => $this->tracks->dayPage($deviceId, $day, $timezone, $offset));
    }

    /** @return array{month:?string,days:list<string>,previous_month:?string,next_month:?string} */
    public function calendarForUser(int $userId, int $deviceId, ?string $month, string $timezone): array
    {
        $this->devices->find($userId, $deviceId);
        return $this->tracks->readSnapshot(fn(): array => $this->tracks->calendarDays($deviceId, $month, $timezone));
    }

    /** @param array{south:float,west:float,north:float,east:float}|null $bounds
     *  @param list<int> $knownIds
     *  @return array{track:TrackRecord,revision:int,bounds:array{south:float,west:float,north:float,east:float}|null,order:list<int>,segments:list<list<int>>,points:list<array{id:int,latitude:float,longitude:float,measured_at:string}>,source_count:int,delete_protected:bool,previous:?TrackRecord}
     */
    public function mapForUser(int $userId, int $deviceId, string $publicId, int $revision, int $target, ?array $bounds, array $knownIds, ?int $selectedId): array
    {
        $this->devices->find($userId, $deviceId);
        return $this->tracks->mapForTrack($deviceId, $publicId, $revision, $target, $bounds, $knownIds, $selectedId);
    }

    public function canManageForUser(int $userId, int $deviceId): bool
    {
        $device = $this->devices->find($userId, $deviceId);
        return $this->access->canManageDevice($userId, $device->ownerUserId, $deviceId);
    }

    /** @param array<string,mixed> $details */
    public function applyAdjustment(int $userId, int $deviceId, string $publicId, string $action, array $details, DateTimeImmutable $now, int $expectedRevision): TrackAdjustmentResult
    {
        $device = $this->devices->find($userId, $deviceId);
        if (!$this->access->canManageDevice($userId, $device->ownerUserId, $deviceId)) {
            throw new TrackException('forbidden');
        }
        return $this->tracks->applyAdjustment($publicId, $deviceId, $userId, $action, $details, $now, $expectedRevision);
    }

    public function adjustmentForUser(int $userId, int $deviceId, string $publicId): TrackAdjustmentJob
    {
        $this->devices->find($userId, $deviceId);
        return $this->tracks->findAdjustment($deviceId, $publicId) ?? throw new TrackException('track_not_found');
    }

    public function enqueueRecompute(int $userId, int $deviceId, DateTimeImmutable $from, DateTimeImmutable $to, TrackRecomputeConfiguration $configuration, DateTimeImmutable $now): void
    {
        $device = $this->devices->find($userId, $deviceId);
        if (!$this->access->canManageDevice($userId, $device->ownerUserId, $deviceId)) {
            throw new TrackException('forbidden');
        }
        if ($to < $from) {
            throw new TrackException('recompute_range');
        }
        $this->tracks->enqueueRange($deviceId, $from, $to, $configuration, $now);
    }

    /** @param list<PositionValidationResult> $items */
    public function enqueueForIngest(int $deviceId, array $items, DateTimeImmutable $now): void
    {
        $this->tracks->enqueueForIngest($deviceId, $items, $now, $this->recomputeConfiguration);
    }

    public function pendingForUser(int $userId, int $deviceId, ?DateTimeImmutable $now = null): ?TrackRecomputePending
    {
        $this->devices->find($userId, $deviceId);
        return $this->tracks->pendingForDevice($deviceId, $now);
    }
}
