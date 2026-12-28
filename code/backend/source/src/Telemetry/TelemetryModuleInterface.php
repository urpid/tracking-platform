<?php

declare(strict_types=1);

namespace TrackingPlatform\Telemetry;

if (PHP_SAPI !== 'cli') {
    $scriptFilename = $_SERVER['SCRIPT_FILENAME'] ?? null;
    if (is_string($scriptFilename) && realpath($scriptFilename) === realpath(__FILE__)) {
        http_response_code(404);
        exit;
    }
}

interface TelemetryModuleInterface
{
    public function key(): string;

    public function version(): string;

    public function parse(mixed $rawValue): TelemetryParseResult;

    /** @return array{label:string,description:string,unit:?string,decimals:?int,group:string,priority:int,icon:string} */
    public function displayMetadata(string $locale): array;

    public function supportsWarnings(): bool;

    /** @return array<string, mixed> */
    public function defaultWarningSettings(): array;

    /**
     * @param array<string, mixed> $settings
     * @return array<string, mixed>
     */
    public function validateDeviceSettings(array $settings): array;

    /** @param array<string, mixed> $settings */
    public function evaluateWarning(TelemetryParseResult $result, array $settings): ?TelemetryWarning;
}
