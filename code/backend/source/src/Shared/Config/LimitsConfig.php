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

final readonly class LimitsConfig
{
    /** @param array<string, int> $commandTimeoutSeconds */
    public function __construct(
        public int $devicesPerPrivateAccount,
        public int $positionsBatchMaxItems,
        public int $suspendedAccountRetrySeconds = 900,
        public int $positionsRequestMaxBytes = 1000000,
        public array $commandTimeoutSeconds = ['set_time' => 300, 'report_hardware' => 900, 'firmware_update' => 86400, 'set_operation_mode' => 300],
        public int $mapMaxSourcePoints = 100000,
        public int $cleanupRetentionDays = 90,
    ) {}
}
