<?php

declare(strict_types=1);

namespace TrackingPlatform\Shared\Database;

if (PHP_SAPI !== 'cli') {
    $scriptFilename = $_SERVER['SCRIPT_FILENAME'] ?? null;
    if (is_string($scriptFilename) && realpath($scriptFilename) === realpath(__FILE__)) {
        http_response_code(404);
        exit;
    }
}

final readonly class MigrationRunResult
{
    /**
     * @param list<array{version: string, filename: string, execution_time_ms: int}> $executed
     */
    public function __construct(public array $executed, public int $totalExecutionTimeMilliseconds) {}
}
