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

use DateTimeImmutable;

final readonly class DeviceRecord
{
    public function __construct(
        public int $id,
        public string $publicId,
        public int $ownerUserId,
        public ?int $deviceTypeId,
        public string $name,
        public ?string $description,
        public ?DateTimeImmutable $lastContactAt,
        public ?int $lastValidPositionId,
        public ?int $openCommandId,
        public DateTimeImmutable $createdAt,
        public DateTimeImmutable $updatedAt,
        public ?string $ownerEmail = null,
        public ?string $deviceTypeName = null,
        public ?string $lastBootReport = null,
        public ?DateTimeImmutable $lastBootReportAt = null,
    ) {}
}
