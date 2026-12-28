<?php

declare(strict_types=1);

namespace TrackingPlatform\Firmware;

if (PHP_SAPI !== 'cli') {
    $scriptFilename = $_SERVER['SCRIPT_FILENAME'] ?? null;
    if (is_string($scriptFilename) && realpath($scriptFilename) === realpath(__FILE__)) {
        http_response_code(404);
        exit;
    }
}

use DateTimeImmutable;

final readonly class FirmwareAssignmentRecord
{
    public function __construct(
        public int $id,
        public string $publicId,
        public int $deviceId,
        public int $firmwareReleaseId,
        public int $commandId,
        public string $status,
        public ?DateTimeImmutable $downloadStartedAt,
    ) {}
}
