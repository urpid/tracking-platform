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

use stdClass;

final readonly class PositionValidationResult
{
    /** @param list<string> $validationCodes */
    public function __construct(
        public string $canonicalPayload,
        public string $payloadHash,
        public string $identityKind,
        public string $identityHash,
        public ?string $recordingId,
        public ?string $recordingIdBytes,
        public ?int $sequence,
        public ?string $captureUptimeMs,
        public ?string $measuredAt,
        public ?float $latitude,
        public ?float $longitude,
        public ?stdClass $telemetry,
        public string $validationStatus,
        public array $validationCodes,
        public bool $usablePosition,
        public int $batchIndex,
        public ?int $satellites = null,
        public ?float $hdop = null,
    ) {}
}
