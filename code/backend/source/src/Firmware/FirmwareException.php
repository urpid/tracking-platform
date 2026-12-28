<?php

declare(strict_types=1);

namespace TrackingPlatform\Firmware;

if (PHP_SAPI !== 'cli') {
    $scriptFilename = $_SERVER['SCRIPT_FILENAME'] ?? null;
    if (is_string($scriptFilename) && realpath($scriptFilename) === realpath(__FILE__)) {
        http_response_code(404);
        exit;
    }
}

use RuntimeException;

final class FirmwareException extends RuntimeException
{
    public function __construct(public readonly string $reason)
    {
        parent::__construct('Firmware operation failed (' . $reason . ').');
    }
}
