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

use DateTimeImmutable;

final readonly class ActivityRecord
{
    public function __construct(
        public int $id,
        public string $publicId,
        public int $deviceId,
        public ?int $createdByUserId,
        public ?string $clientActivityId,
        public string $activityType,
        public string $status,
        public ?DateTimeImmutable $startedAt,
        public ?DateTimeImmutable $endedAt,
        public DateTimeImmutable $createdAt,
        public DateTimeImmutable $updatedAt,
    ) {}
}
