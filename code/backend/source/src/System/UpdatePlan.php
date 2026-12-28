<?php

declare(strict_types=1);

namespace TrackingPlatform\System;

if (PHP_SAPI !== 'cli') {
    $scriptFilename = $_SERVER['SCRIPT_FILENAME'] ?? null;
    if (is_string($scriptFilename) && realpath($scriptFilename) === realpath(__FILE__)) {
        http_response_code(404);
        exit;
    }
}

final readonly class UpdatePlan
{
    /**
     * @param list<array{version: string, filename: string, checksum: string, applied_at: string, execution_time_ms: int}> $applied
     * @param list<array{version: string, filename: string, checksum: string}> $pending
     */
    public function __construct(public array $applied, public array $pending) {}
}
