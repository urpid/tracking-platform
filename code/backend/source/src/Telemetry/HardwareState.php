<?php

declare(strict_types=1);

namespace TrackingPlatform\Telemetry;

if (PHP_SAPI !== 'cli') {
    $scriptFilename = $_SERVER['SCRIPT_FILENAME'] ?? null;
    if (is_string($scriptFilename) && realpath($scriptFilename) === realpath(__FILE__)) {
        http_response_code(404);
        exit;
    }
}

use DateTimeImmutable;

final readonly class HardwareState
{
    /** @param array<string, mixed> $values */
    public function __construct(
        public int $deviceId,
        public array $values,
        public DateTimeImmutable $reportedAt,
    ) {}
}
