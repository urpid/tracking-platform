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

final readonly class SecurityConfig
{
    /**
     * The lower-case hexadecimal representation of 32 random pepper bytes.
     */
    public function __construct(public string $bcryptPepper) {}
}
