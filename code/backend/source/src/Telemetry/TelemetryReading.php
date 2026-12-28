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

final readonly class TelemetryReading
{
    /** @param array{label:string,description:string,unit:?string,decimals:?int,group:string,priority:int,icon:string} $metadata */
    public function __construct(
        public string $key,
        public TelemetryParseResult $parsed,
        public array $metadata,
        public ?TelemetryWarning $warning,
        public DateTimeImmutable $receivedAt,
        public ?DateTimeImmutable $measuredAt = null,
    ) {}
}
