<?php

declare(strict_types=1);

namespace TrackingPlatform\ApnData;

if (PHP_SAPI !== 'cli') {
    $scriptFilename = $_SERVER['SCRIPT_FILENAME'] ?? null;
    if (is_string($scriptFilename) && realpath($scriptFilename) === realpath(__FILE__)) {
        http_response_code(404);
        exit;
    }
}

final class ApnDataException extends \RuntimeException
{
    public function __construct(public readonly string $reason)
    {
        parent::__construct('APN data operation failed (' . $reason . ').');
    }
}
