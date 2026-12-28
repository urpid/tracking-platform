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

use DateTimeImmutable;
use TrackingPlatform\Auth\AccessPolicy;
use TrackingPlatform\Devices\DeviceService;

final class TelemetryService
{
    public function __construct(
        private readonly DeviceService $devices,
        private readonly PdoTelemetryReadRepository $repository,
        private readonly TelemetryModuleRegistry $registry,
        private readonly ?AccessPolicy $access = null,
    ) {}

    /** @return list<TelemetryReading> */
    public function latestForUser(int $actorUserId, int $deviceId, string $locale = 'de'): array
    {
        $this->devices->find($actorUserId, $deviceId);
        $overrides = $this->repository->overrides($deviceId);
        $readings = [];
        foreach ($this->registry->all() as $key => $module) {
            $key = (string) $key;
            $override = $overrides[$key] ?? ['enabled' => true, 'settings' => []];
            if (!$override['enabled']) {
                continue;
            }
            try {
                $settings = $module->validateDeviceSettings(array_replace($module->defaultWarningSettings(), $override['settings']));
                $metadata = $module->displayMetadata($locale);
            } catch (\Throwable) {
                $this->registry->reportFailure($key, 'module_evaluation');
                continue;
            }
            foreach ($this->repository->valuesForKey($deviceId, $key) as $entry) {
                try {
                    $parsed = $module->parse($entry['value']);
                    if (!$parsed->isValid()) {
                        continue;
                    }
                    $warning = $module->supportsWarnings() ? $module->evaluateWarning($parsed, $settings) : null;
                    $readings[] = new TelemetryReading($key, $parsed, $metadata, $warning, $entry['received_at'], $entry['measured_at']);
                    break;
                } catch (\Throwable) {
                    $this->registry->reportFailure($key, 'module_evaluation');
                    break;
                }
            }
        }
        usort($readings, static fn(TelemetryReading $left, TelemetryReading $right): int => $left->metadata['priority'] <=> $right->metadata['priority'] ?: strcmp($left->key, $right->key));
        return $readings;
    }

    /** @return list<TelemetryWarning> */
    public function warningsForUser(int $actorUserId, int $deviceId): array
    {
        $this->devices->find($actorUserId, $deviceId);
        $overrides = $this->repository->overrides($deviceId);
        $warnings = [];
        foreach ($this->registry->all() as $key => $module) {
            $key = (string) $key;
            $override = $overrides[$key] ?? ['enabled' => true, 'settings' => []];
            if (!$override['enabled']) {
                continue;
            }
            try {
                if (!$module->supportsWarnings()) {
                    continue;
                }
                $settings = $module->validateDeviceSettings(array_replace($module->defaultWarningSettings(), $override['settings']));
            } catch (\Throwable) {
                $this->registry->reportFailure($key, 'module_evaluation');
                continue;
            }
            foreach ($this->repository->valuesForKey($deviceId, $key) as $entry) {
                try {
                    $parsed = $module->parse($entry['value']);
                    if (!$parsed->isValid()) {
                        continue;
                    }
                    $warning = $module->evaluateWarning($parsed, $settings);
                    if ($warning !== null) {
                        $warnings[] = $warning;
                    }
                } catch (\Throwable) {
                    $this->registry->reportFailure($key, 'module_evaluation');
                }
                break;
            }
        }
        return $warnings;
    }

    /** @return list<array{key:string,enabled:bool,settings:array<string,mixed>,manageable:bool,metadata:array{label:string,description:string,unit:?string,decimals:?int,group:string,priority:int,icon:string}}> */
    public function settingsForUser(int $actorUserId, int $deviceId, string $locale = 'de'): array
    {
        $device = $this->devices->find($actorUserId, $deviceId);
        $manageable = $this->access?->canManageDevice($actorUserId, $device->ownerUserId, $device->id) ?? false;
        $overrides = $this->repository->overrides($device->id);
        $result = [];
        foreach ($this->registry->all() as $key => $module) {
            $key = (string) $key;
            $override = $overrides[$key] ?? ['enabled' => true, 'settings' => []];
            try {
                $settings = array_replace($module->defaultWarningSettings(), $override['settings']);
                $result[] = ['key' => $key, 'enabled' => $override['enabled'], 'settings' => $settings, 'manageable' => $manageable, 'metadata' => $module->displayMetadata($locale)];
            } catch (\Throwable) {
                $this->registry->reportFailure($key, 'module_metadata');
            }
        }
        return $result;
    }

    /** @param array<string, array{enabled:bool,settings:array<string,mixed>}> $updates */
    public function updateAllSettings(int $actorUserId, int $deviceId, array $updates, DateTimeImmutable $now): void
    {
        $device = $this->devices->find($actorUserId, $deviceId);
        if ($this->access === null || !$this->access->canManageDevice($actorUserId, $device->ownerUserId, $device->id)) {
            throw new TelemetryException('forbidden');
        }
        $modules = $this->registry->all();
        if (count($updates) !== count($modules) || array_diff_key($updates, $modules) !== [] || array_diff_key($modules, $updates) !== []) {
            throw new TelemetryException('invalid_telemetry_settings');
        }
        $validated = [];
        foreach ($modules as $key => $module) {
            $update = $updates[$key];
            try {
                $settings = $module->validateDeviceSettings($update['settings']);
            } catch (\InvalidArgumentException) {
                throw new TelemetryException('invalid_telemetry_settings');
            }
            $validated[$key] = ['enabled' => $update['enabled'], 'settings' => $settings];
        }
        $this->repository->saveOverrides($device->id, $validated, $now);
    }
}
