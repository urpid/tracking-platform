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
use DateTimeZone;
use PDO;
use TrackingPlatform\Shared\Database\TableNameResolver;

final class PdoHardwareReadRepository
{
    private readonly string $hardwareTable;
    private readonly string $firmwareTable;

    public function __construct(private readonly PDO $pdo, TableNameResolver $tables)
    {
        $this->hardwareTable = $tables->resolve('device_hardware_state');
        $this->firmwareTable = $tables->resolve('device_firmware_state');
    }

    public function latest(int $deviceId): ?HardwareState
    {
        $statement = $this->pdo->prepare('SELECT * FROM ' . $this->hardwareTable . ' WHERE device_id = :device LIMIT 1');
        $statement->execute(['device' => $deviceId]);
        $row = $statement->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row)) {
            return null;
        }
        $values = [];
        foreach (['hardware_instance','board_target','board_revision','mcu','mcu_revision','flash_bytes','psram_bytes','modem','modem_firmware','firmware_version','firmware_build'] as $key) {
            if (array_key_exists($key, $row)) {
                $values[$key] = $row[$key];
            }
        }
        if (($row['history_evidence_json'] ?? null) !== null) {
            if (!is_string($row['history_evidence_json'])) {
                throw new TelemetryException('hardware_field');
            }
            try {
                $historyEvidence = json_decode($row['history_evidence_json'], true, 32, JSON_THROW_ON_ERROR);
            } catch (\JsonException) {
                throw new TelemetryException('hardware_field');
            }
            if (!is_array($historyEvidence)) {
                throw new TelemetryException('hardware_field');
            }
            $values['history_evidence'] = $row['history_evidence_json'];
        }
        return new HardwareState($this->intValue($row['device_id'] ?? null), $values, $this->dateValue($row['reported_at'] ?? null));
    }

    /** @return array<string,mixed>|null */
    public function firmware(int $deviceId): ?array
    {
        $statement = $this->pdo->prepare('SELECT installed_version, board_target, board_revision, firmware_build, reported_at, rollback FROM ' . $this->firmwareTable . ' WHERE device_id = :device LIMIT 1');
        $statement->execute(['device' => $deviceId]);
        $row = $statement->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row)) {
            return null;
        }
        if (($row['reported_at'] ?? null) !== null) {
            $row['reported_at'] = $this->formatDate($this->dateValue($row['reported_at']));
        }
        return $row;
    }

    private function intValue(mixed $value): int
    {
        if (is_int($value)) {
            return $value;
        }
        if (is_string($value) && preg_match('/^[0-9]+$/D', $value) === 1) {
            return (int) $value;
        }
        throw new TelemetryException('hardware_field');
    }

    private function dateValue(mixed $value): DateTimeImmutable
    {
        if (!is_string($value)) {
            throw new TelemetryException('hardware_date');
        }
        $date = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s.v', $value, new DateTimeZone('UTC'));
        if ($date === false) {
            throw new TelemetryException('hardware_date');
        }
        return $date;
    }

    private function formatDate(DateTimeImmutable $date): string
    {
        return $date->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.v\Z');
    }
}
