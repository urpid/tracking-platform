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
use PDOStatement;
use TrackingPlatform\Shared\Database\TableNameResolver;
use TrackingPlatform\Shared\Json\CanonicalJson;

final class PdoTelemetryReadRepository
{
    private readonly string $positionsTable;
    private readonly string $overridesTable;

    public function __construct(
        private readonly PDO $pdo,
        TableNameResolver $tables,
        private readonly CanonicalJson $json = new CanonicalJson(),
    ) {
        $this->positionsTable = $tables->resolve('positions');
        $this->overridesTable = $tables->resolve('device_telemetry_module_overrides');
    }

    public function latest(int $deviceId): ?TelemetrySnapshot
    {
        $statement = $this->pdo->prepare(
            'SELECT id, measured_at, received_at, JSON_EXTRACT(raw_payload, \'$.telemetry\') AS telemetry_payload'
            . ' FROM ' . $this->positionsTable
            . ' WHERE device_id = :device AND JSON_TYPE(JSON_EXTRACT(raw_payload, \'$.telemetry\')) = \'OBJECT\''
            . ' ORDER BY measured_at DESC, received_at DESC, id DESC LIMIT 1',
        );
        $statement->execute(['device' => $deviceId]);
        $row = $this->fetch($statement);
        if ($row === null) {
            return null;
        }
        $raw = $this->json->decode($this->stringValue($row['telemetry_payload'] ?? null));
        if (!$raw instanceof \stdClass) {
            return null;
        }
        return new TelemetrySnapshot(
            $this->intValue($row['id'] ?? null),
            $row['measured_at'] === null ? null : $this->dateValue($row['measured_at']),
            $this->dateValue($row['received_at'] ?? null),
            $raw,
        );
    }

    /** @return \Generator<int, array{value: mixed, measured_at: ?DateTimeImmutable, received_at: DateTimeImmutable}> Raw values with timestamps, newest measurement first. */
    public function valuesForKey(int $deviceId, string $key): \Generator
    {
        $path = '$.telemetry.' . $this->json->encode($key);
        $cursor = null;
        do {
            $where = '';
            $parameters = ['device' => $deviceId, 'value_path' => $path, 'filter_path' => $path];
            if ($cursor !== null) {
                $olderArrival = '(received_at < :received_before OR (received_at = :received_equal AND id < :before_id))';
                $parameters['received_before'] = $cursor['received_at'];
                $parameters['received_equal'] = $cursor['received_at'];
                $parameters['before_id'] = $cursor['id'];
                if ($cursor['measured_at'] === null) {
                    $where = ' AND measured_at IS NULL AND ' . $olderArrival;
                } else {
                    $where = ' AND (measured_at < :measured_before OR measured_at IS NULL OR (measured_at = :measured_equal AND ' . $olderArrival . '))';
                    $parameters['measured_before'] = $cursor['measured_at'];
                    $parameters['measured_equal'] = $cursor['measured_at'];
                }
            }
            $statement = $this->pdo->prepare('SELECT id, measured_at, received_at, JSON_EXTRACT(raw_payload, :value_path) AS raw_value FROM ' . $this->positionsTable
                . ' WHERE device_id = :device AND JSON_TYPE(JSON_EXTRACT(raw_payload, \'$.telemetry\')) = \'OBJECT\' AND JSON_TYPE(JSON_EXTRACT(raw_payload, :filter_path)) <> \'NULL\''
                . $where . ' ORDER BY measured_at DESC, received_at DESC, id DESC LIMIT 16');
            $statement->execute($parameters);
            $count = 0;
            while (($row = $this->fetch($statement)) !== null) {
                ++$count;
                $cursor = ['id' => $this->intValue($row['id']), 'measured_at' => $row['measured_at'] === null ? null : $this->stringValue($row['measured_at']), 'received_at' => $this->stringValue($row['received_at'])];
                yield [
                    'value' => $this->json->decode($this->stringValue($row['raw_value'])),
                    'measured_at' => $row['measured_at'] === null ? null : $this->dateValue($row['measured_at']),
                    'received_at' => $this->dateValue($row['received_at'] ?? null),
                ];
            }
        } while ($count === 16);
    }

    /** @return array<string, array{enabled:bool,settings:array<string,mixed>}> */
    public function overrides(int $deviceId): array
    {
        $statement = $this->pdo->prepare('SELECT module_key, enabled, settings_json FROM ' . $this->overridesTable . ' WHERE device_id = :device');
        $statement->execute(['device' => $deviceId]);
        $result = [];
        while (($row = $this->fetch($statement)) !== null) {
            $settings = [];
            if ($row['settings_json'] !== null) {
                $decoded = json_decode($this->stringValue($row['settings_json']), true, 512, JSON_THROW_ON_ERROR);
                if (is_array($decoded)) {
                    foreach ($decoded as $key => $value) {
                        if (is_string($key)) {
                            $settings[$key] = $value;
                        }
                    }
                }
            }
            $result[$this->stringValue($row['module_key'] ?? null)] = ['enabled' => (bool) $row['enabled'], 'settings' => $settings];
        }
        return $result;
    }

    /** @param array<string, array{enabled:bool,settings:array<string,mixed>}> $overrides */
    public function saveOverrides(int $deviceId, array $overrides, DateTimeImmutable $now): void
    {
        if ($overrides === []) {
            return;
        }
        $date = $now->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s.v');
        $values = [];
        $parameters = [];
        $number = 0;
        foreach ($overrides as $key => $override) {
            $values[] = '(:device_' . $number . ', :key_' . $number . ', :enabled_' . $number . ', :settings_' . $number . ', :created_' . $number . ', :updated_' . $number . ')';
            $parameters['device_' . $number] = $deviceId;
            $parameters['key_' . $number] = $key;
            $parameters['enabled_' . $number] = $override['enabled'] ? 1 : 0;
            $parameters['settings_' . $number] = $override['settings'] === [] ? null : $this->json->encode($override['settings']);
            $parameters['created_' . $number] = $date;
            $parameters['updated_' . $number] = $date;
            ++$number;
        }
        $statement = $this->pdo->prepare(
            'INSERT INTO ' . $this->overridesTable . ' (device_id, module_key, enabled, settings_json, created_at, updated_at) VALUES ' . implode(', ', $values)
            . ' ON DUPLICATE KEY UPDATE enabled = VALUES(enabled), settings_json = VALUES(settings_json), updated_at = VALUES(updated_at)',
        );
        $statement->execute($parameters);
    }

    /** @return array<string,mixed>|null */
    private function fetch(PDOStatement $statement): ?array
    {
        $row = $statement->fetch(PDO::FETCH_ASSOC);
        return is_array($row) ? $row : null;
    }

    private function intValue(mixed $value): int
    {
        if (is_int($value)) {
            return $value;
        }
        if (is_string($value) && preg_match('/^[0-9]+$/D', $value) === 1) {
            return (int) $value;
        }
        throw new TelemetryException('telemetry_field');
    }

    private function stringValue(mixed $value): string
    {
        if (!is_string($value)) {
            throw new TelemetryException('telemetry_field');
        }
        return $value;
    }

    private function dateValue(mixed $value): DateTimeImmutable
    {
        if (!is_string($value)) {
            throw new TelemetryException('telemetry_date');
        }
        $date = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s.v', $value, new DateTimeZone('UTC'));
        if ($date === false) {
            throw new TelemetryException('telemetry_date');
        }
        return $date;
    }
}
