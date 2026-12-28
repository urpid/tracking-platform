<?php

declare(strict_types=1);

namespace TrackingPlatform\Positions;

if (PHP_SAPI !== 'cli') {
    $scriptFilename = $_SERVER['SCRIPT_FILENAME'] ?? null;
    if (is_string($scriptFilename) && realpath($scriptFilename) === realpath(__FILE__)) {
        http_response_code(404);
        exit;
    }
}

final readonly class GnssOriginalRecord
{
    // An oversized database payload is represented by its row and byte count;
    // it is never allocated merely to report the failed export boundary.
    public function __construct(
        public int|string $rowId,
        public ?string $wire,
        public int $wireBytes,
        public ?string $measuredAt,
        public ?string $captureUptimeMs,
    ) {}
}
