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

use DateTimeImmutable;

final readonly class TrackRecomputePending
{
    public function __construct(
        public int $jobId,
        public DateTimeImmutable $from,
        public DateTimeImmutable $to,
        public string $state,
        public ?string $error,
        public DateTimeImmutable $updatedAt,
    ) {}
}
