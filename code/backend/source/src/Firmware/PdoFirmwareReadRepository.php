<?php

declare(strict_types=1);

namespace TrackingPlatform\Firmware;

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

final class PdoFirmwareReadRepository
{
    private readonly string $releasesTable;
    private readonly string $assignmentsTable;
    private readonly string $hardwareTable;
    private readonly string $firmwareStateTable;
    private readonly string $devicesTable;
    private readonly string $commandsTable;

    public function __construct(PDO $pdo, TableNameResolver $tables)
    {
        $this->pdo = $pdo;
        $this->releasesTable = $tables->resolve('firmware_releases');
        $this->assignmentsTable = $tables->resolve('firmware_update_assignments');
        $this->hardwareTable = $tables->resolve('device_hardware_state');
        $this->firmwareStateTable = $tables->resolve('device_firmware_state');
        $this->devicesTable = $tables->resolve('devices');
        $this->commandsTable = $tables->resolve('device_commands');
    }

    /** @var PDO */
    private readonly PDO $pdo;

    /** @return list<FirmwareCatalogRecord> */
    public function listReleases(): array
    {
        $statement = $this->pdo->query('SELECT * FROM ' . $this->releasesTable . ' ORDER BY created_at DESC, public_id DESC');
        if ($statement === false) {
            throw new FirmwareException('release_list');
        }
        $releases = [];
        while (($row = $this->fetchAssoc($statement)) !== null) {
            $releases[] = $this->release($row);
        }

        return $releases;
    }

    /** @return list<FirmwareCatalogRecord> */
    public function compatiblePublishedReleases(int $deviceId): array
    {
        $statement = $this->pdo->prepare(
            'SELECT r.* FROM ' . $this->releasesTable . ' r'
            . ' INNER JOIN ' . $this->hardwareTable . ' h ON BINARY h.board_target = BINARY r.board_target'
            . ' AND (r.board_revision = \'\' OR BINARY r.board_revision = BINARY COALESCE(h.board_revision, \'\'))'
            . ' WHERE h.device_id = :device AND r.status = :status'
            . ' ORDER BY r.version DESC, r.board_revision ASC, r.public_id ASC',
        );
        $statement->execute(['device' => $deviceId, 'status' => 'published']);
        $releases = [];
        while (($row = $this->fetchAssoc($statement)) !== null) {
            $releases[] = $this->release($row);
        }

        return $releases;
    }

    /** @return array{hardware: array<string, mixed>|null, firmware: array<string, mixed>|null, assignments: list<array<string, mixed>>, hardware_report_command: array{public_id: string, status: string, created_at: string, delivered_at: string|null, completed_at: string|null, result_received_at: string|null}|null} */
    public function deviceSnapshot(int $deviceId): array
    {
        $hardwareStatement = $this->pdo->prepare('SELECT * FROM ' . $this->hardwareTable . ' WHERE device_id = :device LIMIT 1');
        $hardwareStatement->execute(['device' => $deviceId]);
        $hardware = $this->fetchAssoc($hardwareStatement);
        if ($hardware !== null) {
            $this->normalizeDate($hardware, 'reported_at');
            $this->normalizeDate($hardware, 'updated_at');
        }

        $firmwareStatement = $this->pdo->prepare(
            'SELECT s.*, r.public_id AS release_public_id, r.version AS release_version FROM ' . $this->firmwareStateTable . ' s'
            . ' LEFT JOIN ' . $this->releasesTable . ' r ON r.id = s.firmware_release_id'
            . ' WHERE s.device_id = :device LIMIT 1',
        );
        $firmwareStatement->execute(['device' => $deviceId]);
        $firmware = $this->fetchAssoc($firmwareStatement);
        if ($firmware !== null) {
            $this->normalizeDate($firmware, 'reported_at');
            $this->normalizeDate($firmware, 'updated_at');
        }

        $assignmentsStatement = $this->pdo->prepare(
            'SELECT a.public_id, a.status, a.update_policy, a.failure_code, a.created_at, a.completed_at,'
            . ' r.version, r.board_target, r.board_revision FROM ' . $this->assignmentsTable . ' a'
            . ' INNER JOIN ' . $this->releasesTable . ' r ON r.id = a.firmware_release_id'
            . ' WHERE a.device_id = :device ORDER BY a.created_at DESC, a.public_id DESC',
        );
        $assignmentsStatement->execute(['device' => $deviceId]);
        $assignments = [];
        while (($row = $this->fetchAssoc($assignmentsStatement)) !== null) {
            $this->normalizeDate($row, 'created_at');
            $this->normalizeDate($row, 'completed_at');
            $assignments[] = $row;
        }

        $hardwareReportStatement = $this->pdo->prepare(
            'SELECT public_id, status, created_at, delivered_at, completed_at, result_received_at FROM ' . $this->commandsTable
            . ' WHERE device_id = :device AND command_type = :type ORDER BY created_at DESC, id DESC LIMIT 1',
        );
        $hardwareReportStatement->execute(['device' => $deviceId, 'type' => 'report_hardware']);
        $hardwareReport = $this->hardwareReportCommand($hardwareReportStatement);

        return ['hardware' => $hardware, 'firmware' => $firmware, 'assignments' => $assignments, 'hardware_report_command' => $hardwareReport];
    }

    /** @return array{public_id: string, status: string, created_at: string, delivered_at: string|null, completed_at: string|null, result_received_at: string|null}|null */
    private function hardwareReportCommand(PDOStatement $statement): ?array
    {
        $row = $this->fetchAssoc($statement);
        if ($row === null) {
            return null;
        }
        foreach (['created_at', 'delivered_at', 'completed_at', 'result_received_at'] as $date) {
            $this->normalizeDate($row, $date);
        }
        $publicId = $row['public_id'] ?? null;
        $status = $row['status'] ?? null;
        $createdAt = $row['created_at'] ?? null;
        if (!is_string($publicId) || !is_string($status) || !is_string($createdAt)) {
            throw new FirmwareException('firmware_field');
        }
        $dates = [];
        foreach (['delivered_at', 'completed_at', 'result_received_at'] as $date) {
            $value = $row[$date] ?? null;
            if ($value !== null && !is_string($value)) {
                throw new FirmwareException('firmware_date');
            }
            $dates[$date] = $value;
        }

        return [
            'public_id' => $publicId,
            'status' => $status,
            'created_at' => $createdAt,
            'delivered_at' => $dates['delivered_at'],
            'completed_at' => $dates['completed_at'],
            'result_received_at' => $dates['result_received_at'],
        ];
    }

    /** @param array<string, mixed> $row */
    private function normalizeDate(array &$row, string $key): void
    {
        $value = $row[$key] ?? null;
        if ($value === null) {
            return;
        }
        if (!is_string($value)) {
            throw new FirmwareException('firmware_date');
        }
        $date = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s.v', $value, new DateTimeZone('UTC'));
        if ($date === false) {
            throw new FirmwareException('firmware_date');
        }
        $row[$key] = $date->format('Y-m-d\TH:i:s.v\Z');
    }

    public function deviceOwner(int $deviceId): ?int
    {
        $statement = $this->pdo->prepare('SELECT owner_user_id FROM ' . $this->devicesTable . ' WHERE id = :device LIMIT 1');
        $statement->execute(['device' => $deviceId]);
        $value = $statement->fetchColumn();

        return $value === false ? null : (int) $value;
    }

    /** @return array<string, mixed>|null */
    private function fetchAssoc(PDOStatement $statement): ?array
    {
        $row = $statement->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $row : null;
    }

    /** @param array<string, mixed> $row */
    private function release(array $row): FirmwareCatalogRecord
    {
        return new FirmwareCatalogRecord(
            $this->intField($row, 'id'),
            $this->stringField($row, 'public_id'),
            $this->stringField($row, 'version'),
            $this->stringField($row, 'status'),
            $this->stringField($row, 'board_target'),
            $this->stringField($row, 'board_revision'),
            $this->stringField($row, 'original_filename'),
            $this->intField($row, 'package_size_bytes'),
            $this->nullableString($row['build_reference'] ?? null),
            $this->nullableString($row['release_notes'] ?? null),
            $this->dateField($row, 'created_at'),
            $this->dateField($row, 'updated_at'),
        );
    }

    /** @param array<string, mixed> $row */
    private function intField(array $row, string $key): int
    {
        $value = $row[$key] ?? null;
        if (is_int($value)) {
            return $value;
        }
        if (is_string($value) && preg_match('/\A[0-9]+\z/D', $value) === 1) {
            return (int) $value;
        }
        throw new FirmwareException('firmware_field');
    }

    /** @param array<string, mixed> $row */
    private function stringField(array $row, string $key): string
    {
        $value = $row[$key] ?? null;
        if (!is_string($value)) {
            throw new FirmwareException('firmware_field');
        }

        return $value;
    }

    private function nullableString(mixed $value): ?string
    {
        return $value === null ? null : (is_string($value) ? $value : throw new FirmwareException('firmware_field'));
    }

    /** @param array<string, mixed> $row */
    private function dateField(array $row, string $key): DateTimeImmutable
    {
        $value = $row[$key] ?? null;
        if (!is_string($value)) {
            throw new FirmwareException('firmware_date');
        }
        $date = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s.v', $value, new DateTimeZone('UTC'));
        if ($date === false) {
            throw new FirmwareException('firmware_date');
        }

        return $date;
    }
}
