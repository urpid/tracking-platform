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

final readonly class ApplicationConfig
{
    /** @param list<string> $localesSupported */
    public function __construct(
        public string $environment,
        public bool $debug,
        public string $baseUrl,
        public string $timezone,
        public string $localeDefault,
        public array $localesSupported,
    ) {}
}
