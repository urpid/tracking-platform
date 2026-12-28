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
use stdClass;

final readonly class TelemetrySnapshot
{
    public function __construct(
        public int $positionId,
        public ?DateTimeImmutable $measuredAt,
        public DateTimeImmutable $receivedAt,
        public stdClass $raw,
    ) {}
}
