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

final readonly class TrackRecomputeConfiguration
{
    public function __construct(
        public int $maximumGapSeconds = 3600,
        public float $minimumMovementMeters = 100.0,
        public float $stillnessRadiusMeters = 50.0,
        public int $confirmationPoints = 2,
        public int $stoppedSeconds = 600,
        public string $algorithmVersion = 'synthetic-v1',
    ) {
        if ($this->confirmationPoints < 2) {
            throw new TrackException('recompute_confirmation_points');
        }
        if ($this->maximumGapSeconds < 1 || !is_finite($this->minimumMovementMeters) || $this->minimumMovementMeters <= 0 || !is_finite($this->stillnessRadiusMeters) || $this->stillnessRadiusMeters <= 0 || $this->stoppedSeconds < 1 || $this->algorithmVersion === '' || !mb_check_encoding($this->algorithmVersion, 'UTF-8') || mb_strlen($this->algorithmVersion, 'UTF-8') > 64) {
            throw new TrackException('recompute_configuration');
        }
    }
}
