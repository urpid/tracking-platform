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

/** Result of a synchronously committed manual track change. */
final readonly class TrackAdjustmentResult
{
    /** @param list<string> $createdTrackIds */
    public function __construct(public array $createdTrackIds) {}
}
