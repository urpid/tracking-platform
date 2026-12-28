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

final readonly class TrackAdjustmentJob
{
    /** @param array<string, mixed>|null $result */
    public function __construct(
        public int $id,
        public string $publicId,
        public int $deviceId,
        public string $state,
        public ?array $result,
    ) {}
}
