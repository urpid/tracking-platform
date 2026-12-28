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

final class TrackerVoltageModule implements TelemetryModuleInterface
{
    public function key(): string
    {
        return 'tracker_voltage';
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
        if ((!is_int($rawValue) && !is_float($rawValue)) || !is_finite((float) $rawValue) || $rawValue < 0) {
            return TelemetryParseResult::invalid('invalid_tracker_voltage');
        }
        return TelemetryParseResult::valid((float) $rawValue);
    }

    public function displayMetadata(string $locale): array
    {
        return ['label' => Translator::translate('telemetry.modules.tracker_voltage', $locale), 'description' => Translator::translate('telemetry.modules.measured_voltage_of_the_tracker', $locale), 'unit' => 'V', 'decimals' => 2, 'group' => 'energy', 'priority' => 10, 'icon' => 'voltage'];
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
            throw new \InvalidArgumentException('Tracker voltage has no configurable settings.');
        }
        return [];
    }

    public function evaluateWarning(TelemetryParseResult $result, array $settings): ?TelemetryWarning
    {
        return null;
    }
}
