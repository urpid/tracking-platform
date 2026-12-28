<?php

declare(strict_types=1);

namespace TrackingPlatform\ApnData;

if (PHP_SAPI !== 'cli') {
    $scriptFilename = $_SERVER['SCRIPT_FILENAME'] ?? null;
    if (is_string($scriptFilename) && realpath($scriptFilename) === realpath(__FILE__)) {
        http_response_code(404);
        exit;
    }
}

final readonly class ApnDataAssignment
{
    public function __construct(
        public int $id,
        public string $publicId,
        public int $deviceId,
        public int $releaseId,
        public int $commandId,
        public string $status,
        public string $policy,
        public ?string $failureCode,
        public string $createdAt,
        public ?string $downloadStartedAt,
        public ?string $completedAt,
    ) {}
}
