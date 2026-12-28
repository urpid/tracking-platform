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

final readonly class TrackRecord
{
    public function __construct(
        public int $id,
        public string $publicId,
        public int $deviceId,
        public ?int $startPositionId,
        public ?int $endPositionId,
        public ?DateTimeImmutable $startAt,
        public ?DateTimeImmutable $endAt,
        public string $status,
        public string $detectionMethod,
        public string $algorithmVersion,
        public int $revision,
        public bool $manuallyEdited,
    ) {}
}
