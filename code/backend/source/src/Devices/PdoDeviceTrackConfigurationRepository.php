<?php

declare(strict_types=1);

namespace TrackingPlatform\Devices;

if (PHP_SAPI !== 'cli') {
    $scriptFilename = $_SERVER['SCRIPT_FILENAME'] ?? null;
    if (is_string($scriptFilename) && realpath($scriptFilename) === realpath(__FILE__)) {
        http_response_code(404);
        exit;
    }
}

use DateTimeImmutable;
use DateTimeZone;
use PDO;
use TrackingPlatform\Shared\Database\TableNameResolver;
use TrackingPlatform\Shared\Database\TransactionRunner;
use TrackingPlatform\Tracking\TrackRecomputeConfiguration;

final class PdoDeviceTrackConfigurationRepository
{
    public const DEFAULT_STOPPED_SECONDS = 600;
    public const MIN_STOPPED_SECONDS = 60;
    public const MAX_STOPPED_SECONDS = 3600;

    public const DEFAULT_STILLNESS_RADIUS_METERS = 50.0;
    public const MIN_STILLNESS_RADIUS_METERS = 5.0;
    public const MAX_STILLNESS_RADIUS_METERS = 500.0;

    public const DEFAULT_MINIMUM_MOVEMENT_METERS = 100.0;
    public const MIN_MINIMUM_MOVEMENT_METERS = 10.0;
    public const MAX_MINIMUM_MOVEMENT_METERS = 5000.0;

    private readonly string $configurationTable;
    private readonly string $devicesTable;

    public function __construct(
        private readonly PDO $pdo,
        TableNameResolver $tables,
        private readonly TransactionRunner $transactions = new TransactionRunner(),
    ) {
        $this->configurationTable = $tables->resolve('device_track_configuration');
        $this->devicesTable = $tables->resolve('devices');
    }

    /** @return array{stopped_seconds:int,stillness_radius_meters:float,minimum_movement_meters:float,updated_at:?string} */
    public function read(int $deviceId): array
    {
        $query = $this->pdo->prepare(
            'SELECT stopped_seconds, stillness_radius_meters, minimum_movement_meters, updated_at FROM '
            . $this->configurationTable . ' WHERE device_id = ? LIMIT 1',
        );
        $query->execute([$deviceId]);
        $row = $query->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row)) {
            return [
                'stopped_seconds' => self::DEFAULT_STOPPED_SECONDS,
                'stillness_radius_meters' => self::DEFAULT_STILLNESS_RADIUS_METERS,
                'minimum_movement_meters' => self::DEFAULT_MINIMUM_MOVEMENT_METERS,
                'updated_at' => null,
            ];
        }

        return [
            'stopped_seconds' => $this->intValue($row['stopped_seconds'] ?? null),
            'stillness_radius_meters' => $this->floatValue($row['stillness_radius_meters'] ?? null),
            'minimum_movement_meters' => $this->floatValue($row['minimum_movement_meters'] ?? null),
            'updated_at' => is_string($row['updated_at'] ?? null) ? $row['updated_at'] : null,
        ];
    }

    public function configurationFor(int $deviceId): TrackRecomputeConfiguration
    {
        $row = $this->read($deviceId);

        return new TrackRecomputeConfiguration(
            minimumMovementMeters: $row['minimum_movement_meters'],
            stillnessRadiusMeters: $row['stillness_radius_meters'],
            stoppedSeconds: $row['stopped_seconds'],
        );
    }

    public function save(
        int $deviceId,
        int $stoppedSeconds,
        float $stillnessRadiusMeters,
        float $minimumMovementMeters,
        DateTimeImmutable $now,
    ): void {
        if (
            $stoppedSeconds < self::MIN_STOPPED_SECONDS
            || $stoppedSeconds > self::MAX_STOPPED_SECONDS
            || !is_finite($stillnessRadiusMeters)
            || $stillnessRadiusMeters < self::MIN_STILLNESS_RADIUS_METERS
            || $stillnessRadiusMeters > self::MAX_STILLNESS_RADIUS_METERS
            || !is_finite($minimumMovementMeters)
            || $minimumMovementMeters < self::MIN_MINIMUM_MOVEMENT_METERS
            || $minimumMovementMeters > self::MAX_MINIMUM_MOVEMENT_METERS
        ) {
            throw new DeviceException('track_configuration_invalid');
        }

        $this->transactions->run($this->pdo, function () use (
            $deviceId,
            $stoppedSeconds,
            $stillnessRadiusMeters,
            $minimumMovementMeters,
            $now,
        ): void {
            $lock = $this->pdo->prepare('SELECT id FROM ' . $this->devicesTable . ' WHERE id = ? FOR UPDATE');
            $lock->execute([$deviceId]);
            if ($lock->fetchColumn() === false) {
                throw new DeviceException('device_not_found');
            }

            $date = $now->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s.v');
            $statement = $this->pdo->prepare(
                'INSERT INTO ' . $this->configurationTable
                . ' (device_id, stopped_seconds, stillness_radius_meters, minimum_movement_meters, updated_at)'
                . ' VALUES (?, ?, ?, ?, ?)'
                . ' ON DUPLICATE KEY UPDATE stopped_seconds = VALUES(stopped_seconds),'
                . ' stillness_radius_meters = VALUES(stillness_radius_meters),'
                . ' minimum_movement_meters = VALUES(minimum_movement_meters),'
                . ' updated_at = VALUES(updated_at)',
            );
            $statement->execute([
                $deviceId,
                $stoppedSeconds,
                $stillnessRadiusMeters,
                $minimumMovementMeters,
                $date,
            ]);
        });
    }

    private function intValue(mixed $value): int
    {
        if (is_int($value)) {
            return $value;
        }
        if (is_string($value) && preg_match('/\A[0-9]+\z/D', $value) === 1) {
            return (int) $value;
        }
        throw new DeviceException('device_field');
    }

    private function floatValue(mixed $value): float
    {
        if (is_float($value) || is_int($value)) {
            $float = (float) $value;
        } elseif (is_string($value) && is_numeric($value)) {
            $float = (float) $value;
        } else {
            throw new DeviceException('device_field');
        }
        if (!is_finite($float)) {
            throw new DeviceException('device_field');
        }

        return $float;
    }
}
