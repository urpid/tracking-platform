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

use TrackingPlatform\Shared\Storage\ProtectedFileStore;

final class ProtectedMigrationSourceReader implements MigrationSourceReader
{
    public function __construct(private readonly ProtectedFileStore $store) {}

    public function read(string $physicalPath): string
    {
        return $this->store->readAbsolute($physicalPath);
    }
}
