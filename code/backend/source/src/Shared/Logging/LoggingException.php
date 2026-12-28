<?php

declare(strict_types=1);

namespace TrackingPlatform\Shared\Logging;

if (PHP_SAPI !== 'cli') {
    $scriptFilename = $_SERVER['SCRIPT_FILENAME'] ?? null;
    if (is_string($scriptFilename) && realpath($scriptFilename) === realpath(__FILE__)) {
        http_response_code(404);
        exit;
    }
}

use RuntimeException;

final class LoggingException extends RuntimeException
{
    public function __construct(string $reason, ?\Throwable $previous = null)
    {
        parent::__construct('Logging operation failed (' . $reason . ').', 0, $previous);
    }
}
