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

final readonly class ActivityPosition
{
    public function __construct(
        public int $id,
        public DateTimeImmutable $measuredAt,
        public float $latitude,
        public float $longitude,
        public DateTimeImmutable $linkedAt,
        public ?int $satellites = null,
        public ?float $hdop = null,
    ) {}
}
