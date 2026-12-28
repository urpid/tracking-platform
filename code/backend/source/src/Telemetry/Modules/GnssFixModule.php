<?php

declare(strict_types=1);

namespace TrackingPlatform\Telemetry\Modules;

use TrackingPlatform\Shared\I18n\Translator;

if (PHP_SAPI !== 'cli') {
    $scriptFilename = $_SERVER['SCRIPT_FILENAME'] ?? null;
    if (is_string($scriptFilename) && realpath($scriptFilename) === realpath(__FILE__)) {
        http_response_code(404);
        exit;
    }
}

use TrackingPlatform\Telemetry\TelemetryModuleInterface;
use TrackingPlatform\Telemetry\TelemetryParseResult;
use TrackingPlatform\Telemetry\TelemetryWarning;

final class GnssFixModule implements TelemetryModuleInterface
{
    public function key(): string
    {
        return 'gnss_fix';
    }

    public function version(): string
    {
        return '1';
    }

    public function parse(mixed $rawValue): TelemetryParseResult
    {
        if ($rawValue === null) {
            return TelemetryParseResult::nullValue();
        }
        if (!is_bool($rawValue)) {
            return TelemetryParseResult::invalid('invalid_gnss_fix');
        }
        return TelemetryParseResult::valid($rawValue);
    }

    public function displayMetadata(string $locale): array
    {
        return ['label' => Translator::translate('telemetry.modules.gnss_fix', $locale), 'description' => Translator::translate('telemetry.modules.whether_the_tracker_reports_a_valid_gnss_fix', $locale), 'unit' => null, 'decimals' => null, 'group' => 'gnss', 'priority' => 10, 'icon' => 'location'];
    }

    public function supportsWarnings(): bool
    {
        return false;
    }

    public function defaultWarningSettings(): array
    {
        return [];
    }

    /** @return array<string, mixed> */
    public function validateDeviceSettings(array $settings): array
    {
        if ($settings !== []) {
            throw new \InvalidArgumentException('GNSS fix has no configurable settings.');
        }
        return [];
    }

    public function evaluateWarning(TelemetryParseResult $result, array $settings): ?TelemetryWarning
    {
        return null;
    }
}
