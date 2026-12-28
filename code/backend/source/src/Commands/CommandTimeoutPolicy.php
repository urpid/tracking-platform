<?php

declare(strict_types=1);

namespace TrackingPlatform\Commands;

if (PHP_SAPI !== 'cli') {
    $scriptFilename = $_SERVER['SCRIPT_FILENAME'] ?? null;
    if (is_string($scriptFilename) && realpath($scriptFilename) === realpath(__FILE__)) {
        http_response_code(404);
        exit;
    }
}

use InvalidArgumentException;

final readonly class CommandTimeoutPolicy
{
    /** @var array<string, int> */
    private array $secondsByType;

    /** @param array<string, int> $secondsByType */
    public function __construct(array $secondsByType = [])
    {
        if ($secondsByType === []) {
            $secondsByType = [
                'set_time' => 300,
                'report_hardware' => 900,
                'firmware_update' => 86400,
            ];
        }
        $secondsByType += ['set_operation_mode' => 300];
        foreach ($secondsByType as $type => $seconds) {
            if ($type === '' || $seconds < 1) {
                throw new InvalidArgumentException('Command timeout values must be positive.');
            }
        }
        $this->secondsByType = $secondsByType;
    }

    public function secondsFor(string $commandType): ?int
    {
        $type = in_array($commandType, ['apn_data_update', 'apn_data_remove'], true) ? 'firmware_update'
              : ($commandType === 'set_debug' ? 'set_operation_mode' : $commandType);
        return $this->secondsByType[$type] ?? null;
    }
}
