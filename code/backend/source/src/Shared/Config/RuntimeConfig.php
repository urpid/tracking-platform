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

final readonly class RuntimeConfig
{
    public function __construct(
        public ApplicationConfig $app,
        public DatabaseConfig $database,
        public SessionConfig $session,
        public SecurityConfig $security,
        public MailConfig $mail,
        public LegalConfig $legal,
        public PathsConfig $paths,
        public LoggingConfig $logging,
        public LimitsConfig $limits,
    ) {}
}
