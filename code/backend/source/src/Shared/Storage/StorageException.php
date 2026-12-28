<?php

declare(strict_types=1);

namespace TrackingPlatform\Shared\Storage;

if (PHP_SAPI !== 'cli') {
    $scriptFilename = $_SERVER['SCRIPT_FILENAME'] ?? null;
    if (is_string($scriptFilename) && realpath($scriptFilename) === realpath(__FILE__)) {
        http_response_code(404);
        exit;
    }
}

use RuntimeException;

final class StorageException extends RuntimeException
{
    public function __construct(string $reason, ?\Throwable $previous = null)
    {
        parent::__construct('Protected storage operation failed (' . $reason . ').', 0, $previous);
    }
}
