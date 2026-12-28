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

final readonly class PositionHistoryPage
{
    /**
     * @param list<PositionPoint> $points
     * @param list<array{position_id:int,track_id:int,role:'track_start'|'track_end'}> $boundaries
     */
    public function __construct(
        public array $points,
        public bool $hasMore,
        public bool $reduced = false,
        public ?int $sourceCount = null,
        public array $boundaries = [],
    ) {}
}
