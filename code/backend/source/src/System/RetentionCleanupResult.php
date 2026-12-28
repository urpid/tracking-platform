<?php

declare(strict_types=1);

namespace TrackingPlatform\System;

if (PHP_SAPI !== 'cli') {
    $scriptFilename = $_SERVER['SCRIPT_FILENAME'] ?? null;
    if (is_string($scriptFilename) && realpath($scriptFilename) === realpath(__FILE__)) {
        http_response_code(404);
        exit;
    }
}

final readonly class RetentionCleanupResult
{
    public function __construct(
        public int $deletedTracks = 0,
        public int $deletedTrackPositions = 0,
        public int $deletedPositions = 0,
        public int $deletedTrackAdjustments = 0,
        public int $deletedPositionConflicts = 0,
        public int $deletedDeviceCommands = 0,
        public int $deletedRecomputeJobs = 0,
        public int $deletedSessions = 0,
        public int $deletedAuthTokens = 0,
        public int $deletedRateLimits = 0,
        public int $skippedLockedDevices = 0,
        public bool $globalLockSkipped = false,
    ) {}

    public function totalDeleted(): int
    {
        return $this->deletedTracks
            + $this->deletedTrackPositions
            + $this->deletedPositions
            + $this->deletedTrackAdjustments
            + $this->deletedPositionConflicts
            + $this->deletedDeviceCommands
            + $this->deletedRecomputeJobs
            + $this->deletedSessions
            + $this->deletedAuthTokens
            + $this->deletedRateLimits;
    }
}
