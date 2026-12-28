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

use TrackingPlatform\Positions\PositionPoint;

final readonly class TrackPositionPage
{
    /** @param list<PositionPoint> $positions */
    public function __construct(public array $positions, public bool $hasMore) {}
}
