<?php

declare(strict_types=1);

namespace TrackingPlatform\Activities;

if (PHP_SAPI !== 'cli') {
    $scriptFilename = $_SERVER['SCRIPT_FILENAME'] ?? null;
    if (is_string($scriptFilename) && realpath($scriptFilename) === realpath(__FILE__)) {
        http_response_code(404);
        exit;
    }
}

final class ActivityException extends \RuntimeException
{
    public function __construct(public readonly string $reason)
    {
        parent::__construct('Activity operation failed (' . $reason . ').');
    }
}
