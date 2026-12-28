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

final readonly class TrackRecomputeProcessResult
{
    public function __construct(
        public ?int $jobId,
        public string $state,
        public int $processedPoints,
        public ?string $error = null,
        public ?int $deviceId = null,
        public bool $blocksDevice = true,
    ) {}

    public function hasPendingWork(): bool
    {
        return $this->state === 'pending' || $this->state === 'running' || $this->state === 'failed';
    }
}
