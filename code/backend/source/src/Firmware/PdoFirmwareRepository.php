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
use TrackingPlatform\Shared\Database\TransactionRunner;
use TrackingPlatform\Shared\Id\PublicIdGenerator;

final class PdoFirmwareRepository
{
    private readonly string $releasesTable;
    private readonly string $assignmentsTable;
    private readonly string $hardwareTable;
    private readonly string $devicesTable;
    private readonly TableNameResolver $tables;

    public function __construct(private readonly PDO $pdo, TableNameResolver $tables, private readonly PublicIdGenerator $publicIds = new PublicIdGenerator(), private readonly TransactionRunner $transactions = new TransactionRunner())
    {
        $this->tables = $tables;
        $this->releasesTable = $tables->resolve('firmware_releases');
        $this->assignmentsTable = $tables->resolve('firmware_update_assignments');
        $this->hardwareTable = $tables->resolve('device_hardware_state');
        $this->devicesTable = $tables->resolve('devices');
    }

    /**
     * @template TResult
     * @param callable(PDO): TResult $operation
     * @return TResult
     */
    public function transaction(callable $operation): mixed
    {
        return $this->transactions->run($this->pdo, $operation);
    }

    public function insertRelease(?int $createdBy, string $version, string $status, string $boardTarget, string $boardRevision, string $filename, string $storageKey, int $packageSize, string $packageHash, int $payloadSize, string $payloadHash, ?string $buildReference, ?string $notes, DateTimeImmutable $now): FirmwareReleaseRecord
    {
        $date = $this->formatDate($now);
        $statement = $this->pdo->prepare(
            'INSERT INTO ' . $this->releasesTable . ' (public_id, version, status, board_target, board_revision, original_filename, storage_key, package_size_bytes, package_sha256, payload_size_bytes, payload_sha256, build_reference, release_notes, created_by_user_id, published_by_user_id, published_at, withdrawn_by_user_id, withdrawn_at, created_at, updated_at)'
            . ' VALUES (:public_id, :version, :status, :board_target, :board_revision, :filename, :storage_key, :package_size, :package_hash, :payload_size, :payload_hash, :build_reference, :notes, :created_by, NULL, NULL, NULL, NULL, :created_at, :updated_at)',
        );
        $statement->execute([
            'public_id' => $this->publicIds->generate('fwr_'), 'version' => $version, 'status' => $status, 'board_target' => $boardTarget, 'board_revision' => $boardRevision,
            'filename' => $filename, 'storage_key' => $storageKey, 'package_size' => $packageSize, 'package_hash' => hex2bin($packageHash), 'payload_size' => $payloadSize, 'payload_hash' => hex2bin($payloadHash),
            'build_reference' => $buildReference, 'notes' => $notes, 'created_by' => $createdBy, 'created_at' => $date, 'updated_at' => $date,
        ]);
        $release = $this->findReleaseById((int) $this->pdo->lastInsertId());
        if ($release === null) {
            throw new FirmwareException('release_create');
        }
        return $release;
    }

    public function findReleaseById(int $id): ?FirmwareReleaseRecord
    {
        $statement = $this->pdo->prepare('SELECT * FROM ' . $this->releasesTable . ' WHERE id = :id LIMIT 1');
        $statement->execute(['id' => $id]);
        $row = $this->fetchAssoc($statement);
        return $row === null ? null : $this->release($row);
    }

    public function findReleaseByPublicId(string $publicId, bool $forUpdate = false): ?FirmwareReleaseRecord
    {
        $statement = $this->pdo->prepare('SELECT * FROM ' . $this->releasesTable . ' WHERE public_id = :public_id LIMIT 1' . ($forUpdate ? ' FOR UPDATE' : ''));
        $statement->execute(['public_id' => $publicId]);
        $row = $this->fetchAssoc($statement);
        return $row === null ? null : $this->release($row);
    }

    /** @return array<string, mixed>|null */
    public function lockDevice(int $deviceId): ?array
    {
        $statement = $this->pdo->prepare('SELECT * FROM ' . $this->devicesTable . ' WHERE id = :id LIMIT 1 FOR UPDATE');
        $statement->execute(['id' => $deviceId]);
        return $this->fetchAssoc($statement);
    }

    public function changeReleaseStatus(int $releaseId, string $status, ?int $actorUserId, DateTimeImmutable $now): void
    {
        $date = $this->formatDate($now);
        if ($status === 'published') {
            $statement = $this->pdo->prepare('UPDATE ' . $this->releasesTable . ' SET status = :status, published_by_user_id = :actor, published_at = :at, updated_at = :updated WHERE id = :id');
            $statement->execute(['status' => $status, 'actor' => $actorUserId, 'at' => $date, 'updated' => $date, 'id' => $releaseId]);
        } else {
            $statement = $this->pdo->prepare('UPDATE ' . $this->releasesTable . ' SET status = :status, withdrawn_by_user_id = :actor, withdrawn_at = :at, updated_at = :updated WHERE id = :id');
            $statement->execute(['status' => $status, 'actor' => $actorUserId, 'at' => $date, 'updated' => $date, 'id' => $releaseId]);
        }
        if ($statement->rowCount() !== 1) {
            throw new FirmwareException('release_not_found');
        }
    }

    /** @return array<string, mixed>|null */
    public function hardware(int $deviceId): ?array
    {
        $statement = $this->pdo->prepare('SELECT * FROM ' . $this->hardwareTable . ' WHERE device_id = :device LIMIT 1');
        $statement->execute(['device' => $deviceId]);
        return $this->fetchAssoc($statement);
    }

    public function deviceOwner(int $deviceId): ?int
    {
        $statement = $this->pdo->prepare('SELECT owner_user_id FROM ' . $this->devicesTable . ' WHERE id = :id LIMIT 1');
        $statement->execute(['id' => $deviceId]);
        $value = $statement->fetchColumn();
        return $value === false ? null : (int) $value;
    }

    public function insertAssignment(string $publicId, int $deviceId, int $releaseId, int $initiatedBy, int $commandId, string $policy, string $boardTarget, ?string $boardRevision, DateTimeImmutable $now): FirmwareAssignmentRecord
    {
        $date = $this->formatDate($now);
        $statement = $this->pdo->prepare(
            'INSERT INTO ' . $this->assignmentsTable . ' (public_id, device_id, firmware_release_id, initiated_by_user_id, command_id, update_policy, status, observed_board_target, observed_board_revision, failure_code, created_at, queued_at, delivered_at, download_started_at, install_started_at, completed_at, updated_at)'
            . ' VALUES (:public_id, :device, :release, :initiated, :command, :policy, :status, :board, :revision, NULL, :created, :queued, NULL, NULL, NULL, NULL, :updated)',
        );
        $statement->execute(['public_id' => $publicId, 'device' => $deviceId, 'release' => $releaseId, 'initiated' => $initiatedBy, 'command' => $commandId, 'policy' => $policy, 'status' => 'command_created', 'board' => $boardTarget, 'revision' => $boardRevision, 'created' => $date, 'queued' => $date, 'updated' => $date]);
        $assignment = $this->findAssignmentById((int) $this->pdo->lastInsertId());
        if ($assignment === null) {
            throw new FirmwareException('assignment_create');
        }
        return $assignment;
    }

    public function findAssignmentByPublicId(string $publicId): ?FirmwareAssignmentRecord
    {
        $statement = $this->pdo->prepare('SELECT * FROM ' . $this->assignmentsTable . ' WHERE public_id = :public_id LIMIT 1');
        $statement->execute(['public_id' => $publicId]);
        $row = $this->fetchAssoc($statement);
        return $row === null ? null : $this->assignment($row);
    }

    private function findAssignmentById(int $id): ?FirmwareAssignmentRecord
    {
        $statement = $this->pdo->prepare('SELECT * FROM ' . $this->assignmentsTable . ' WHERE id = :id LIMIT 1');
        $statement->execute(['id' => $id]);
        $row = $this->fetchAssoc($statement);
        return $row === null ? null : $this->assignment($row);
    }

    /** @return array<string, mixed>|null */
    public function assignmentWithRelease(string $publicId, bool $forUpdate = false): ?array
    {
        $statement = $this->pdo->prepare('SELECT a.*, r.status AS release_status, r.storage_key, r.package_size_bytes, r.package_sha256, r.payload_size_bytes, r.payload_sha256, r.version, r.board_target AS release_board_target, r.board_revision AS release_board_revision FROM ' . $this->assignmentsTable . ' a INNER JOIN ' . $this->releasesTable . ' r ON r.id = a.firmware_release_id WHERE a.public_id = :public_id LIMIT 1' . ($forUpdate ? ' FOR UPDATE' : ''));
        $statement->execute(['public_id' => $publicId]);
        return $this->fetchAssoc($statement);
    }

    public function markDownloadStarted(int $assignmentId, DateTimeImmutable $now): void
    {
        $date = $this->formatDate($now);
        $this->pdo->prepare('UPDATE ' . $this->assignmentsTable . ' SET status = :status, download_started_at = COALESCE(download_started_at, :started), updated_at = :updated WHERE id = :id AND status NOT IN (\'successful\', \'failed\', \'rolled_back\', \'cancelled\')')->execute(['status' => 'downloading', 'started' => $date, 'updated' => $date, 'id' => $assignmentId]);
    }

    /** @return array<string, mixed>|null */
    public function assignmentByCommand(int $deviceId, string $commandPublicId): ?array
    {
        $statement = $this->pdo->prepare(
            'SELECT a.*, c.id AS command_id, r.version, r.board_target AS release_board_target, r.board_revision AS release_board_revision, r.payload_sha256 AS release_payload_sha256 FROM ' . $this->assignmentsTable . ' a'
            . ' INNER JOIN ' . $this->releasesTable . ' r ON r.id = a.firmware_release_id'
            . ' INNER JOIN ' . $this->tablesResolveCommands() . ' c ON c.id = a.command_id'
            . ' WHERE a.device_id = :device AND c.public_id = :command LIMIT 1 FOR UPDATE',
        );
        $statement->execute(['device' => $deviceId, 'command' => $commandPublicId]);
        return $this->fetchAssoc($statement);
    }

    public function completeAssignment(int $assignmentId, string $status, ?string $failureCode, DateTimeImmutable $now): void
    {
        $date = $this->formatDate($now);
        $statement = $this->pdo->prepare('UPDATE ' . $this->assignmentsTable . ' SET status = :status, failure_code = :failure, completed_at = :completed, updated_at = :updated WHERE id = :id');
        $statement->execute(['status' => $status, 'failure' => $failureCode, 'completed' => $date, 'updated' => $date, 'id' => $assignmentId]);
    }

    /** @param array<string, mixed> $result */
    public function updateInstalledState(int $deviceId, int $releaseId, array $result, DateTimeImmutable $now): void
    {
        $date = $this->formatDate($now);
        $sha = $result['sha256'] ?? null;
        if (!is_string($sha) || preg_match('/\A[a-f0-9]{64}\z/D', $sha) !== 1) {
            throw new FirmwareException('invalid_update_result');
        }
        $statement = $this->pdo->prepare(
            'INSERT INTO ' . $this->tablesResolveFirmwareState() . ' (device_id, firmware_release_id, installed_version, board_target, board_revision, sha256, firmware_build, reported_at, rollback, updated_at)'
            . ' VALUES (:device, :release, :version, :board, :revision, :sha, :build, :reported, :rollback, :updated)'
            . ' ON DUPLICATE KEY UPDATE firmware_release_id = VALUES(firmware_release_id), installed_version = VALUES(installed_version), board_target = VALUES(board_target), board_revision = VALUES(board_revision), sha256 = VALUES(sha256), firmware_build = VALUES(firmware_build), reported_at = VALUES(reported_at), rollback = VALUES(rollback), updated_at = VALUES(updated_at)',
        );
        $statement->execute([
            'device' => $deviceId, 'release' => $releaseId, 'version' => $this->optionalString($result['installed_version'] ?? null) ?? '', 'board' => $this->optionalString($result['board_target'] ?? null) ?? '', 'revision' => $result['board_revision'] ?? null,
            'sha' => hex2bin($sha), 'build' => $this->optionalString($result['firmware_build'] ?? null), 'reported' => $date, 'rollback' => !empty($result['rollback']) ? 1 : 0, 'updated' => $date,
        ]);
    }

    private function tablesResolveCommands(): string
    {
        return $this->tables->resolve('device_commands');
    }

    private function tablesResolveFirmwareState(): string
    {
        return $this->tables->resolve('device_firmware_state');
    }

    /** @param array<string, mixed> $row */
    private function release(array $row): FirmwareReleaseRecord
    {
        return new FirmwareReleaseRecord($this->intField($row, 'id'), $this->requiredString($row, 'public_id'), $this->requiredString($row, 'version'), $this->requiredString($row, 'status'), $this->requiredString($row, 'board_target'), $this->requiredString($row, 'board_revision'), $this->requiredString($row, 'original_filename'), $this->requiredString($row, 'storage_key'), $this->intField($row, 'package_size_bytes'), bin2hex($this->binaryField($row, 'package_sha256')), $this->intField($row, 'payload_size_bytes'), bin2hex($this->binaryField($row, 'payload_sha256')), $this->optionalString($row['release_notes'] ?? null));
    }

    /** @param array<string, mixed> $row */
    private function assignment(array $row): FirmwareAssignmentRecord
    {
        return new FirmwareAssignmentRecord($this->intField($row, 'id'), $this->requiredString($row, 'public_id'), $this->intField($row, 'device_id'), $this->intField($row, 'firmware_release_id'), $this->intField($row, 'command_id'), $this->requiredString($row, 'status'), $row['download_started_at'] === null ? null : $this->parseDate($row['download_started_at']));
    }

    /** @return array<string, mixed>|null */
    private function fetchAssoc(PDOStatement $statement): ?array
    {
        $row = $statement->fetch(PDO::FETCH_ASSOC);
        return is_array($row) ? $row : null;
    }

    private function parseDate(mixed $value): DateTimeImmutable
    {
        if (!is_string($value)) {
            throw new FirmwareException('firmware_date');
        }
        $date = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s.v', $value, new DateTimeZone('UTC'));
        if ($date === false) {
            throw new FirmwareException('firmware_date');
        }
        return $date;
    }

    private function formatDate(DateTimeImmutable $date): string
    {
        return $date->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s.v');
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
    private function requiredString(array $row, string $key): string
    {
        $value = $row[$key] ?? null;
        if (!is_string($value)) {
            throw new FirmwareException('firmware_field');
        }
        return $value;
    }

    private function optionalString(mixed $value): ?string
    {
        return $value === null ? null : (is_string($value) ? $value : throw new FirmwareException('firmware_field'));
    }

    /** @param array<string, mixed> $row */
    private function binaryField(array $row, string $key): string
    {
        $value = $row[$key] ?? null;
        if (!is_string($value) || strlen($value) !== 32) {
            throw new FirmwareException('firmware_field');
        }
        return $value;
    }
}
