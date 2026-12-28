<?php

declare(strict_types=1);

namespace TrackingPlatform\Shared\Config;

if (PHP_SAPI !== 'cli') {
    $scriptFilename = $_SERVER['SCRIPT_FILENAME'] ?? null;
    if (is_string($scriptFilename) && realpath($scriptFilename) === realpath(__FILE__)) {
        http_response_code(404);
        exit;
    }
}

use RuntimeException;

final class ConfigurationException extends RuntimeException
{
    public readonly string $reason;

    public function __construct(string $reason)
    {
        $this->reason = $reason;
        parent::__construct('Invalid runtime configuration (' . $reason . ').');
    }
}
