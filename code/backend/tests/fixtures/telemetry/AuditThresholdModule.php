<?php

declare(strict_types=1);

namespace TrackingPlatform\Telemetry\Modules;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

use TrackingPlatform\Telemetry\TelemetryModuleInterface;
use TrackingPlatform\Telemetry\TelemetryParseResult;
use TrackingPlatform\Telemetry\TelemetryWarning;

final class AuditThresholdModule implements TelemetryModuleInterface
{
    public static bool $failParsing = false;
    public static bool $failMetadata = false;
    public static bool $warningsSupported = true;
    public static string $moduleKey = 'audit_threshold';

    public function key(): string
    {
        return self::$moduleKey;
    }

    public function version(): string
    {
        return '1';
    }

    public function parse(mixed $rawValue): TelemetryParseResult
    {
        if (self::$failParsing) {
            throw new \RuntimeException('Synthetic failure containing PRIVATE_RAW_VALUE');
        }
        return is_int($rawValue) || is_float($rawValue) ? TelemetryParseResult::valid($rawValue) : TelemetryParseResult::invalid('invalid_audit_value');
    }

    public function displayMetadata(string $locale): array
    {
        if (self::$failMetadata) {
            throw new \RuntimeException('Synthetic metadata failure');
        }
        return ['label' => 'Audit', 'description' => 'Test module', 'unit' => null, 'decimals' => 1, 'group' => 'test', 'priority' => 10, 'icon' => 'test'];
    }

    public function supportsWarnings(): bool
    {
        return self::$warningsSupported;
    }

    public function defaultWarningSettings(): array
    {
        return ['below' => 2.5];
    }

    public function validateDeviceSettings(array $settings): array
    {
        if (array_keys($settings) !== ['below'] || (!is_int($settings['below']) && !is_float($settings['below']))) {
            throw new \InvalidArgumentException('Expected the effective threshold.');
        }
        return $settings;
    }

    public function evaluateWarning(TelemetryParseResult $result, array $settings): ?TelemetryWarning
    {
        return $result->isValid() && $result->value < $settings['below'] ? new TelemetryWarning('warning', 'audit_low') : null;
    }
}
